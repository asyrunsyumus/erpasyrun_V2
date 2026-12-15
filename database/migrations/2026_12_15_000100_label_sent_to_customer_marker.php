<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Penanda resi yang sudah dikirim ke customer (WhatsApp), supaya antrean "siap dikirim" jelas. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('shipping_labels', 'sent_at')) {
            return;
        }
        Schema::table('shipping_labels', function (Blueprint $t) {
            $t->timestamp('sent_at')->nullable();
            $t->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
        });
        // Resi yang sudah ada sebelum fitur ini dianggap sudah dikirim, supaya antrean hanya berisi resi baru.
        DB::table('shipping_labels')->update(['sent_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('shipping_labels', function (Blueprint $t) {
            $t->dropConstrainedForeignId('sent_by');
            $t->dropColumn('sent_at');
        });
    }
};
