<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kuota bagasi dipesan lebih awal:
 *  - pesanan yang sudah lunas memesan kuota sebelum selesai dibelanjakan (baggage_loads.reserved = true),
 *  - restok gudang memesan kuota begitu dibuat (tabel baggage_restocks).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('baggage_loads', function (Blueprint $t) {
            $t->boolean('reserved')->default(false)->after('weight_grams');
        });

        Schema::create('baggage_restocks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('baggage_schedule_id')->constrained()->restrictOnDelete();
            $t->foreignId('restock_need_id')->unique()->constrained('restock_needs')->cascadeOnDelete();
            $t->unsignedInteger('weight_grams');
            $t->timestamp('assigned_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('baggage_restocks');
        Schema::table('baggage_loads', function (Blueprint $t) {
            $t->dropColumn('reserved');
        });
    }
};
