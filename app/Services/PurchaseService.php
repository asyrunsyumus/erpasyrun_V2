<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\Role;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Notifications\OrderNotice;
use App\Notifications\PurchaseShortfall;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Pencatatan belanja Tim Mesir.
 *
 *  - Jumlah dibeli dialokasikan ke kebutuhan pesanan PALING DULU masuk (FIFO).
 *  - Kelebihan → stok Indonesia (purchase_surplus) dengan biaya per buah.
 *  - Kekurangan → tetap di daftar + notifikasi ke Owner.
 *  - Harga EGP berbeda → harga di Master Produk diperbarui + dicatat di audit.
 *  - Pesanan yang semua kitabnya terbeli → pindah ke "Menunggu bagasi".
 *
 * Satuan: price_egp dalam piaster (1 EGP = 100), rate = Rp per EGP × 10.000.
 */
class PurchaseService
{
    public function __construct(private StockLedger $stock, private OrderService $orders) {}

    public static function costIdr(int $qty, int $pricePiaster, int $rate): int
    {
        return (int) round($qty * $pricePiaster * $rate / 1_000_000);
    }

    /**
     * @param  array{product_id:int, maktabah_id:int, qty:int, price_egp:int, rate:int, purchased_at:string}  $d
     * @return array{allocated:int, surplus:int, shortfall:int, price_changed: ?array{from:int,to:int}, orders_ready: list<string>}
     */
    public function record(array $d, User $user): array
    {
        return DB::transaction(function () use ($d, $user) {
            $product = Product::lockForUpdate()->findOrFail($d['product_id']);

            $purchaseId = DB::table('purchases')->insertGetId([
                'product_id' => $product->id,
                'maktabah_id' => $d['maktabah_id'],
                'qty' => $d['qty'],
                'price_egp' => $d['price_egp'],
                'rate' => $d['rate'],
                'cost_idr' => self::costIdr($d['qty'], $d['price_egp'], $d['rate']),
                'purchased_at' => $d['purchased_at'],
                'user_id' => $user->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $result = $this->apply($purchaseId, $user);

            // Harga beli berubah → perbarui Master Produk (PRD), catat di audit.
            $priceChanged = null;
            if ((int) $product->price_egp !== (int) $d['price_egp']) {
                $priceChanged = ['from' => (int) $product->price_egp, 'to' => (int) $d['price_egp']];
                $product->price_egp = $d['price_egp'];
                $product->save();
                Audit::log('product.price_egp_from_purchase', $product, ['price_egp' => $priceChanged['from']], ['price_egp' => $priceChanged['to'], 'purchase_id' => $purchaseId]);
            }

            if ($result['shortfall'] > 0) {
                $owners = User::where('role', Role::Owner->value)->where('is_active', true)->get();
                Notification::send($owners, new PurchaseShortfall($product->title_latin, $result['shortfall'], $user->name));
            }

            return $result + ['price_changed' => $priceChanged];
        });
    }

    /** Terapkan efek satu transaksi belanja: alokasi FIFO + kelebihan ke stok + status pesanan. */
    private function apply(int $purchaseId, ?User $user): array
    {
        $p = DB::table('purchases')->where('id', $purchaseId)->first();
        $remaining = (int) $p->qty;
        $unitCost = $p->qty > 0 ? (int) round($p->cost_idr / $p->qty) : 0;

        $needs = DB::table('purchase_needs')
            ->where('product_id', $p->product_id)->where('status', 'open')->whereNull('held_reason')
            ->orderBy('created_at')->orderBy('id')
            ->lockForUpdate()->get();

        $touchedOrders = [];
        $allocated = 0;
        foreach ($needs as $n) {
            if ($remaining <= 0) {
                break;
            }
            $take = min($remaining, $n->qty_needed - $n->qty_fulfilled);
            if ($take <= 0) {
                continue;
            }
            DB::table('purchase_allocations')->insert(['purchase_id' => $purchaseId, 'purchase_need_id' => $n->id, 'qty' => $take, 'created_at' => now(), 'updated_at' => now()]);
            $filled = $n->qty_fulfilled + $take;
            DB::table('purchase_needs')->where('id', $n->id)->update([
                'qty_fulfilled' => $filled,
                'status' => $filled >= $n->qty_needed ? 'fulfilled' : 'open',
                'updated_at' => now(),
            ]);
            $touchedOrders[] = (int) DB::table('order_items')->where('id', $n->order_item_id)->value('order_id');
            $remaining -= $take;
            $allocated += $take;
        }

        // Sisa setelah kebutuhan pesanan: isi restok gudang (FIFO), lalu kelebihan.
        // Stok baru bertambah saat Tim Gudang mencentang kedatangan ini.
        $restocks = DB::table('restock_needs')->where('product_id', $p->product_id)->where('status', 'open')->whereNull('held_reason')
            ->orderBy('created_at')->orderBy('id')->lockForUpdate()->get();
        foreach ($restocks as $r) {
            if ($remaining <= 0) {
                break;
            }
            $take = min($remaining, $r->qty_needed - $r->qty_fulfilled);
            if ($take <= 0) {
                continue;
            }
            $filled = $r->qty_fulfilled + $take;
            DB::table('restock_needs')->where('id', $r->id)->update([
                'qty_fulfilled' => $filled,
                'status' => $filled >= $r->qty_needed ? 'fulfilled' : 'open',
                'updated_at' => now(),
            ]);
            $this->arrive($purchaseId, (int) $p->product_id, $take, $unitCost, 'restok', (int) $r->id);
            $remaining -= $take;
        }
        if ($remaining > 0) {
            $this->arrive($purchaseId, (int) $p->product_id, $remaining, $unitCost, 'lebih', null);
        }

        $openLeft = (int) DB::table('purchase_needs')->where('product_id', $p->product_id)->where('status', 'open')->whereNull('held_reason')->sum(DB::raw('qty_needed - qty_fulfilled'));
        $ready = $this->advanceOrders(array_unique($touchedOrders), $user);

        // Pesanan yang baru lengkap langsung dicocokkan ke jadwal bagasi terdekat yang masih punya kuota.
        if ($ready) {
            app(BaggageService::class)->matchWaiting($user);
        }

        return [
            'allocated' => $allocated,
            'surplus' => $remaining,
            'shortfall' => $openLeft,
            'orders_ready' => $ready,
        ];
    }

    /** Catat kedatangan barang dari belanja, menunggu dicentang gudang. Dijadwalkan ke bagasi terdekat bila ada. */
    public function arrive(int $purchaseId, int $productId, int $qty, int $unitCost, string $source, ?int $restockId, ?int $scheduleId = null): int
    {
        $scheduleId ??= DB::table('baggage_schedules')->where('status', 'open')
            ->where('depart_date', '>=', now()->toDateString())->orderBy('depart_date')->orderBy('id')->value('id');

        return (int) DB::table('purchase_arrivals')->insertGetId([
            'purchase_id' => $purchaseId,
            'product_id' => $productId,
            'qty' => $qty,
            'unit_cost_idr' => $unitCost,
            'source' => $source,
            'restock_need_id' => $restockId,
            'baggage_schedule_id' => $scheduleId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** Batalkan efek satu transaksi (dipakai saat koreksi). */
    private function revert(int $purchaseId, ?User $user): void
    {
        $allocs = DB::table('purchase_allocations')->where('purchase_id', $purchaseId)->get();
        $touched = [];
        foreach ($allocs as $a) {
            $n = DB::table('purchase_needs')->where('id', $a->purchase_need_id)->lockForUpdate()->first();
            DB::table('purchase_needs')->where('id', $n->id)->update([
                'qty_fulfilled' => max(0, $n->qty_fulfilled - $a->qty),
                'status' => $n->status === 'cancelled' ? 'cancelled' : 'open',
                'updated_at' => now(),
            ]);
            $touched[] = (int) DB::table('order_items')->where('id', $n->order_item_id)->value('order_id');
        }
        DB::table('purchase_allocations')->where('purchase_id', $purchaseId)->delete();

        // Batalkan kedatangan: isi restok dikembalikan ke kebutuhan; yang sudah masuk stok ditarik lagi.
        foreach (DB::table('purchase_arrivals')->where('purchase_id', $purchaseId)->get() as $a) {
            if ($a->received_at) {
                $this->stock->move((int) $a->product_id, -$a->qty, 'purchase_surplus', $user?->id, (int) $a->unit_cost_idr, 'purchase_arrival', (int) $a->id, 'Koreksi belanja (dibatalkan)');
            }
            if ($a->restock_need_id) {
                $n = DB::table('restock_needs')->where('id', $a->restock_need_id)->lockForUpdate()->first();
                if ($n && $n->status !== 'cancelled') {
                    DB::table('restock_needs')->where('id', $n->id)->update(['qty_fulfilled' => max(0, $n->qty_fulfilled - $a->qty), 'status' => 'open', 'updated_at' => now()]);
                }
            }
        }
        DB::table('purchase_arrivals')->where('purchase_id', $purchaseId)->delete();

        // Pesanan yang tadinya lengkap bisa kembali ke "Belanja di Mesir".
        foreach (array_unique($touched) as $orderId) {
            $order = Order::lockForUpdate()->find($orderId);
            if ($order && $order->status === OrderStatus::MenungguBagasi && $this->hasOpenNeeds($orderId)) {
                $order->update(['status' => OrderStatus::BelanjaMesir, 'status_changed_at' => now()]);
                $this->orders->history($order, OrderStatus::MenungguBagasi, OrderStatus::BelanjaMesir, $user, 'Kembali ke belanja karena koreksi catatan Tim Mesir');
            }
        }
    }

    /**
     * Owner membetulkan salah ketik. Efek lama dibatalkan lalu diterapkan ulang dengan angka baru.
     * Ditolak bila kitab dari transaksi ini sudah ikut jadwal bagasi.
     */
    public function correct(int $purchaseId, array $d, User $owner): void
    {
        DB::transaction(function () use ($purchaseId, $d, $owner) {
            $p = DB::table('purchases')->where('id', $purchaseId)->lockForUpdate()->first();
            abort_unless($p, 404);

            $locked = DB::table('purchase_allocations as a')
                ->join('purchase_needs as n', 'n.id', '=', 'a.purchase_need_id')
                ->join('order_items as i', 'i.id', '=', 'n.order_item_id')
                ->join('orders as o', 'o.id', '=', 'i.order_id')
                ->where('a.purchase_id', $purchaseId)
                ->whereIn('o.status', ['dalam_bagasi', 'siap_packing', 'selesai'])
                ->exists();
            // Kalau kedatangannya sudah dicentang gudang, stok sudah bergerak → tidak boleh dikoreksi.
            $locked = $locked || DB::table('purchase_arrivals')->where('purchase_id', $purchaseId)->whereNotNull('received_at')->exists();
            // Sebagian kitabnya milik order yang sudah dihapus permanen: menghitung ulang akan memunculkan stok yang tidak ada.
            $locked = $locked || (int) DB::table('purchase_allocations')->where('purchase_id', $purchaseId)->sum('qty')
                + (int) DB::table('purchase_arrivals')->where('purchase_id', $purchaseId)->sum('qty') < (int) $p->qty;
            if ($locked) {
                throw ValidationException::withMessages(['qty' => 'Kitab dari catatan ini sudah ikut jadwal bagasi, jadi tidak bisa dikoreksi lagi.']);
            }

            $before = (array) $p;
            $this->revert($purchaseId, $owner);

            DB::table('purchases')->where('id', $purchaseId)->update([
                'maktabah_id' => $d['maktabah_id'],
                'qty' => $d['qty'],
                'price_egp' => $d['price_egp'],
                'rate' => $d['rate'],
                'cost_idr' => self::costIdr($d['qty'], $d['price_egp'], $d['rate']),
                'purchased_at' => $d['purchased_at'],
                'corrected_by' => $owner->id,
                'corrected_at' => now(),
                'updated_at' => now(),
            ]);

            $this->apply($purchaseId, $owner);

            $after = (array) DB::table('purchases')->where('id', $purchaseId)->first();
            $keys = ['maktabah_id', 'qty', 'price_egp', 'rate', 'purchased_at'];
            Audit::log('purchase.correct', null, array_intersect_key($before, array_flip($keys)) + ['purchase_id' => $purchaseId], array_intersect_key($after, array_flip($keys)));
        });
    }

    /**
     * Tahan kebutuhan belanja: kitabnya kosong di Mesir ('kosong') atau batal dibeli ('batal').
     * Keluar dari daftar belanja, kuota bagasi yang dipesan ikut lepas, dan Owner/Admin diberi tahu supaya ordernya diurus.
     *
     * @return int jumlah kebutuhan yang ditahan
     */
    public function hold(array $needIds, array $restockIds, string $reason, ?string $note, User $user): int
    {
        return DB::transaction(function () use ($needIds, $restockIds, $reason, $note, $user) {
            $held = ['held_reason' => $reason, 'held_note' => $note, 'held_at' => now(), 'held_by' => $user->id, 'updated_at' => now()];
            $what = $reason === 'kosong' ? 'kosong di Mesir' : 'batal dibeli di Mesir';
            $extra = $note ? " ({$note})" : '';

            $needs = $this->needRows($needIds)->whereNull('n.held_reason')->get();
            DB::table('purchase_needs')->whereIn('id', $needs->pluck('id'))->update($held);
            foreach ($needs->groupBy('order_id') as $orderId => $rows) {
                $order = Order::findOrFail($orderId);
                app(BaggageService::class)->trimReserved($order->id);
                $titles = $rows->map(fn ($r) => "\"{$r->title_latin}\" ×{$r->qty}")->implode(', ');
                $this->orders->history($order, $order->status, $order->status, $user, mb_strimwidth("{$titles} {$what}{$extra}; kuota bagasinya dilepas", 0, 250, '…'));
                $this->notifySales('egypt_held', "Order {$order->number}: {$titles} {$what}{$extra}. Ubah ordernya atau ajukan pembatalan.", $user, $order->id);
            }

            $restocks = DB::table('restock_needs as r')->join('products as p', 'p.id', '=', 'r.product_id')->whereIn('r.id', $restockIds)
                ->where('r.status', 'open')->whereNull('r.held_reason')->lockForUpdate()->get(['r.id', 'p.title_latin']);
            DB::table('restock_needs')->whereIn('id', $restocks->pluck('id'))->update($held);
            DB::table('baggage_restocks')->whereIn('restock_need_id', $restocks->pluck('id'))->delete();
            foreach ($restocks as $r) {
                $this->notifySales('egypt_held', "Restok gudang: \"{$r->title_latin}\" {$what}{$extra}.", $user, null, '/purchases');
            }

            $n = $needs->count() + $restocks->count();
            if ($n > 0) {
                Audit::log('purchase.hold', null, null, ['alasan' => $reason, 'catatan' => $note, 'need_ids' => $needs->pluck('id')->all(), 'restock_ids' => $restocks->pluck('id')->all()]);
                app(BaggageService::class)->matchWaiting($user); // kuota yang lepas dipakai pesanan lain
            }

            return $n;
        });
    }

    /** Kitab ada lagi / jadi dibeli: kembali ke daftar belanja dan memesan kuota bagasi lagi. */
    public function resume(array $needIds, array $restockIds, User $user): int
    {
        return DB::transaction(function () use ($needIds, $restockIds, $user) {
            $clear = ['held_reason' => null, 'held_note' => null, 'held_at' => null, 'held_by' => null, 'updated_at' => now()];
            $needs = $this->needRows($needIds)->whereNotNull('n.held_reason')->get();
            DB::table('purchase_needs')->whereIn('id', $needs->pluck('id'))->update($clear);
            foreach ($needs->groupBy('order_id') as $orderId => $rows) {
                $order = Order::findOrFail($orderId);
                $titles = $rows->map(fn ($r) => "\"{$r->title_latin}\" ×{$r->qty}")->implode(', ');
                $this->orders->history($order, $order->status, $order->status, $user, mb_strimwidth("{$titles} kembali ke daftar belanja Mesir", 0, 250, '…'));
                $this->notifySales('egypt_resumed', "Order {$order->number}: {$titles} kembali ke daftar belanja Mesir.", $user, $order->id);
            }
            $restocks = DB::table('restock_needs')->whereIn('id', $restockIds)->where('status', 'open')->whereNotNull('held_reason')->update($clear);
            $n = $needs->count() + $restocks;
            if ($n > 0) {
                Audit::log('purchase.resume', null, null, ['need_ids' => $needs->pluck('id')->all(), 'restock_ids' => $restockIds]);
                app(BaggageService::class)->matchWaiting($user);
            }

            return $n;
        });
    }

    private function needRows(array $ids): \Illuminate\Database\Query\Builder
    {
        return DB::table('purchase_needs as n')->join('order_items as i', 'i.id', '=', 'n.order_item_id')
            ->join('orders as o', 'o.id', '=', 'i.order_id')->join('products as p', 'p.id', '=', 'n.product_id')
            ->whereIn('n.id', $ids)->where('n.status', 'open')->whereNotIn('o.status', ['dibatalkan', 'menunggu_pembatalan'])
            ->lockForUpdate()->select(['n.id', 'i.order_id', 'p.title_latin', DB::raw('n.qty_needed - n.qty_fulfilled as qty')]);
    }

    private function notifySales(string $kind, string $message, User $by, ?int $orderId, string $href = '/purchases'): void
    {
        // Admin tidak punya menu Belanja Mesir, jadi kabar tanpa order (restok) hanya untuk Owner.
        $roles = $orderId ? [Role::Owner->value, Role::Admin->value] : [Role::Owner->value];
        $to = User::whereIn('role', $roles)->where('is_active', true)->where('id', '!=', $by->id)->get();
        Notification::send($to, new OrderNotice($kind, $message, $orderId, $href));
    }

    public function hasOpenNeeds(int $orderId): bool
    {
        return DB::table('purchase_needs as n')
            ->join('order_items as i', 'i.id', '=', 'n.order_item_id')
            ->where('i.order_id', $orderId)->where('n.status', 'open')->exists();
    }

    /** @return list<string> nomor pesanan yang kini lengkap */
    private function advanceOrders(array $orderIds, ?User $user): array
    {
        $ready = [];
        foreach ($orderIds as $id) {
            $order = Order::lockForUpdate()->find($id);
            if ($order && $order->status === OrderStatus::BelanjaMesir && ! $this->hasOpenNeeds($id)) {
                $order->update(['status' => OrderStatus::MenungguBagasi, 'status_changed_at' => now()]);
                $this->orders->history($order, OrderStatus::BelanjaMesir, OrderStatus::MenungguBagasi, $user, 'Semua kitab sudah dibelikan di Mesir');
                $ready[] = $order->number;
            }
        }

        return $ready;
    }
}
