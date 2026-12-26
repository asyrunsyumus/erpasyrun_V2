<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kebutuhan belanja Mesir bisa ditahan: kitabnya kosong di Mesir atau batal dibeli (held_reason: kosong | batal).
 * Status kebutuhan tetap 'open' supaya pesanannya tidak maju sebelum Admin mengubah atau membatalkan order.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['purchase_needs', 'restock_needs'] as $table) {
            if (Schema::hasColumn($table, 'held_reason')) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) {
                $t->string('held_reason', 20)->nullable();
                $t->string('held_note')->nullable();
                $t->timestamp('held_at')->nullable();
                $t->foreignId('held_by')->nullable()->constrained('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['purchase_needs', 'restock_needs'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropConstrainedForeignId('held_by');
                $t->dropColumn(['held_reason', 'held_note', 'held_at']);
            });
        }
    }
};
