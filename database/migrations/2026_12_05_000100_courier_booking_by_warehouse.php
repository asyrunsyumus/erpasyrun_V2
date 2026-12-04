<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Booking kurir dilakukan Tim Gudang memakai ekspedisi yang dipilih saat order dibuat:
 *  - orders menyimpan pilihan kurir dari cek ongkir di form Order baru,
 *  - shipments mencatat cara serah (drop/pickup) dan jadwal jemput.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->string('courier_company', 100)->nullable()->after('shipping_fee');
            $t->string('courier_type', 100)->nullable()->after('courier_company');
            $t->string('courier_label', 150)->nullable()->after('courier_type');
        });
        Schema::table('shipments', function (Blueprint $t) {
            $t->string('shipment_type', 10)->default('drop')->after('courier_type');
            $t->timestamp('pickup_at')->nullable()->after('shipment_type');
        });
    }

    public function down(): void
    {
        Schema::table('shipments', fn (Blueprint $t) => $t->dropColumn(['shipment_type', 'pickup_at']));
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn(['courier_company', 'courier_type', 'courier_label']));
    }
};
