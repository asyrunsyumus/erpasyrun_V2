<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Penanda resi yang sudah diunduh/dicetak, supaya tidak dicetak dua kali (resi dobel). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('shipping_labels', 'downloaded_at')) {
            return;
        }
        Schema::table('shipping_labels', function (Blueprint $t) {
            $t->timestamp('downloaded_at')->nullable();
            $t->foreignId('downloaded_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('shipping_labels', function (Blueprint $t) {
            $t->dropConstrainedForeignId('downloaded_by');
            $t->dropColumn('downloaded_at');
        });
    }
};
