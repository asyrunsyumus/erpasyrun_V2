<?php

namespace App\Console\Commands;

use App\Enums\Role;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Mengosongkan data uji coba. Dua mode:
 *  - biasa: transaksi, master (kitab, maktabah, customer), stok, log, dan semua akun selain Owner.
 *  - --transaksi-saja: hanya data transaksi (order & invoice, pembatalan, belanja Mesir, jadwal bagasi,
 *    progres gudang, stok ready). Master, biaya, log aktivitas, akun, dan pengaturan toko tetap.
 * Pengaturan toko dan akun Owner selalu tetap. Hanya dijalankan dengan --confirm; --cek hanya menghitung.
 * Jalankan backup dulu.
 */
class KosongkanData extends Command
{
    protected $signature = 'erp:kosongkan-data
        {--confirm : Wajib untuk menghapus. Tanpa flag ini (dan tanpa --cek) perintah tidak menghapus apa pun}
        {--cek : Hanya tampilkan jumlah baris yang akan dihapus, tanpa menghapus}
        {--keep-users : Pertahankan semua akun (dan sesi login); hanya data lain yang dikosongkan}
        {--transaksi-saja : Hanya data transaksi dan stok; kitab, maktabah, customer, biaya, log, dan akun tetap}';

    protected $description = 'Kosongkan data uji coba (semua, atau hanya transaksi dengan --transaksi-saja)';

    /** Data transaksi, anak lebih dulu supaya aman walau pembatas kunci asing aktif. */
    private const TRANSAKSI = [
        // Order & Invoice, resi, dan progres gudang
        'packing_checks', 'order_status_histories', 'invoices', 'shipping_labels', 'shipments', 'indo_purchases',
        'baggage_load_items', 'baggage_loads', 'order_items', 'orders',
        // Pembatalan
        'cancellations',
        // Belanja Mesir (kebutuhan, belanja, kedatangan)
        'purchase_allocations', 'purchase_arrivals', 'baggage_restocks', 'restock_needs', 'purchase_needs', 'purchases',
        // Jadwal bagasi
        'inbound_lines', 'baggage_schedules',
        // Stok ready
        'stock_count_lines', 'stock_counts', 'stock_movements', 'product_stock',
        // Pemberitahuan yang menaut ke order/belanja di atas
        'notifications',
    ];

    /** Hanya dikosongkan pada mode lengkap. */
    private const LAINNYA = [
        'expenses', 'audit_logs', 'imports',
        'product_maktabah', 'products', 'categories', 'customers', 'maktabahs',
        'sessions', 'password_reset_tokens',
    ];

    /** File privat milik data transaksi. */
    private const FILES_TRANSAKSI = ['shipping-labels', 'refund-proofs'];

    /** File privat milik data master. */
    private const FILES_MASTER = ['product-photos', 'imports'];

    public function handle(): int
    {
        $transaksiSaja = (bool) $this->option('transaksi-saja');
        $keepUsers = (bool) $this->option('keep-users');

        $tables = self::TRANSAKSI;
        if (! $transaksiSaja) {
            $tables = array_merge($tables, self::LAINNYA);
            // Dengan --keep-users, sesi login dan token reset password ikut dipertahankan.
            if ($keepUsers) {
                $tables = array_values(array_diff($tables, ['sessions', 'password_reset_tokens']));
            }
        }
        $tables = array_values(array_filter($tables, fn (string $t) => Schema::hasTable($t)));

        if ($this->option('cek')) {
            foreach ($tables as $t) {
                $this->line(sprintf('%-24s %d baris', $t, DB::table($t)->count()));
            }
            $this->info('Hanya penghitungan, tidak ada yang dihapus.');

            return self::SUCCESS;
        }

        if (! $this->option('confirm')) {
            $this->error('Belum dijalankan. Tambahkan --confirm untuk benar-benar menghapus. Pastikan backup sudah diunduh.');

            return self::FAILURE;
        }

        Schema::disableForeignKeyConstraints();
        try {
            DB::transaction(function () use ($tables, $transaksiSaja, $keepUsers) {
                foreach ($tables as $t) {
                    DB::table($t)->delete();
                }
                if ($transaksiSaja) {
                    // Biaya tetap ada; tautannya ke jadwal bagasi yang dihapus dilepas (bukan dibiarkan menggantung).
                    DB::table('expenses')->whereNotNull('baggage_schedule_id')->update(['baggage_schedule_id' => null]);
                } elseif (! $keepUsers) {
                    // Akun selain Owner dihapus (kecuali --keep-users); Owner selalu tetap.
                    DB::table('users')->where('role', '!=', Role::Owner->value)->delete();
                }
            });
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        $dirs = $transaksiSaja ? self::FILES_TRANSAKSI : array_merge(self::FILES_TRANSAKSI, self::FILES_MASTER);
        foreach ($dirs as $dir) {
            if (Storage::disk('local')->exists($dir)) {
                Storage::disk('local')->deleteDirectory($dir);
            }
        }

        $this->info(match (true) {
            $transaksiSaja => 'Data transaksi dan stok dikosongkan. Kitab, maktabah, customer, biaya, log, akun, dan pengaturan toko tetap.',
            $keepUsers => 'Data dikosongkan. Semua akun dan pengaturan toko tetap.',
            default => 'Data dikosongkan. Akun Owner dan pengaturan toko tetap.',
        });

        return self::SUCCESS;
    }
}
