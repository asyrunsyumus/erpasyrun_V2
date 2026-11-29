<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Pengiriman yang dibooking lewat Biteship. Satu pesanan satu pengiriman. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('courier_company', 40);
            $t->string('courier_type', 40);
            $t->string('service_name', 120)->nullable();
            $t->unsignedInteger('price')->default(0);
            $t->string('biteship_order_id', 60)->nullable()->unique();
            $t->string('tracking_id', 80)->nullable();
            $t->string('waybill_id', 80)->nullable();
            $t->string('status', 40)->default('confirmed');
            $t->boolean('is_test')->default(false);
            $t->foreignId('created_by')->constrained('users');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipments');
    }
};
