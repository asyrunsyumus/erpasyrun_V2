<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Jadwal bagasi (khusus Owner).
 *  - Pesanan "Menunggu bagasi" dipasang otomatis, dari yang PALING LAMA menunggu.
 *  - Berat = kitab yang dibeli di Mesir saja (yang dari gudang tidak ikut bagasi).
 *  - Kuota kosong = tanpa batas. Pesanan yang tidak muat dilewati, pesanan berikutnya yang lebih ringan tetap dicoba.
 */
class BaggageService
{
    public function __construct(private OrderService $orders, private CostCalculator $costs) {}

    public function orderWeight(int $orderId): int
    {
        return (int) DB::table('order_items as i')->join('products as p', 'p.id', '=', 'i.product_id')
            ->where('i.order_id', $orderId)->sum(DB::raw('i.qty_to_buy * p.weight_grams'));
    }

    public function usedGrams(int $scheduleId): int
    {
        return (int) DB::table('baggage_loads')->where('baggage_schedule_id', $scheduleId)->sum('weight_grams')
            + (int) DB::table('baggage_restocks')->where('baggage_schedule_id', $scheduleId)->sum('weight_grams');
    }

    /** Berat restok yang masih perlu dibeli (gram). */
    public function restockWeight(object $need): int
    {
        $w = (int) DB::table('products')->where('id', $need->product_id)->value('weight_grams');

        return max(0, (int) $need->qty_needed - (int) $need->qty_fulfilled) * $w;
    }

    public function create(array $d, User $owner): array
    {
        return DB::transaction(function () use ($d, $owner) {
            $id = DB::table('baggage_schedules')->insertGetId([
                'depart_date' => $d['depart_date'],
                'carrier_contact' => $d['carrier_contact'],
                'quota_grams' => $d['quota_grams'],
                'cost_idr' => $d['cost_idr'] ?? 0,
                'status' => 'open',
                'created_by' => $owner->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            Audit::log('baggage.create', null, null, ['schedule_id' => $id] + $d);

            return ['id' => $id, 'assigned' => $this->fill($id, $owner)];
        });
    }

    public function update(int $id, array $d, User $owner): array
    {
        return DB::transaction(function () use ($id, $d, $owner) {
            $s = DB::table('baggage_schedules')->where('id', $id)->lockForUpdate()->first();
            abort_unless($s, 404);
            $used = $this->usedGrams($id);
            if ($d['quota_grams'] !== null && $d['quota_grams'] < $used) {
                throw ValidationException::withMessages(['quota_kg' => 'Kuota tidak boleh lebih kecil dari yang sudah terpakai ('.round($used / 1000, 1).' kg). Pindahkan dulu sebagian pesanan.']);
            }
            DB::table('baggage_schedules')->where('id', $id)->update([
                'depart_date' => $d['depart_date'],
                'carrier_contact' => $d['carrier_contact'],
                'quota_grams' => $d['quota_grams'],
                'cost_idr' => $d['cost_idr'] ?? 0,
                'updated_at' => now(),
            ]);
            Audit::log('baggage.update', null, (array) $s, $d + ['schedule_id' => $id]);

            // Kuota bertambah → pesanan yang masih menunggu dicek ulang (PRD).
            $assigned = $this->fill($id, $owner);
            $this->costs->recomputeSchedule($id);

            return ['assigned' => $assigned];
        });
    }

    /** Pasang pesanan yang menunggu ke jadwal ini sampai kuota habis. @return list<string> */
    public function fill(int $scheduleId, ?User $user): array
    {
        $activated = $this->activateReservedOrders($user);
        $s = DB::table('baggage_schedules')->where('id', $scheduleId)->lockForUpdate()->first();
        if ($s->status !== 'open') {
            return $activated;
        }
        $left = $s->quota_grams === null ? PHP_INT_MAX : $s->quota_grams - $this->usedGrams($scheduleId);

        // 1. Pesanan yang sudah selesai dibelanjakan dan belum punya kuota (paling lama dulu).
        $waiting = Order::where('status', OrderStatus::MenungguBagasi)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('baggage_loads')->whereColumn('baggage_loads.order_id', 'orders.id'))
            ->orderBy('status_changed_at')->orderBy('id')
            ->lockForUpdate()->get();

        $assigned = $activated;
        foreach ($waiting as $order) {
            $w = $this->orderWeight($order->id);
            if ($w > $left) {
                continue;
            }
            $this->attach($scheduleId, $order, $w, $user);
            $left -= $w;
            $assigned[] = $order->number;
        }

        // 2. Pesanan lunas yang masih dibelanjakan: pesan kuota sekarang (belum "dalam perjalanan").
        $shopping = Order::where('status', OrderStatus::BelanjaMesir)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('baggage_loads')->whereColumn('baggage_loads.order_id', 'orders.id'))
            ->orderBy('status_changed_at')->orderBy('id')
            ->lockForUpdate()->get();
        foreach ($shopping as $order) {
            $w = $this->orderWeight($order->id);
            if ($w < 1 || $w > $left) {
                continue;
            }
            $this->reserve($scheduleId, $order, $w, $user);
            $left -= $w;
        }

        // 3. Restok gudang yang belum punya kuota.
        $needs = DB::table('restock_needs as r')->where('r.status', 'open')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('baggage_restocks')->whereColumn('baggage_restocks.restock_need_id', 'r.id'))
            ->orderBy('r.id')->get(['r.id', 'r.product_id', 'r.qty_needed', 'r.qty_fulfilled']);
        foreach ($needs as $need) {
            $w = $this->restockWeight($need);
            if ($w < 1 || $w > $left) {
                continue;
            }
            DB::table('baggage_restocks')->insert(['baggage_schedule_id' => $scheduleId, 'restock_need_id' => $need->id, 'weight_grams' => $w, 'assigned_at' => now()]);
            $left -= $w;
        }

        $this->costs->recomputeSchedule($scheduleId);

        return $assigned;
    }

    /** Pesan kuota untuk pesanan yang masih dibelanjakan. Status pesanan tidak berubah. */
    private function reserve(int $scheduleId, Order $order, int $grams, ?User $user): void
    {
        DB::table('baggage_loads')->insert(['baggage_schedule_id' => $scheduleId, 'order_id' => $order->id, 'weight_grams' => $grams, 'reserved' => true, 'assigned_at' => now()]);
        $date = DB::table('baggage_schedules')->where('id', $scheduleId)->value('depart_date');
        $this->orders->history($order, $order->status, $order->status, $user, 'Kuota bagasi dipesan untuk jadwal '.\Carbon\Carbon::parse($date)->locale('id')->translatedFormat('j F Y'));
    }

    /**
     * Pesanan yang kuotanya sudah dipesan dan kini selesai dibelanjakan langsung "dalam perjalanan"
     * di jadwal yang sama; baris terima gudang baru dibuat sekarang.
     *
     * @return list<string>
     */
    public function activateReservedOrders(?User $user): array
    {
        $done = [];
        $orders = Order::where('status', OrderStatus::MenungguBagasi)
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('baggage_loads')->whereColumn('baggage_loads.order_id', 'orders.id')->where('baggage_loads.reserved', true))
            ->orderBy('status_changed_at')->orderBy('id')->lockForUpdate()->get();
        foreach ($orders as $order) {
            $load = DB::table('baggage_loads')->where('order_id', $order->id)->lockForUpdate()->first();
            $w = $this->orderWeight($order->id);
            DB::table('baggage_loads')->where('id', $load->id)->update(['reserved' => false, 'weight_grams' => $w, 'assigned_at' => now()]);
            $this->addInbound((int) $load->baggage_schedule_id, $order->id, +1);
            $date = DB::table('baggage_schedules')->where('id', $load->baggage_schedule_id)->value('depart_date');
            $order->update(['status' => OrderStatus::DalamBagasi, 'status_changed_at' => now()]);
            $this->orders->history($order, OrderStatus::MenungguBagasi, OrderStatus::DalamBagasi, $user, 'Masuk jadwal bagasi '.\Carbon\Carbon::parse($date)->locale('id')->translatedFormat('j F Y').' (kuota sudah dipesan)');
            $this->costs->recomputeSchedule((int) $load->baggage_schedule_id);
            $done[] = $order->number;
        }

        return $done;
    }

    /** Lepas kuota yang dipesan pesanan (dipakai saat pesanan dibatalkan). Kuota yang sudah terpakai (dalam perjalanan) tidak disentuh. */
    public function releaseReservation(int $orderId, ?User $user = null): void
    {
        $deleted = DB::table('baggage_loads')->where('order_id', $orderId)->where('reserved', true)->delete();
        if ($deleted) {
            $this->matchWaiting($user);
        }
    }

    public function releaseRestock(int $restockNeedId, ?User $user = null): void
    {
        if (DB::table('baggage_restocks')->where('restock_need_id', $restockNeedId)->delete()) {
            $this->matchWaiting($user);
        }
    }

    /**
     * Cocokkan semua pesanan yang menunggu ke jadwal yang akan datang, dari yang paling dekat berangkat.
     * Dipanggil otomatis saat pesanan selesai dibelanjakan, dan bisa dijalankan manual oleh Owner.
     * @return list<string> nomor pesanan yang berhasil dipasang
     */
    public function matchWaiting(?User $user = null): array
    {
        $assigned = $this->activateReservedOrders($user); // juga bila jadwalnya sudah lewat
        $schedules = DB::table('baggage_schedules')->where('status', 'open')
            ->where('depart_date', '>=', now()->toDateString())
            ->orderBy('depart_date')->orderBy('id')->pluck('id');
        foreach ($schedules as $sid) {
            $assigned = [...$assigned, ...$this->fill((int) $sid, $user)];
        }

        return $assigned;
    }

    private function attach(int $scheduleId, Order $order, int $grams, ?User $user): void
    {
        DB::table('baggage_loads')->insert(['baggage_schedule_id' => $scheduleId, 'order_id' => $order->id, 'weight_grams' => $grams, 'assigned_at' => now()]);
        $this->addInbound($scheduleId, $order->id, +1);

        $date = DB::table('baggage_schedules')->where('id', $scheduleId)->value('depart_date');
        $order->update(['status' => OrderStatus::DalamBagasi, 'status_changed_at' => now()]);
        $this->orders->history($order, OrderStatus::MenungguBagasi, OrderStatus::DalamBagasi, $user, 'Dipasang ke jadwal bagasi '.\Carbon\Carbon::parse($date)->locale('id')->translatedFormat('j F Y'));
    }

    /** Tambah/kurangi baris "Barang Diterima dari Mesir" (satu baris per kitab per jadwal). */
    private function addInbound(int $scheduleId, int $orderId, int $sign): void
    {
        $lines = DB::table('order_items')->where('order_id', $orderId)->where('qty_to_buy', '>', 0)->get(['product_id', 'qty_to_buy']);
        foreach ($lines as $l) {
            $row = DB::table('inbound_lines')->where('baggage_schedule_id', $scheduleId)->where('product_id', $l->product_id)->lockForUpdate()->first();
            if ($row) {
                $qty = $row->qty + $sign * $l->qty_to_buy;
                $qty > 0
                    ? DB::table('inbound_lines')->where('id', $row->id)->update(['qty' => $qty, 'updated_at' => now()])
                    : DB::table('inbound_lines')->where('id', $row->id)->delete();
            } elseif ($sign > 0) {
                DB::table('inbound_lines')->insert(['baggage_schedule_id' => $scheduleId, 'product_id' => $l->product_id, 'qty' => $l->qty_to_buy, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    private function hasReceived(int $scheduleId): bool
    {
        return DB::table('inbound_lines')->where('baggage_schedule_id', $scheduleId)->whereNotNull('received_at')->exists();
    }

    /** Pindahkan semua pesanan ke jadwal lain (dipakai sebelum menghapus). */
    public function moveAll(int $fromId, int $toId, User $owner): int
    {
        return DB::transaction(function () use ($fromId, $toId, $owner) {
            if ($fromId === $toId) {
                throw ValidationException::withMessages(['target_id' => 'Pilih jadwal lain.']);
            }
            if ($this->hasReceived($fromId)) {
                throw ValidationException::withMessages(['target_id' => 'Sebagian kitab dari jadwal ini sudah diterima gudang, jadi pesanannya tidak bisa dipindah.']);
            }
            $to = DB::table('baggage_schedules')->where('id', $toId)->lockForUpdate()->first();
            if (! $to || $to->status !== 'open') {
                throw ValidationException::withMessages(['target_id' => 'Jadwal tujuan tidak tersedia.']);
            }
            $moving = $this->usedGrams($fromId);
            if ($to->quota_grams !== null && $this->usedGrams($toId) + $moving > $to->quota_grams) {
                throw ValidationException::withMessages(['target_id' => 'Kuota jadwal tujuan tidak cukup ('.round($moving / 1000, 1).' kg perlu dipindah).']);
            }

            $loads = DB::table('baggage_loads')->where('baggage_schedule_id', $fromId)->get();
            $toDate = \Carbon\Carbon::parse($to->depart_date)->locale('id')->translatedFormat('j F Y');
            DB::table('baggage_restocks')->where('baggage_schedule_id', $fromId)->update(['baggage_schedule_id' => $toId]);
            foreach ($loads as $l) {
                if (! $l->reserved) {
                    $this->addInbound($fromId, $l->order_id, -1);
                }
                DB::table('baggage_loads')->where('id', $l->id)->update(['baggage_schedule_id' => $toId]);
                if (! $l->reserved) {
                    $this->addInbound($toId, $l->order_id, +1);
                }
                $order = Order::find($l->order_id);
                $this->orders->history($order, $order->status, $order->status, $owner, "Dipindah ke jadwal bagasi {$toDate}");
            }
            $this->costs->recomputeSchedule($toId);
            Audit::log('baggage.move', null, ['schedule_id' => $fromId], ['schedule_id' => $toId, 'orders' => count($loads)]);

            return count($loads);
        });
    }

    public function delete(int $id, User $owner): void
    {
        DB::transaction(function () use ($id) {
            if (DB::table('baggage_loads')->where('baggage_schedule_id', $id)->exists() || DB::table('baggage_restocks')->where('baggage_schedule_id', $id)->exists()) {
                throw ValidationException::withMessages(['delete' => 'Jadwal ini masih dipakai pesanan. Pindahkan dulu pesanannya ke jadwal lain.']);
            }
            DB::table('inbound_lines')->where('baggage_schedule_id', $id)->delete();
            DB::table('baggage_schedules')->where('id', $id)->delete();
        });
        Audit::log('baggage.delete', null, ['schedule_id' => $id]);
    }
}
