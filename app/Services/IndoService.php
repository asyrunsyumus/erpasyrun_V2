<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Jalur supplier Indonesia (maktabah berawalan "(Indo)"): kitabnya tidak masuk daftar belanja Mesir.
 * Alur: pesanan lunas → Admin/Owner memesan ke supplier dan menandai "sudah dipesan" → dalam perjalanan →
 * Tim Gudang mengonfirmasi barang sampai → siap packing (bila kitab Mesir-nya juga sudah lengkap).
 */
class IndoService
{
    public function __construct(private OrderService $orders) {}

    /** Status pesanan setelah bagian Mesir lengkap: siap packing, atau masih menunggu supplier Indonesia. */
    public function statusAfterEgypt(int $orderId): OrderStatus
    {
        return match (DB::table('indo_purchases')->where('order_id', $orderId)->value('status')) {
            'to_order' => OrderStatus::BelanjaIndo,
            'ordered' => OrderStatus::PerjalananIndo,
            default => OrderStatus::SiapPacking,
        };
    }

    /** @return list<string> */
    public function markOrdered(array $orderIds, ?string $note, User $user): array
    {
        $done = [];
        DB::transaction(function () use ($orderIds, $note, $user, &$done) {
            foreach ($orderIds as $id) {
                $p = DB::table('indo_purchases')->where('order_id', $id)->lockForUpdate()->first();
                $order = Order::lockForUpdate()->find($id);
                if (! $p || ! $order || $p->status !== 'to_order' || in_array($order->status, [OrderStatus::Dibatalkan, OrderStatus::MenungguPembatalan], true)) {
                    continue;
                }
                DB::table('indo_purchases')->where('id', $p->id)->update(['status' => 'ordered', 'note' => $note, 'ordered_at' => now(), 'ordered_by' => $user->id, 'updated_at' => now()]);
                if ($order->status === OrderStatus::BelanjaIndo) {
                    $order->update(['status' => OrderStatus::PerjalananIndo, 'status_changed_at' => now()]);
                    $this->orders->history($order, OrderStatus::BelanjaIndo, OrderStatus::PerjalananIndo, $user, 'Sudah dipesan ke supplier Indonesia'.($note ? ": {$note}" : ''));
                } else {
                    $this->orders->history($order, $order->status, $order->status, $user, 'Kitab supplier Indonesia sudah dipesan'.($note ? ": {$note}" : ''));
                }
                Audit::log('indo.ordered', $order, null, ['number' => $order->number]);
                $done[] = $order->number;
            }
        });

        return $done;
    }

    /** Konfirmasi Tim Gudang: kitab dari supplier Indonesia sudah sampai. */
    public function markArrived(int $orderId, User $user): string
    {
        return DB::transaction(function () use ($orderId, $user) {
            $p = DB::table('indo_purchases')->where('order_id', $orderId)->lockForUpdate()->first();
            $order = Order::lockForUpdate()->find($orderId);
            abort_unless($p && $order, 404);
            if ($p->status !== 'ordered') {
                throw ValidationException::withMessages(['indo' => $p->status === 'arrived' ? 'Pesanan ini sudah dikonfirmasi sampai.' : 'Pesanan ini belum dipesan ke supplier atau sudah dibatalkan.']);
            }
            DB::table('indo_purchases')->where('id', $p->id)->update(['status' => 'arrived', 'arrived_at' => now(), 'arrived_by' => $user->id, 'updated_at' => now()]);
            Audit::log('indo.arrived', $order, null, ['number' => $order->number]);

            // Bila kitab Mesir-nya sudah lengkap (atau memang tidak ada), pesanan siap dipacking.
            if (in_array($order->status, [OrderStatus::BelanjaIndo, OrderStatus::PerjalananIndo], true)) {
                $from = $order->status;
                $order->update(['status' => OrderStatus::SiapPacking, 'status_changed_at' => now()]);
                $this->orders->history($order, $from, OrderStatus::SiapPacking, $user, 'Kitab dari supplier Indonesia sudah diterima gudang');
            } else {
                $this->orders->history($order, $order->status, $order->status, $user, 'Kitab dari supplier Indonesia sudah diterima gudang');
            }

            return $order->number;
        });
    }

    /** Pesanan dibatalkan: pesanan ke supplier tidak perlu dilanjutkan. */
    public function cancelForOrder(int $orderId): void
    {
        DB::table('indo_purchases')->where('order_id', $orderId)->whereIn('status', ['to_order', 'ordered'])->update(['status' => 'cancelled', 'updated_at' => now()]);
    }
}
