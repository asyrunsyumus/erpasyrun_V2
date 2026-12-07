<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Batasan lama (MySQL/MariaDB): qty_from_stock + qty_to_buy = qty. Kitab supplier Indonesia dicatat di qty_indo,
 * jadi batasan harus ikut menghitungnya; kalau tidak, menyimpan order berisi kitab "(Indo)" ditolak (galat 500).
 * SQLite (dev/tes) memang tidak memakai batasan ini.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        try {
            DB::statement('ALTER TABLE order_items DROP CONSTRAINT chk_item_split');
        } catch (\Throwable) {
            // sudah dilepas pada percobaan sebelumnya
        }
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT chk_item_split CHECK (qty_from_stock + qty_to_buy + qty_indo = qty)');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        try {
            DB::statement('ALTER TABLE order_items DROP CONSTRAINT chk_item_split');
        } catch (\Throwable) {
        }
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT chk_item_split CHECK (qty_from_stock + qty_to_buy = qty)');
    }
};
