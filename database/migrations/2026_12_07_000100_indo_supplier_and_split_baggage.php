<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 1. Supplier Indonesia: kitab dari maktabah berawalan "(Indo)" tidak ikut daftar belanja Mesir.
 *    Pesanan punya jalur sendiri (belanja di Indo → dalam perjalanan → diterima Gudang), dicatat di indo_purchases.
 * 2. Pesanan boleh dipecah ke dua jadwal bagasi atau lebih: satu pesanan bisa punya beberapa baris baggage_loads
 *    (satu per jadwal), dan baggage_load_items mencatat kitab apa saja yang ikut di tiap jadwal.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Status pesanan jadi string biasa supaya status baru ('belanja_indo', 'perjalanan_indo') bisa dipakai.
        Schema::table('orders', function (Blueprint $t) {
            $t->string('status', 32)->change(); // indeks yang sudah ada tetap dipertahankan
        });

        // MySQL tidak bisa membatalkan perubahan struktur bila gagal di tengah, jadi setiap langkah dibuat
        // aman diulang (dipakai ulang bila migrasi sempat setengah jalan).
        if (! Schema::hasColumn('order_items', 'qty_indo')) {
            Schema::table('order_items', function (Blueprint $t) {
                $t->unsignedInteger('qty_indo')->default(0)->after('qty_to_buy');
            });
        }

        if (! Schema::hasTable('indo_purchases')) {
            Schema::create('indo_purchases', function (Blueprint $t) {
                $t->id();
                $t->foreignId('order_id')->unique()->constrained()->cascadeOnDelete();
                $t->string('status', 20)->default('to_order')->index(); // to_order | ordered | arrived | cancelled
                $t->string('note', 255)->nullable();
                $t->timestamp('ordered_at')->nullable();
                $t->foreignId('ordered_by')->nullable()->constrained('users');
                $t->timestamp('arrived_at')->nullable();
                $t->foreignId('arrived_by')->nullable()->constrained('users');
                $t->timestamps();
            });
        }

        // Kunci asing order_id memakai indeks unik lama; beri indeks biasa dulu agar indeks unik boleh dilepas (MySQL).
        if (! Schema::hasIndex('baggage_loads', 'baggage_loads_order_id_index')) {
            Schema::table('baggage_loads', function (Blueprint $t) {
                $t->index('order_id');
            });
        }
        if (Schema::hasIndex('baggage_loads', 'baggage_loads_order_id_unique')) {
            Schema::table('baggage_loads', function (Blueprint $t) {
                $t->dropUnique(['order_id']);
            });
        }
        if (! Schema::hasIndex('baggage_loads', 'baggage_loads_baggage_schedule_id_order_id_unique')) {
            Schema::table('baggage_loads', function (Blueprint $t) {
                $t->unique(['baggage_schedule_id', 'order_id']);
            });
        }

        $fresh = ! Schema::hasTable('baggage_load_items');
        if ($fresh) {
            Schema::create('baggage_load_items', function (Blueprint $t) {
                $t->id();
                $t->foreignId('baggage_load_id')->constrained('baggage_loads')->cascadeOnDelete();
                $t->foreignId('product_id')->constrained()->restrictOnDelete();
                $t->unsignedInteger('qty');
                $t->unique(['baggage_load_id', 'product_id']);
            });
        }

        // Data lama: kebutuhan belanja Mesir untuk kitab supplier Indonesia yang belum dibeli sama sekali
        // dipindah ke jalur Indo supaya tidak lagi muncul di daftar belanja Mesir.
        $moved = [];
        $needs = DB::table('purchase_needs as n')->join('products as p', 'p.id', '=', 'n.product_id')->join('maktabahs as m', 'm.id', '=', 'p.primary_maktabah_id')
            ->where('n.status', 'open')->where('n.qty_fulfilled', 0)->where('m.name', 'like', '(Indo)%')
            ->get(['n.id', 'n.order_item_id']);
        foreach ($needs as $n) {
            $item = DB::table('order_items')->where('id', $n->order_item_id)->first();
            if (! $item) {
                continue;
            }
            DB::table('order_items')->where('id', $item->id)->update(['qty_to_buy' => 0, 'qty_indo' => (int) $item->qty_indo + (int) $item->qty_to_buy]);
            DB::table('purchase_needs')->where('id', $n->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
            $moved[$item->order_id] = true;
        }
        foreach (array_keys($moved) as $orderId) {
            $order = DB::table('orders')->where('id', $orderId)->first();
            DB::table('indo_purchases')->insertOrIgnore(['order_id' => $orderId, 'status' => 'to_order', 'created_at' => now(), 'updated_at' => now()]);
            if ($order->status !== 'belanja_mesir') {
                continue;
            }
            $hasOpen = DB::table('purchase_needs as n')->join('order_items as i', 'i.id', '=', 'n.order_item_id')->where('i.order_id', $orderId)->where('n.status', 'open')->exists();
            if ($hasOpen) {
                continue;
            }
            $next = DB::table('order_items')->where('order_id', $orderId)->sum('qty_to_buy') > 0 ? 'menunggu_bagasi' : 'belanja_indo';
            DB::table('orders')->where('id', $orderId)->update(['status' => $next, 'status_changed_at' => now()]);
            DB::table('order_status_histories')->insert(['order_id' => $orderId, 'from_status' => 'belanja_mesir', 'to_status' => $next, 'user_id' => null, 'note' => 'Kitab supplier Indonesia dipindah ke jalur Belanja Indo', 'created_at' => now()]);
        }

        // Data lama: setiap pesanan terpasang utuh di satu jadwal, jadi seluruh kitab belanjanya ikut di jadwal itu.
        foreach ($fresh || DB::table('baggage_load_items')->doesntExist() ? DB::table('baggage_loads')->get(['id', 'order_id']) : [] as $load) {
            $rows = DB::table('order_items')->where('order_id', $load->order_id)->where('qty_to_buy', '>', 0)
                ->groupBy('product_id')->get(['product_id', DB::raw('SUM(qty_to_buy) as qty')]);
            $grams = 0;
            foreach ($rows as $r) {
                DB::table('baggage_load_items')->insert(['baggage_load_id' => $load->id, 'product_id' => $r->product_id, 'qty' => (int) $r->qty]);
                $grams += (int) $r->qty * (int) DB::table('products')->where('id', $r->product_id)->value('weight_grams');
            }
            // Kitab supplier Indonesia tidak ikut bagasi: berat dihitung ulang dari kitab Mesir saja.
            DB::table('baggage_loads')->where('id', $load->id)->update(['weight_grams' => $grams]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('baggage_load_items');
        Schema::dropIfExists('indo_purchases');
        Schema::table('order_items', function (Blueprint $t) {
            $t->dropColumn('qty_indo');
        });
    }
};
