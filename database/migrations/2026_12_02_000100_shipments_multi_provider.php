<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengiriman bisa lewat beberapa penyedia (Biteship, Everpro). Pengiriman yang dibatalkan boleh
 * dibooking ulang, jadi order_id tidak lagi unik (yang aktif dijaga di kode).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $t) {
            $t->string('provider', 20)->default('biteship')->after('order_id');
            $t->string('label_url', 500)->nullable()->after('waybill_id');
            // kode layanan Everpro (rate_code) bisa lebih panjang dari 40 karakter
            $t->string('courier_company', 100)->change();
            $t->string('courier_type', 100)->change();
            $t->dropForeign(['order_id']);
            $t->dropUnique(['order_id']);
        });
        Schema::table('shipments', function (Blueprint $t) {
            $t->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
            $t->index(['order_id', 'status']);
            $t->index(['provider', 'waybill_id']);
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $t) {
            $t->dropIndex(['provider', 'waybill_id']);
            $t->dropIndex(['order_id', 'status']);
        });
        Schema::table('shipments', function (Blueprint $t) {
            $t->dropColumn(['provider', 'label_url']);
        });
    }
};
