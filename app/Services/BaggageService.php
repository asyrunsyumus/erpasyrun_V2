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

    /**
     * Kitab Mesir pesanan yang belum punya kuota di jadwal mana pun: product_id => ['qty' => sisa, 'w' => gram per buah].
     *
     * @return array<int, array{qty:int, w:int}>
     */
    public function unallocated(int $orderId): array
    {
        $need = DB::table('order_items as i')->join('products as p', 'p.id', '=', 'i.product_id')
            ->where('i.order_id', $orderId)->where('i.qty_to_buy', '>', 0)
            ->groupBy('i.product_id', 'p.weight_grams')
            ->get(['i.product_id', DB::raw('SUM(i.qty_to_buy) as qty'), 'p.weight_grams']);
        $got = DB::table('baggage_load_items as li')->join('baggage_loads as l', 'l.id', '=', 'li.baggage_load_id')
            ->where('l.order_id', $orderId)->groupBy('li.product_id')
            ->get(['li.product_id', DB::raw('SUM(li.qty) as qty')])->pluck('qty', 'product_id');

        $out = [];
        foreach ($need as $n) {
            $rem = (int) $n->qty - (int) ($got[$n->product_id] ?? 0);
            if ($rem > 0) {
                $out[(int) $n->product_id] = ['qty' => $rem, 'w' => (int) $n->weight_grams];
            }
        }

        return $out;
    }

    /** Berat kitab pesanan yang belum punya kuota (gram). */
    public function remainingWeight(int $orderId): int
    {
        return (int) array_sum(array_map(fn ($r) => $r['qty'] * $r['w'], $this->unallocated($orderId)));
    }

    /**
     * Tempatkan kitab pesanan ke jadwal ini sebanyak yang muat. Bila seluruh sisa kitab tidak muat, hanya sebagian yang
     * ikut (per buah, kitab tidak dipotong) dan sisanya menunggu jadwal berikutnya.
     *
     * @return array{placed:int, complete:bool} placed = gram yang ditempatkan sekarang; complete = semua kitab Mesir pesanan sudah punya kuota
     */
    private function allocate(int $scheduleId, Order $order, int &$left, bool $reserved): array
    {
        $rem = $this->unallocated($order->id);
        if (! $rem) {
            return ['placed' => 0, 'complete' => true];
        }
        $total = (int) array_sum(array_map(fn ($r) => $r['qty'] * $r['w'], $rem));

        $take = [];
        if ($total <= $left) {
            foreach ($rem as $pid => $r) {
                $take[$pid] = $r['qty'];
            }
        } else {
            $room = $left;
            foreach ($rem as $pid => $r) {
                $n = $r['w'] > 0 ? min($r['qty'], intdiv($room, $r['w'])) : $r['qty'];
                if ($n > 0) {
                    $take[$pid] = $n;
                    $room -= $n * $r['w'];
                }
            }
        }
        if (! $take) {
            return ['placed' => 0, 'complete' => false];
        }
        $grams = (int) array_sum(array_map(fn ($pid, $n) => $n * $rem[$pid]['w'], array_keys($take), $take));

        $load = DB::table('baggage_loads')->where('baggage_schedule_id', $scheduleId)->where('order_id', $order->id)->lockForUpdate()->first();
        if ($load) {
            DB::table('baggage_loads')->where('id', $load->id)->update(['weight_grams' => (int) $load->weight_grams + $grams, 'reserved' => (bool) $load->reserved && $reserved]);
            $loadId = (int) $load->id;
        } else {
            $loadId = (int) DB::table('baggage_loads')->insertGetId(['baggage_schedule_id' => $scheduleId, 'order_id' => $order->id, 'weight_grams' => $grams, 'reserved' => $reserved, 'assigned_at' => now()]);
        }
        foreach ($take as $pid => $n) {
            $row = DB::table('baggage_load_items')->where('baggage_load_id', $loadId)->where('product_id', $pid)->first();
            $row
                ? DB::table('baggage_load_items')->where('id', $row->id)->update(['qty' => $row->qty + $n])
                : DB::table('baggage_load_items')->insert(['baggage_load_id' => $loadId, 'product_id' => $pid, 'qty' => $n]);
        }
        if (! $reserved) {
            $this->addInboundItems($scheduleId, $take, +1);
        }
        $left -= $grams;

        return ['placed' => $grams, 'complete' => ! $this->unallocated($order->id)];
    }

    private function dateLabel(int $scheduleId): string
    {
        return \Carbon\Carbon::parse(DB::table('baggage_schedules')->where('id', $scheduleId)->value('depart_date'))->locale('id')->translatedFormat('j F Y');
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
        $date = $this->dateLabel($scheduleId);

        // 1. Pesanan yang sudah selesai dibelanjakan dan belum (seluruhnya) punya kuota, paling lama dulu.
        //    Yang tidak muat seluruhnya dipecah: sebagian kitab ikut jadwal ini, sisanya ke jadwal berikutnya.
        $waiting = Order::where('status', OrderStatus::MenungguBagasi)
            ->orderBy('status_changed_at')->orderBy('id')
            ->lockForUpdate()->get();

        $assigned = $activated;
        foreach ($waiting as $order) {
            if ($left <= 0 || ! $this->unallocated($order->id)) {
                continue;
            }
            $r = $this->allocate($scheduleId, $order, $left, false);
            if ($r['placed'] < 1 && ! $r['complete']) {
                continue;
            }
            if ($r['complete']) {
                $order->update(['status' => OrderStatus::DalamBagasi, 'status_changed_at' => now()]);
                $this->orders->history($order, OrderStatus::MenungguBagasi, OrderStatus::DalamBagasi, $user, "Dipasang ke jadwal bagasi {$date}");
                $assigned[] = $order->number;
            } else {
                $this->orders->history($order, $order->status, $order->status, $user, 'Sebagian kitab ('.round($r['placed'] / 1000, 1)." kg) dipasang ke jadwal bagasi {$date}; sisanya menunggu jadwal berikutnya");
                $assigned[] = $order->number.' (sebagian)';
            }
        }

        // 2. Pesanan lunas yang masih dibelanjakan: pesan kuota sekarang (belum "dalam perjalanan").
        $shopping = Order::where('status', OrderStatus::BelanjaMesir)
            ->orderBy('status_changed_at')->orderBy('id')
            ->lockForUpdate()->get();
        foreach ($shopping as $order) {
            if ($left <= 0 || $this->remainingWeight($order->id) < 1) {
                continue;
            }
            $r = $this->allocate($scheduleId, $order, $left, true);
            if ($r['placed'] > 0) {
                $this->orders->history($order, $order->status, $order->status, $user, ($r['complete'] ? 'Kuota bagasi dipesan' : 'Sebagian kuota bagasi dipesan').' untuk jadwal '.$date);
            }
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

    /**
     * Pesanan yang kuotanya sudah dipesan dan kini selesai dibelanjakan langsung "dalam perjalanan"
     * di jadwal yang sama; baris terima gudang baru dibuat sekarang. Bila sebagian kitabnya belum punya kuota,
     * bagian itu ikut jadwal berikutnya dan status pesanan tetap "menunggu bagasi".
     *
     * @return list<string>
     */
    public function activateReservedOrders(?User $user): array
    {
        $done = [];
        $touched = [];
        $orders = Order::where('status', OrderStatus::MenungguBagasi)
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('baggage_loads')->whereColumn('baggage_loads.order_id', 'orders.id')->where('baggage_loads.reserved', true))
            ->orderBy('status_changed_at')->orderBy('id')->lockForUpdate()->get();
        foreach ($orders as $order) {
            $dates = [];
            foreach (DB::table('baggage_loads')->where('order_id', $order->id)->where('reserved', true)->lockForUpdate()->get() as $load) {
                DB::table('baggage_loads')->where('id', $load->id)->update(['reserved' => false, 'assigned_at' => now()]);
                $this->addInboundForLoad((int) $load->id, +1);
                $dates[] = $this->dateLabel((int) $load->baggage_schedule_id);
                $touched[(int) $load->baggage_schedule_id] = true;
            }
            if ($this->unallocated($order->id)) {
                $this->orders->history($order, $order->status, $order->status, $user, 'Sebagian kitab masuk jadwal bagasi '.implode(', ', $dates).' (kuota sudah dipesan); sisanya menunggu jadwal berikutnya');
                $done[] = $order->number.' (sebagian)';
            } else {
                $order->update(['status' => OrderStatus::DalamBagasi, 'status_changed_at' => now()]);
                $this->orders->history($order, OrderStatus::MenungguBagasi, OrderStatus::DalamBagasi, $user, 'Masuk jadwal bagasi '.implode(', ', $dates).' (kuota sudah dipesan)');
                $done[] = $order->number;
            }
        }
        // Sekali per jadwal, bukan sekali per pesanan: setiap hitung ulang menyisir semua pesanan di jadwal itu.
        foreach (array_keys($touched) as $scheduleId) {
            $this->costs->recomputeSchedule($scheduleId);
        }

        return $done;
    }

    /** Lepas kuota yang dipesan pesanan (dipakai saat pesanan dibatalkan). Kuota yang sudah terpakai (dalam perjalanan) tidak disentuh. */
    public function releaseReservation(int $orderId, ?User $user = null): void
    {
        $ids = DB::table('baggage_loads')->where('order_id', $orderId)->where('reserved', true)->pluck('id');
        if ($ids->isNotEmpty()) {
            DB::table('baggage_load_items')->whereIn('baggage_load_id', $ids)->delete();
            DB::table('baggage_loads')->whereIn('id', $ids)->delete();
            $this->matchWaiting($user);
        }
    }

    /**
     * Pesanan batal saat kitabnya masih di jalan: barisnya dicabut dari "Barang Diterima dari Mesir" (yang belum dicentang),
     * karena kitab itu kini datang sebagai kedatangan "kelebihan". Beratnya tetap tercatat di jadwal (kitabnya memang ikut terbang).
     */
    public function withdrawInbound(int $orderId): void
    {
        foreach (DB::table('baggage_loads')->where('order_id', $orderId)->where('reserved', false)->get() as $load) {
            $items = DB::table('baggage_load_items')->where('baggage_load_id', $load->id)->pluck('qty', 'product_id')->all();
            $open = DB::table('inbound_lines')->where('baggage_schedule_id', $load->baggage_schedule_id)
                ->whereIn('product_id', array_keys($items))->whereNull('received_at')->pluck('product_id')->all();
            $this->addInboundItems((int) $load->baggage_schedule_id, array_intersect_key($items, array_flip($open)), -1);
            // Tanpa baris kitab, memindahkan jadwal berikutnya tidak mengurangi baris terima untuk kedua kalinya.
            DB::table('baggage_load_items')->where('baggage_load_id', $load->id)->delete();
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

    /** Tambah/kurangi baris "Barang Diterima dari Mesir" (satu baris per kitab per jadwal). @param array<int,int> $items product_id => qty */
    private function addInboundItems(int $scheduleId, array $items, int $sign): void
    {
        foreach ($items as $pid => $qty) {
            $row = DB::table('inbound_lines')->where('baggage_schedule_id', $scheduleId)->where('product_id', $pid)->lockForUpdate()->first();
            if ($row) {
                $new = $row->qty + $sign * $qty;
                $new > 0
                    ? DB::table('inbound_lines')->where('id', $row->id)->update(['qty' => $new, 'updated_at' => now()])
                    : DB::table('inbound_lines')->where('id', $row->id)->delete();
            } elseif ($sign > 0) {
                DB::table('inbound_lines')->insert(['baggage_schedule_id' => $scheduleId, 'product_id' => $pid, 'qty' => $qty, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    private function addInboundForLoad(int $loadId, int $sign): void
    {
        $load = DB::table('baggage_loads')->where('id', $loadId)->first();
        $items = DB::table('baggage_load_items')->where('baggage_load_id', $loadId)->pluck('qty', 'product_id')->all();
        $this->addInboundItems((int) $load->baggage_schedule_id, $items, $sign);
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
                    $this->addInboundForLoad((int) $l->id, -1);
                }
                $movedItems = DB::table('baggage_load_items')->where('baggage_load_id', $l->id)->pluck('qty', 'product_id')->all();
                $existing = DB::table('baggage_loads')->where('baggage_schedule_id', $toId)->where('order_id', $l->order_id)->first();
                if ($existing) {
                    // Pesanan yang dipecah sudah punya bagian di jadwal tujuan: digabung.
                    foreach (DB::table('baggage_load_items')->where('baggage_load_id', $l->id)->get() as $it) {
                        $row = DB::table('baggage_load_items')->where('baggage_load_id', $existing->id)->where('product_id', $it->product_id)->first();
                        $row
                            ? DB::table('baggage_load_items')->where('id', $row->id)->update(['qty' => $row->qty + $it->qty])
                            : DB::table('baggage_load_items')->insert(['baggage_load_id' => $existing->id, 'product_id' => $it->product_id, 'qty' => $it->qty]);
                    }
                    DB::table('baggage_loads')->where('id', $existing->id)->update(['weight_grams' => (int) $existing->weight_grams + (int) $l->weight_grams, 'reserved' => (bool) $existing->reserved && (bool) $l->reserved]);
                    DB::table('baggage_load_items')->where('baggage_load_id', $l->id)->delete();
                    DB::table('baggage_loads')->where('id', $l->id)->delete();
                } else {
                    DB::table('baggage_loads')->where('id', $l->id)->update(['baggage_schedule_id' => $toId]);
                }
                if (! $l->reserved) {
                    $this->addInboundItems($toId, $movedItems, +1);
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
