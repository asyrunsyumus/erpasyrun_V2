<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Customer;
use App\Models\Maktabah;
use App\Models\Product;
use App\Models\User;
use App\Services\StockLedger;
use App\Support\Audit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class KosongkanDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_refuses_without_confirm_flag()
    {
        Maktabah::create(['name' => 'Dar al-Salam']);
        $this->artisan('erp:kosongkan-data')->assertExitCode(1);
        $this->assertSame(1, Maktabah::count());
    }

    public function test_keep_users_empties_data_but_keeps_all_accounts_and_settings()
    {
        $ids = [
            User::factory()->role(Role::Owner)->create()->id,
            User::factory()->role(Role::Admin)->create()->id,
            User::factory()->role(Role::Gudang)->create()->id,
        ];
        $m = Maktabah::create(['name' => 'Dar al-Salam']);
        Product::create(['title_latin' => 'Arbain', 'primary_maktabah_id' => $m->id, 'price_egp' => 1, 'price_regular' => 1, 'price_reseller' => 1]);
        Customer::create(['name' => 'Ahmad', 'type' => 'reguler']);
        DB::table('settings')->insert(['key' => 'biteship_api_key', 'value' => 'terenkripsi']);

        $this->artisan('erp:kosongkan-data', ['--confirm' => true, '--keep-users' => true])->assertExitCode(0);

        $this->assertSame(0, Maktabah::withTrashed()->count() + Product::withTrashed()->count() + Customer::withTrashed()->count());
        $this->assertEqualsCanonicalizing($ids, DB::table('users')->pluck('id')->all());
        $this->assertSame('terenkripsi', DB::table('settings')->where('key', 'biteship_api_key')->value('value'));
    }

    /** Serah terima: hapus transaksi (order, pembatalan, belanja Mesir, bagasi, gudang, stok), master dan akun utuh. */
    public function test_transaksi_saja_empties_transactions_and_keeps_master_data()
    {
        Storage::fake('local');
        $owner = User::factory()->role(Role::Owner)->create();
        $admin = User::factory()->role(Role::Admin)->create();
        User::factory()->role(Role::Gudang)->create();
        $m = Maktabah::create(['name' => 'Dar al-Salam']);
        $p = Product::create(['title_latin' => 'Arbain', 'primary_maktabah_id' => $m->id, 'weight_grams' => 300, 'price_egp' => 1, 'price_regular' => 100000, 'price_reseller' => 80000]);
        $c = Customer::create(['name' => 'Ahmad', 'type' => 'reguler']);
        app(StockLedger::class)->move($p->id, 10, 'import_awal', null, 50000);
        $this->actingAs($admin)->post('/orders', [
            'customer_id' => $c->id, 'channel' => 'whatsapp', 'payment_status' => 'paid', 'discount' => 0,
            'items' => [['product_id' => $p->id, 'qty' => 2]],
        ])->assertSessionHasNoErrors();
        $schedule = DB::table('baggage_schedules')->insertGetId(['depart_date' => now()->toDateString(), 'carrier_contact' => '0812', 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('purchases')->insert(['product_id' => $p->id, 'maktabah_id' => $m->id, 'qty' => 5, 'price_egp' => 100, 'rate' => 300, 'cost_idr' => 150000, 'purchased_at' => now()->toDateString(), 'user_id' => $owner->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('inbound_lines')->insert(['baggage_schedule_id' => $schedule, 'product_id' => $p->id, 'qty' => 5, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('expenses')->insert(['category' => 'bagasi', 'amount' => 90000, 'spent_at' => now()->toDateString(), 'baggage_schedule_id' => $schedule, 'user_id' => $owner->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('settings')->insert(['key' => 'default_rate', 'value' => '3125000']);
        Storage::disk('local')->put('shipping-labels/uji.pdf', 'x');
        $this->assertGreaterThan(0, DB::table('orders')->count() + DB::table('order_items')->count() + DB::table('stock_movements')->count());
        $this->actingAs($owner);
        Audit::log('settings.everpro');
        $auditBefore = DB::table('audit_logs')->count();
        $this->assertGreaterThan(0, $auditBefore);

        // Pengecekan tidak menghapus apa pun.
        $this->artisan('erp:kosongkan-data', ['--transaksi-saja' => true, '--cek' => true])->assertExitCode(0);
        $this->assertSame(1, DB::table('orders')->count());

        $this->artisan('erp:kosongkan-data', ['--transaksi-saja' => true, '--confirm' => true])->assertExitCode(0);

        foreach (['orders', 'order_items', 'invoices', 'shipments', 'cancellations', 'purchases', 'purchase_needs', 'baggage_schedules', 'baggage_loads', 'inbound_lines', 'indo_purchases', 'stock_movements', 'product_stock', 'stock_counts', 'notifications'] as $t) {
            $this->assertSame(0, DB::table($t)->count(), "$t seharusnya kosong");
        }
        // Master, akun, pengaturan, biaya, dan log tetap; biaya hanya lepas dari jadwal yang dihapus.
        $this->assertSame(1, Maktabah::count());
        $this->assertSame(1, Product::count());
        $this->assertSame(1, Customer::count());
        $this->assertSame(3, DB::table('users')->count());
        $this->assertSame('3125000', DB::table('settings')->where('key', 'default_rate')->value('value'));
        $this->assertSame(1, DB::table('expenses')->count());
        $this->assertNull(DB::table('expenses')->value('baggage_schedule_id'));
        $this->assertSame($auditBefore, DB::table('audit_logs')->count());
        Storage::disk('local')->assertMissing('shipping-labels/uji.pdf');

        // Stok kembali nol dan bisa dipakai lagi.
        app(StockLedger::class)->move($p->id, 3, 'import_awal', null, 0);
        $this->assertSame(3, (int) DB::table('product_stock')->where('product_id', $p->id)->value('qty'));
    }

    public function test_empties_data_and_keeps_owner_and_settings()
    {
        $owner = User::factory()->role(Role::Owner)->create();
        User::factory()->role(Role::Admin)->create();
        User::factory()->role(Role::Mesir)->create();
        User::factory()->role(Role::Gudang)->create();
        $m = Maktabah::create(['name' => 'Dar al-Salam']);
        Product::create(['title_latin' => 'Arbain', 'primary_maktabah_id' => $m->id, 'price_egp' => 1, 'price_regular' => 1, 'price_reseller' => 1]);
        Customer::create(['name' => 'Ahmad', 'type' => 'reguler']);
        DB::table('settings')->insert(['key' => 'default_rate', 'value' => '3125000']);

        $this->artisan('erp:kosongkan-data', ['--confirm' => true])->assertExitCode(0);

        $this->assertSame(0, Maktabah::withTrashed()->count());
        $this->assertSame(0, Product::withTrashed()->count());
        $this->assertSame(0, Customer::withTrashed()->count());
        $this->assertSame([$owner->id], DB::table('users')->pluck('id')->all());
        $this->assertSame('3125000', DB::table('settings')->where('key', 'default_rate')->value('value'));
    }
}
