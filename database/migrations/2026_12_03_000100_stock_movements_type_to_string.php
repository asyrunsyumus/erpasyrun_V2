<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Jenis mutasi stok jadi string biasa supaya bisa menambah jenis baru ('tambah_stok') tanpa mengubah enum. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $t) {
            $t->string('type', 30)->change();
        });
    }

    public function down(): void
    {
        // Dibiarkan: string 30 karakter kompatibel dengan nilai enum lama.
    }
};
