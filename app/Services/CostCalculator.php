<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Modal (HPP) per kitab dalam pesanan — prinsip P4.
 *
 *   modal baris = (bagian dari stok × biaya rata-rata saat diambil)
 *               + (bagian dibeli × harga beli EGP × kurs, sesuai alokasi belanja)
 *               + (bagian dibeli × berat × ongkos bagasi per gram jadwalnya)
 *   unit_cost   = modal baris ÷ jumlah
 *
 * unit_cost baru diisi bila semua komponen sudah diketahui; selain itu null (belum final).
 */
class CostCalculator
{
    public function recomputeOrder(int $orderId): void
    {
        $perGram = $this->bagasiPerGram($orderId);

        $items = DB::table('order_items as i')->join('products as p', 'p.id', '=', 'i.product_id')
            ->where('i.order_id', $orderId)->get(['i.*', 'p.weight_grams']);

        foreach ($items as $i) {
            $cost = 0.0;
            $known = true;

            if ($i->qty_from_stock > 0) {
                $cost += (float) DB::table('stock_movements')->where('type', 'order_pick')->where('ref_type', 'order_item')->where('ref_id', $i->id)
                    ->get(['qty', 'unit_cost_idr'])->sum(fn ($m) => -$m->qty * $m->unit_cost_idr); // dihitung di PHP: qty bisa plus (order diubah), kolom modal unsigned
            }

            if ($i->qty_to_buy > 0) {
                $alloc = DB::table('purchase_allocations as a')
                    ->join('purchase_needs as n', 'n.id', '=', 'a.purchase_need_id')
                    ->join('purchases as pu', 'pu.id', '=', 'a.purchase_id')
                    ->where('n.order_item_id', $i->id)
                    ->selectRaw('COALESCE(SUM(a.qty),0) as q, COALESCE(SUM(a.qty * pu.cost_idr / pu.qty),0) as c')
                    ->first();
                if ((int) $alloc->q < $i->qty_to_buy || $perGram === null) {
                    $known = false;
                } else {
                    $cost += (float) $alloc->c + $i->qty_to_buy * $i->weight_grams * $perGram;
                }
            }

            DB::table('order_items')->where('id', $i->id)->update([
                'unit_cost' => $known ? (int) round($cost / $i->qty) : null,
                'updated_at' => now(),
            ]);
        }
    }

    /** Ongkos bagasi per gram untuk jadwal pesanan ini; null bila belum terpasang jadwal. */
    private function bagasiPerGram(int $orderId): ?float
    {
        $loads = DB::table('baggage_loads')->where('order_id', $orderId)->get(['baggage_schedule_id', 'weight_grams']);
        if ($loads->isEmpty()) {
            return null;
        }
        // Pesanan yang dipecah ke beberapa jadwal: ongkos baru diketahui setelah semua kitabnya punya jadwal.
        $need = (int) DB::table('order_items')->where('order_id', $orderId)->sum('qty_to_buy');
        $placed = (int) DB::table('baggage_load_items as li')->join('baggage_loads as l', 'l.id', '=', 'li.baggage_load_id')->where('l.order_id', $orderId)->sum('li.qty');
        if ($placed < $need) {
            return null;
        }

        // Rata-rata tertimbang ongkos per gram dari setiap jadwal yang dipakai.
        $totalCost = 0.0;
        $totalGrams = 0;
        foreach ($loads as $l) {
            $cost = (int) DB::table('baggage_schedules')->where('id', $l->baggage_schedule_id)->value('cost_idr');
            $grams = (int) DB::table('baggage_loads')->where('baggage_schedule_id', $l->baggage_schedule_id)->sum('weight_grams');
            $totalCost += $grams > 0 ? $cost / $grams * (int) $l->weight_grams : 0;
            $totalGrams += (int) $l->weight_grams;
        }

        return $totalGrams > 0 ? $totalCost / $totalGrams : 0.0;
    }

    public function recomputeSchedule(int $scheduleId): void
    {
        foreach (DB::table('baggage_loads')->where('baggage_schedule_id', $scheduleId)->pluck('order_id') as $oid) {
            $this->recomputeOrder((int) $oid);
        }
    }
}
