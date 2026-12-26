<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Mengubah isi order yang sudah tersimpan (Owner & Admin) dan menghapusnya permanen (Owner).
 *
 * Kitab yang dikurangi dilepas dari yang paling murah dibatalkan: belum dibeli di Mesir → belum dipesan ke supplier Indo →
 * sudah dibeli di Mesir (jadi kedatangan "kelebihan", atau langsung stok bila sudah di gudang) → stok gudang.
 */
class OrderEditService
{
    public function __construct(
        private OrderService $orders,
        private StockLedger $stock,
        private BaggageService $baggage,
        private PurchaseService $purchases,
        private WarehouseService $warehouse,
        private CostCalculator $costs,
        private ShippingService $shipping,
    ) {}

    public static function editable(OrderStatus $s): bool
    {
        return ! in_array($s, [OrderStatus::Selesai, OrderStatus::Dibatalkan, OrderStatus::MenungguPembatalan], true);
    }

    /**
     * @param  array{customer_id:int, shipping_fee:int, discount:int, notes:?string, courier_company?:?string, courier_type?:?string, courier_label?:?string, items: list<array{product_id:int, qty:int, unit_price?:?int, weight_grams?:?int}>}  $d
     */
    public function update(Order $order, array $d, User $user): Order
    {
        return DB::transaction(function () use ($order, $d, $user) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if (! self::editable($order->status)) {
                throw ValidationException::withMessages(['items' => 'Pesanan ini sudah selesai atau sedang/sudah dibatalkan, jadi tidak bisa diubah.']);
            }
            $customer = Customer::findOrFail($d['customer_id']);

            /** @var array<int, array{qty:int, price:?int, weight:?int}> $want */
            $want = [];
            foreach ($d['items'] as $it) {
                $pid = (int) $it['product_id'];
                $want[$pid] = [
                    'qty' => ($want[$pid]['qty'] ?? 0) + (int) $it['qty'],
                    'price' => ! empty($it['unit_price']) ? (int) $it['unit_price'] : ($want[$pid]['price'] ?? null),
                    'weight' => ! empty($it['weight_grams']) ? (int) $it['weight_grams'] : ($want[$pid]['weight'] ?? null),
                ];
            }
            $products = Product::withTrashed()->whereIn('id', array_keys($want))->lockForUpdate()->get()->keyBy('id');
            $products->load('primaryMaktabah');
            $items = $order->items()->with('product')->lockForUpdate()->get()->keyBy('product_id');

            $qtyChanged = $items->count() !== count($want)
                || collect($want)->contains(fn ($w, $pid) => ! isset($items[$pid]) || (int) $items[$pid]->qty !== $w['qty']);
            if (($qtyChanged || $customer->id !== (int) $order->customer_id) && $this->shipping->activeShipment($order)) {
                throw ValidationException::withMessages(['items' => 'Kurir untuk pesanan ini sudah dibooking. Batalkan booking kurirnya dulu, baru ubah kitab atau pembelinya.']);
            }

            $before = $this->snapshot($order);
            $from = $order->status;
            $log = [];

            // Yang dikurangi dulu, supaya stoknya bisa dipakai baris yang bertambah.
            foreach ($items as $pid => $item) {
                $new = $want[$pid]['qty'] ?? 0;
                if ($new >= $item->qty) {
                    continue;
                }
                $log[] = "{$item->product->title_latin} {$item->qty} → ".($new ?: 'dihapus');
                $this->release($order, $item, $item->qty - $new, $user);
                if ($new === 0) {
                    $item->delete();
                }
            }
            foreach ($want as $pid => $w) {
                $p = $products[$pid] ?? null;
                $item = $items[$pid] ?? null;
                if (! $item) {
                    if (! $p || $p->trashed() || ! $p->is_active) {
                        throw ValidationException::withMessages(['items' => 'Ada kitab yang tidak ditemukan atau sudah nonaktif.']);
                    }
                    $this->orders->ensureWeight($p, $w['weight']);
                    $price = $w['price'] ?? $p->priceFor($customer->type);
                    if ($price <= 0) {
                        throw ValidationException::withMessages(['items' => "Harga \"{$p->title_latin}\" belum diisi."]);
                    }
                    $item = $order->items()->create(['product_id' => $pid, 'qty' => 0, 'unit_price' => $price, 'line_total' => 0]);
                    $item->refresh();
                    $log[] = "+ {$p->title_latin} ×{$w['qty']}";
                } elseif ($w['qty'] > $item->qty) {
                    $log[] = "{$p->title_latin} {$item->qty} → {$w['qty']}";
                }
                if ($w['qty'] > $item->qty) {
                    $this->add($order, $item, $p, $w['qty'] - $item->qty, $user);
                }
                if ($w['price'] !== null && $w['price'] !== (int) $item->unit_price) {
                    $log[] = "harga {$p->title_latin} Rp ".$this->rp((int) $item->unit_price).' → Rp '.$this->rp($w['price']);
                    $item->unit_price = $w['price']; // hanya order ini; harga di Produk tidak ikut berubah
                }
                $item->line_total = $item->unit_price * $item->qty;
                $item->save();
            }

            $oldTotal = (int) $order->total;
            $subtotal = (int) $order->items()->sum('line_total');
            $discount = min((int) $d['discount'], $subtotal);
            $order->fill([
                'customer_id' => $customer->id,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'shipping_fee' => (int) $d['shipping_fee'],
                'total' => $subtotal - $discount + (int) $d['shipping_fee'],
                'notes' => $d['notes'] ?? null,
            ]);
            if (! empty($d['courier_company'])) {
                $order->fill(['courier_company' => $d['courier_company'], 'courier_type' => $d['courier_type'] ?? null, 'courier_label' => $d['courier_label'] ?? null]);
            }
            foreach (['customer_id' => 'pembeli diganti', 'discount' => 'diskon diubah', 'shipping_fee' => 'ongkir diubah', 'notes' => 'catatan diubah', 'courier_label' => 'ekspedisi diganti'] as $f => $label) {
                if ($order->isDirty($f)) {
                    $log[] = $label;
                }
            }
            if (! $log) {
                return $order;
            }
            if ($order->total !== $oldTotal) {
                $log[] = 'total Rp '.$this->rp($oldTotal).' → Rp '.$this->rp((int) $order->total);
            }

            if ($qtyChanged) {
                if ($order->payment_status !== 'unpaid') {
                    $this->orders->openIndo($order);
                }
                if ((int) $order->items()->sum('qty_indo') === 0) {
                    DB::table('indo_purchases')->where('order_id', $order->id)->delete();
                }
                $order->status = $this->statusFor($order);
            }
            if ($order->status !== $from) {
                $order->status_changed_at = now();
            }
            $order->save();
            $this->orders->history($order, $from, $order->status, $user, mb_strimwidth('Order diubah: '.implode('; ', $log), 0, 250, '…'));
            Audit::log('order.update', $order, $before, $this->snapshot($order));
            $this->costs->recomputeOrder($order->id);

            if ($qtyChanged && $order->payment_status !== 'unpaid') {
                $this->baggage->matchWaiting($user);
                if ($order->status === OrderStatus::SiapPacking && $from !== OrderStatus::SiapPacking) {
                    $this->orders->notifyWarehouse($order);
                }
            }

            return $order->refresh();
        });
    }

    /**
     * Hapus permanen (Owner). Kitab yang belum terkirim dilepas seperti saat order dikosongkan; order selesai hanya hilang datanya.
     */
    public function purge(Order $order, string $reason, User $owner): void
    {
        $files = DB::transaction(function () use ($order, $reason, $owner) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if ($order->status !== OrderStatus::Selesai && $this->shipping->activeShipment($order)) {
                throw ValidationException::withMessages(['password' => 'Kurir untuk pesanan ini masih aktif. Batalkan booking kurirnya dulu, baru hapus ordernya.']);
            }
            Audit::log('order.purge', $order, $this->snapshot($order), ['alasan' => $reason]);

            if ($order->status === OrderStatus::MenungguPembatalan) {
                $prev = DB::table('cancellations')->where('order_id', $order->id)->where('status', 'pending')->latest('id')->value('status_before');
                $order->status = OrderStatus::from($prev ?? OrderStatus::BelanjaMesir->value);
            }
            if (self::editable($order->status)) {
                foreach ($order->items()->lockForUpdate()->get() as $item) {
                    $this->release($order, $item, $item->qty, $owner, force: true);
                }
            }

            $schedules = DB::table('baggage_loads')->where('order_id', $order->id)->pluck('baggage_schedule_id');
            $files = [
                ...DB::table('shipping_labels')->where('order_id', $order->id)->pluck('file_path'),
                ...DB::table('cancellations')->where('order_id', $order->id)->whereNotNull('refund_proof_path')->pluck('refund_proof_path'),
            ];
            // Nomor order & invoice yang dihapus tidak dipakai ulang untuk pembeli lain.
            $this->orders->reserveNumber('orders', $order->number);
            if ($order->invoice) {
                $this->orders->reserveNumber('invoices', $order->invoice->number);
            }
            DB::table('notifications')->where('data', 'like', '%"order_id":'.$order->id.',%')->delete();
            $order->forceDelete();

            foreach ($schedules as $sid) {
                $this->costs->recomputeSchedule((int) $sid);
            }
            $this->baggage->matchWaiting($owner);

            return $files;
        });
        Storage::disk('local')->delete($files);
    }

    /** Tambah $n buah: ambil dari stok gudang sebanyak yang ada, sisanya dibeli. */
    private function add(Order $order, OrderItem $item, Product $p, int $n, User $user): void
    {
        $stock = DB::table('product_stock')->where('product_id', $p->id)->lockForUpdate()->first();
        $take = max(0, min($n, (int) ($stock->qty ?? 0)));
        $rest = $n - $take;
        $indo = $p->isIndoSupplied();
        if ($rest > 0 && $indo && in_array(DB::table('indo_purchases')->where('order_id', $order->id)->value('status'), ['ordered', 'arrived'], true)) {
            throw ValidationException::withMessages(['items' => "Kitab dari supplier Indonesia untuk pesanan ini sudah dipesan. Buat order baru untuk tambahan \"{$p->title_latin}\"."]);
        }

        $item->qty += $n;
        $item->qty_from_stock += $take;
        $item->{$indo ? 'qty_indo' : 'qty_to_buy'} += $rest;
        $item->save();
        if ($take > 0) {
            $this->stock->move($p->id, -$take, 'order_pick', $user->id, (int) $stock->avg_cost_idr, 'order_item', $item->id, "Order {$order->number} diubah");
        }
        $this->syncNeed($order, $item);
        DB::table('packing_checks')->where('order_item_id', $item->id)->delete();
    }

    /** Lepas $n buah dari baris order; lihat urutan di keterangan kelas. $force: dipakai saat order dihapus permanen. */
    private function release(Order $order, OrderItem $item, int $n, User $user, bool $force = false): void
    {
        $left = $n;
        $take = function (string $column, int $max) use (&$left, $item): int {
            $x = max(0, min($left, $max));
            if ($x > 0) {
                $item->{$column} -= $x;
                $item->qty -= $x;
                $item->save();
                $left -= $x;
            }

            return $x;
        };
        DB::table('packing_checks')->where('order_item_id', $item->id)->delete();

        // 1. Belum dibeli di Mesir: cukup dicoret dari daftar belanja, kuota bagasinya ikut lepas.
        $need = DB::table('purchase_needs')->where('order_item_id', $item->id)->where('status', '!=', 'cancelled')->lockForUpdate()->first();
        $bought = (int) ($need->qty_fulfilled ?? 0);
        $take('qty_to_buy', $item->qty_to_buy - $bought);
        $this->syncNeed($order, $item);
        $this->baggage->trimReserved($order->id);

        // 2. Belum dipesan ke supplier Indonesia.
        $indo = DB::table('indo_purchases')->where('order_id', $order->id)->value('status');
        if (! in_array($indo, ['ordered', 'arrived'], true)) {
            $take('qty_indo', $item->qty_indo);
        }

        // 3. Sudah dibeli di Mesir: barangnya jadi stok, sekarang atau saat tiba.
        if ($bought > 0 && ($x = $take('qty_to_buy', $item->qty_to_buy)) > 0) {
            $this->releaseBought($order, $item, $need->id, $bought, $x, $user);
        }

        // 4. Kitab supplier Indonesia yang sudah sampai di gudang.
        if ($indo === 'arrived' && ($x = $take('qty_indo', $item->qty_indo)) > 0) {
            $this->stock->move($item->product_id, $x, 'cancel_return', $user->id, 0, 'order_item', $item->id, "Order {$order->number} diubah");
        }

        // 5. Stok gudang.
        if (($x = $take('qty_from_stock', $item->qty_from_stock)) > 0) {
            $picks = DB::table('stock_movements')->where('type', 'order_pick')->where('ref_type', 'order_item')->where('ref_id', $item->id)->get(['qty', 'unit_cost_idr']);
            $picked = -$picks->sum('qty');
            $cost = $picked > 0 ? (int) round(-$picks->sum(fn ($m) => $m->qty * $m->unit_cost_idr) / $picked) : 0;
            // Jenis yang sama dengan pengambilannya, supaya modal pesanan (jumlah order_pick) ikut berkurang.
            $this->stock->move($item->product_id, $x, 'order_pick', $user->id, $cost, 'order_item', $item->id, "Order {$order->number} diubah: kembali ke stok");
        }

        if ($left > 0 && ! $force) {
            throw ValidationException::withMessages(['items' => "\"{$item->product->title_latin}\" sudah dipesan ke supplier Indonesia dan sedang di jalan. Ubah setelah Gudang mengonfirmasi barangnya sampai."]);
        }
    }

    private function releaseBought(Order $order, OrderItem $item, int $needId, int $bought, int $n, User $user): void
    {
        $atWarehouse = in_array($order->status, [OrderStatus::SiapPacking, OrderStatus::BelanjaIndo, OrderStatus::PerjalananIndo], true);
        $places = $this->baggage->withdrawBought($order->id, $item->product_id, $bought, $n);

        $allocs = DB::table('purchase_allocations as a')->join('purchases as p', 'p.id', '=', 'a.purchase_id')->where('a.purchase_need_id', $needId)
            ->orderByDesc('a.id')->get(['a.id', 'a.qty', 'a.purchase_id', 'p.cost_idr', 'p.qty as purchase_qty'])->all();
        foreach ($places as $place) {
            $q = $place['qty'];
            while ($q > 0 && $allocs) {
                $a = $allocs[0];
                $x = min($q, (int) $a->qty);
                $a->qty -= $x;
                $q -= $x;
                if ($a->qty > 0) {
                    DB::table('purchase_allocations')->where('id', $a->id)->update(['qty' => $a->qty, 'updated_at' => now()]);
                } else {
                    DB::table('purchase_allocations')->where('id', $a->id)->delete();
                    array_shift($allocs);
                }
                $unitCost = $a->purchase_qty > 0 ? (int) round($a->cost_idr / $a->purchase_qty) : 0;
                $arrival = $this->purchases->arrive((int) $a->purchase_id, $item->product_id, $x, $unitCost, 'lebih', null, $place['schedule_id']);
                if ($place['received'] || ($atWarehouse && $place['schedule_id'] === null)) {
                    $this->warehouse->receiveArrival($arrival, $user);
                }
            }
        }
        DB::table('purchase_needs')->where('id', $needId)->update(['qty_fulfilled' => $bought - $n, 'updated_at' => now()]);
        $this->syncNeed($order, $item);
    }

    /** Samakan kebutuhan belanja Mesir dengan isi baris order. Order belum bayar belum punya kebutuhan belanja. */
    private function syncNeed(Order $order, OrderItem $item): void
    {
        if ($order->payment_status === 'unpaid') {
            return;
        }
        $need = DB::table('purchase_needs')->where('order_item_id', $item->id)->lockForUpdate()->first();
        if ($item->qty_to_buy <= 0) {
            if ($need) {
                DB::table('purchase_needs')->where('id', $need->id)->delete();
            }

            return;
        }
        if (! $need) {
            DB::table('purchase_needs')->insert(['order_item_id' => $item->id, 'product_id' => $item->product_id, 'qty_needed' => $item->qty_to_buy, 'qty_fulfilled' => 0, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);

            return;
        }
        $done = $need->qty_fulfilled >= $item->qty_to_buy;
        DB::table('purchase_needs')->where('id', $need->id)->update(
            ['qty_needed' => $item->qty_to_buy, 'status' => $done ? 'fulfilled' : 'open', 'updated_at' => now()]
            + ($done ? ['held_reason' => null, 'held_note' => null, 'held_at' => null, 'held_by' => null] : [])
        );
    }

    /** Tahap pesanan setelah kitabnya berubah. */
    private function statusFor(Order $order): OrderStatus
    {
        if ($order->payment_status === 'unpaid') {
            return OrderStatus::MenungguBayar;
        }
        if ($this->purchases->hasOpenNeeds($order->id)) {
            return OrderStatus::BelanjaMesir;
        }
        $egyptDone = in_array($order->status, [OrderStatus::SiapPacking, OrderStatus::BelanjaIndo, OrderStatus::PerjalananIndo], true);
        if (! $egyptDone && $order->items()->sum('qty_to_buy') > 0) {
            if ($this->baggage->unallocated($order->id) || $this->baggage->hasReserved($order->id)) {
                return OrderStatus::MenungguBagasi;
            }
            if ($this->baggage->pendingInbound($order->id)) {
                return OrderStatus::DalamBagasi;
            }
        }

        return app(IndoService::class)->statusAfterEgypt($order->id);
    }

    private function snapshot(Order $order): array
    {
        return [
            'nomor' => $order->number,
            'pembeli' => Customer::withTrashed()->find($order->customer_id)?->name,
            'status' => $order->status->value,
            'pembayaran' => $order->payment_status,
            'diskon' => (int) $order->discount,
            'ongkir' => (int) $order->shipping_fee,
            'total' => (int) $order->total,
            'kitab' => $order->items()->with('product')->get()->map(fn ($i) => "{$i->product->title_latin} ×{$i->qty} @ {$i->unit_price}")->implode('; '),
        ];
    }

    private function rp(int $n): string
    {
        return number_format($n, 0, ',', '.');
    }
}
