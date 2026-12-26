<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\Role;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\PurchaseNeed;
use App\Models\User;
use App\Notifications\OrderReadyToShip;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Semua perubahan pesanan lewat kelas ini, masing-masing dalam satu transaksi database.
 */
class OrderService
{
    public function __construct(private StockLedger $stock) {}

    /**
     * @param  array{customer_id:int, channel:string, payment_status:string, shipping_fee:int, discount:int, notes:?string, items: list<array{product_id:int, qty:int}>}  $data
     */
    public function create(array $data, User $user): Order
    {
        return DB::transaction(function () use ($data, $user) {
            $customer = Customer::findOrFail($data['customer_id']);
            $isShopee = $data['channel'] === 'shopee';
            $payment = $isShopee ? 'paid' : $data['payment_status'];

            // Gabungkan baris kitab yang sama.
            $lines = [];
            $weights = [];
            $custom = [];
            foreach ($data['items'] as $it) {
                $lines[$it['product_id']] = ($lines[$it['product_id']] ?? 0) + (int) $it['qty'];
                if (! empty($it['weight_grams'])) {
                    $weights[$it['product_id']] = (int) $it['weight_grams'];
                }
                if (! empty($it['unit_price'])) {
                    $custom[$it['product_id']] = (int) $it['unit_price'];
                }
            }

            $products = Product::whereIn('id', array_keys($lines))->where('is_active', true)->lockForUpdate()->get()->keyBy('id');
            $products->load('primaryMaktabah');
            if ($products->count() !== count($lines)) {
                throw ValidationException::withMessages(['items' => 'Ada kitab yang tidak ditemukan atau sudah nonaktif.']);
            }

            // Berat belum ada di master → wajib diisi di form order, lalu tersimpan ke master produk.
            foreach ($products as $p) {
                $this->ensureWeight($p, $weights[$p->id] ?? null);
            }

            $subtotal = 0;
            $prepared = [];
            foreach ($lines as $pid => $qty) {
                $p = $products[$pid];
                // Harga dikunci saat order dibuat, sesuai tipe pembeli.
                $col = $p->priceColumn($customer->type);
                $price = $p->{$col};
                // Harga diubah di form order → dipakai untuk order ini dan disimpan jadi harga master (semua pembeli tipe ini).
                if (isset($custom[$pid]) && $custom[$pid] !== (int) $price) {
                    $old = (int) $price;
                    // Salah ketik (mis. nol kelebihan) akan mengubah harga semua pembeli. Perubahan lebih dari 2× naik atau turun
                    // dilakukan Owner di halaman Produk, bukan dari form order.
                    if ($old > 0 && ($custom[$pid] * 2 < $old || $custom[$pid] > $old * 2)) {
                        throw ValidationException::withMessages(['items' => "Harga \"{$p->title_latin}\" Rp ".number_format($custom[$pid], 0, ',', '.').' beda lebih dari 2× dari harga di Produk (Rp '.number_format($old, 0, ',', '.').'). Cek lagi angkanya; kalau memang benar, minta Owner mengubah harga di Produk dulu.']);
                    }
                    $p->{$col} = $price = $custom[$pid];
                    $p->save();
                    Audit::log('product.price_from_order', $p, [$col => $old], [$col => $price]);
                }
                if ($price <= 0) {
                    throw ValidationException::withMessages(['items' => "Harga {$customer->type} untuk \"{$p->title_latin}\" belum diisi Owner."]);
                }
                $subtotal += $price * $qty;
                $prepared[] = compact('p', 'qty', 'price');
            }

            $discount = min((int) $data['discount'], $subtotal);
            $shipping = (int) $data['shipping_fee'];

            $order = Order::create([
                'number' => $this->nextNumber('orders', 'number', 'ASY'),
                'customer_id' => $customer->id,
                'channel' => $data['channel'],
                'payment_status' => $payment,
                'status' => OrderStatus::MenungguBayar, // ditentukan ulang di bawah
                'subtotal' => $subtotal,
                'discount' => $discount,
                'shipping_fee' => $shipping,
                'courier_company' => $data['courier_company'] ?? null,
                'courier_type' => $data['courier_type'] ?? null,
                'courier_label' => $data['courier_label'] ?? null,
                'total' => $subtotal - $discount + $shipping,
                'paid_at' => $payment === 'paid' ? now() : null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $user->id,
                'status_changed_at' => now(),
            ]);

            // Alokasi per baris (P2): ambil dari stok sebanyak yang ada, sisanya dibeli di Mesir.
            $fromStock = 0;
            $toBuy = 0;
            $toIndo = 0;
            foreach ($prepared as ['p' => $p, 'qty' => $qty, 'price' => $price]) {
                $available = (int) DB::table('product_stock')->where('product_id', $p->id)->lockForUpdate()->value('qty');
                $take = max(0, min($qty, $available));

                $item = $order->items()->create([
                    'product_id' => $p->id,
                    'qty' => $qty,
                    'unit_price' => $price,
                    'line_total' => $price * $qty,
                    'qty_from_stock' => $take,
                    // Kitab supplier Indonesia dibelanjakan lewat jalur Indo, tidak masuk daftar belanja Mesir.
                    'qty_to_buy' => $p->isIndoSupplied() ? 0 : $qty - $take,
                    'qty_indo' => $p->isIndoSupplied() ? $qty - $take : 0,
                ]);

                if ($take > 0) {
                    $avg = (int) DB::table('product_stock')->where('product_id', $p->id)->value('avg_cost_idr');
                    $this->stock->move($p->id, -$take, 'order_pick', $user->id, $avg, 'order_item', $item->id, "Order {$order->number}");
                }
                $fromStock += $take;
                if ($p->isIndoSupplied()) {
                    $toIndo += $qty - $take;
                } else {
                    $toBuy += $qty - $take;
                }
            }

            if (! $isShopee) {
                Invoice::create([
                    'order_id' => $order->id,
                    'number' => $this->nextNumber('invoices', 'number', 'INV'),
                    'issued_at' => now()->toDateString(),
                ]);
            }

            $status = $payment === 'unpaid' ? OrderStatus::MenungguBayar : $this->statusAfterPayment($order);
            if ($payment !== 'unpaid') {
                $this->openNeeds($order);
                $this->openIndo($order);
            }

            $note = "Order dibuat — {$fromStock} kitab dari gudang".($toBuy ? ", {$toBuy} masuk daftar belanja Mesir" : '').($toIndo ? ", {$toIndo} dipesan ke supplier Indonesia" : '');
            $order->status = $status;
            $order->save();
            $this->history($order, null, $status, $user, $note);

            // Bagian dari stok sudah diketahui modalnya; pesanan full-gudang langsung punya HPP final.
            app(CostCalculator::class)->recomputeOrder($order->id);

            // Sudah lunas dan ada kitab yang dibeli di Mesir: langsung pesan kuota bagasi terdekat.
            if ($payment !== 'unpaid' && $toBuy > 0) {
                app(BaggageService::class)->matchWaiting($user);
            }
            if ($status === OrderStatus::SiapPacking) {
                $this->notifyWarehouse($order);
            }

            return $order;
        });
    }

    public function markPaid(Order $order, string $paidAt, User $user): void
    {
        DB::transaction(function () use ($order, $paidAt, $user) {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            if ($order->payment_status === 'paid') {
                throw ValidationException::withMessages(['paid_at' => 'Pesanan ini sudah lunas.']);
            }
            if (in_array($order->status, [OrderStatus::Dibatalkan, OrderStatus::MenungguPembatalan], true)) {
                throw ValidationException::withMessages(['paid_at' => 'Pesanan sedang/sudah dibatalkan.']);
            }

            $wasUnpaid = $order->payment_status === 'unpaid';
            $order->payment_status = 'paid';
            $order->paid_at = $paidAt;

            if ($wasUnpaid) {
                // Baru sekarang kitab yang kurang masuk daftar belanja Tim Mesir.
                $this->openNeeds($order);
                $this->openIndo($order);
                $from = $order->status;
                $order->status = $this->statusAfterPayment($order);
                $order->status_changed_at = now();
                $order->save();
                $this->history($order, $from, $order->status, $user, 'Ditandai lunas');
                if ($order->status === OrderStatus::BelanjaMesir) {
                    app(BaggageService::class)->matchWaiting($user);
                }
                if ($order->status === OrderStatus::SiapPacking) {
                    $this->notifyWarehouse($order);
                }
            } else {
                $order->save();
                $this->history($order, $order->status, $order->status, $user, 'Ditandai lunas (sebelumnya dibelikan dulu)');
            }
        });
    }

    /** Berat belum ada di master → wajib diisi di form order, lalu tersimpan ke master produk. */
    public function ensureWeight(Product $p, ?int $grams): void
    {
        if ($p->weight_grams !== null) {
            return;
        }
        if (! $grams) {
            throw ValidationException::withMessages(['items' => "Isi berat \"{$p->title_latin}\" dulu — dipakai untuk kuota bagasi."]);
        }
        $p->weight_grams = $grams;
        $p->save();
        Audit::log('product.weight_from_order', $p, ['weight_grams' => null], ['weight_grams' => $p->weight_grams]);
    }

    /** Pesanan dari stok gudang yang langsung siap packing: Tim Gudang diberi tahu supaya bisa booking kurir segera. */
    public function notifyWarehouse(Order $order): void
    {
        $to = User::where('role', Role::Gudang->value)->where('is_active', true)->get();
        Notification::send($to, new OrderReadyToShip($order->number, $order->id));
    }

    /** Pesanan yang semua kitabnya dari gudang langsung siap packing (jalan pintas di PRD). */
    private function statusAfterPayment(Order $order): OrderStatus
    {
        if ($order->items()->sum('qty_to_buy') > 0) {
            return OrderStatus::BelanjaMesir;
        }

        return $order->items()->sum('qty_indo') > 0 ? OrderStatus::BelanjaIndo : OrderStatus::SiapPacking;
    }

    /** Kitab dari supplier Indonesia: pesanan masuk daftar "Belanja Indo" (Admin/Owner) begitu lunas. */
    public function openIndo(Order $order): void
    {
        if ($order->items()->sum('qty_indo') > 0) {
            DB::table('indo_purchases')->insertOrIgnore(['order_id' => $order->id, 'status' => 'to_order', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function openNeeds(Order $order): void
    {
        foreach ($order->items()->where('qty_to_buy', '>', 0)->get() as $item) {
            PurchaseNeed::firstOrCreate(
                ['order_item_id' => $item->id],
                ['product_id' => $item->product_id, 'qty_needed' => $item->qty_to_buy, 'status' => 'open'],
            );
        }
    }

    public function history(Order $order, ?OrderStatus $from, OrderStatus $to, ?User $user, ?string $note = null): void
    {
        DB::table('order_status_histories')->insert([
            'order_id' => $order->id,
            'from_status' => $from?->value,
            'to_status' => $to->value,
            'user_id' => $user?->id,
            'note' => $note,
            'created_at' => now(),
        ]);
    }

    /** Nomor milik order yang dihapus permanen tidak dipakai ulang. */
    public function reserveNumber(string $table, string $number): void
    {
        $key = "seq.{$table}.".substr($number, 0, -4);
        $n = max((int) substr($number, -4), (int) DB::table('settings')->where('key', $key)->value('value'));
        DB::table('settings')->updateOrInsert(['key' => $key], ['value' => (string) $n, 'updated_at' => now()]);
    }

    /** ASY-2611-0001: prefix-tahun-bulan-urutan, urutan mulai lagi tiap bulan. */
    private function nextNumber(string $table, string $column, string $prefix): string
    {
        $stem = $prefix.'-'.now()->format('ym').'-';
        $last = DB::table($table)->where($column, 'like', $stem.'%')->lockForUpdate()->orderByDesc($column)->value($column);
        $used = (int) DB::table('settings')->where('key', "seq.{$table}.{$stem}")->value('value'); // nomor yang ordernya sudah dihapus permanen
        $n = max($last ? (int) substr($last, -4) : 0, $used) + 1;

        return $stem.str_pad((string) $n, 4, '0', STR_PAD_LEFT);
    }
}
