<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Temuan QA: nilai stok, rumus untung, label log, hari piutang, banner ganti password, pesan validasi. */
class QaFindingsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->role(Role::Owner)->create();
        $this->admin = User::factory()->role(Role::Admin)->create();
        $this->customer = Customer::create(['name' => 'Pembeli Uji', 'type' => 'reguler']);
    }

    private function product(string $title, int $qty, int $unitCost): Product
    {
        $p = Product::create(['title_latin' => $title, 'weight_grams' => 400, 'price_regular' => 150000, 'price_reseller' => 100000]);
        app(StockLedger::class)->move($p->id, $qty, 'import_awal', null, $unitCost);

        return $p;
    }

    private function order(Product $p, int $qty, int $discount = 0, string $pay = 'paid'): Order
    {
        $this->actingAs($this->admin)->post('/orders', [
            'customer_id' => $this->customer->id, 'channel' => 'whatsapp', 'payment_status' => $pay, 'discount' => $discount,
            'items' => [['product_id' => $p->id, 'qty' => $qty]],
        ])->assertSessionHasNoErrors();

        return Order::latest('id')->first();
    }

    public function test_stock_without_cost_uses_last_purchase_as_estimate_and_is_flagged()
    {
        $withHistory = $this->product('Mushaf Ashim', 18, 0);
        $noHistory = $this->product('Kitab Tanpa Modal', 5, 0);
        $known = $this->product('Kitab Modal Jelas', 10, 40000);

        $maktabah = DB::table('maktabahs')->insertGetId(['name' => 'Maktabah Uji', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('purchases')->insert([
            'product_id' => $withHistory->id, 'maktabah_id' => $maktabah, 'qty' => 4, 'price_egp' => 100, 'rate' => 300,
            'cost_idr' => 4 * 30000, 'purchased_at' => now()->toDateString(), 'user_id' => $this->owner->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->owner)->get('/reports?tab=stok')->assertInertia(function (Assert $p) use ($withHistory, $noHistory, $known) {
            $rows = collect($p->toArray()['props']['data']['rows'])->keyBy('kitab');

            $a = $rows[$withHistory->title_latin];
            $this->assertSame(30000, $a['modal_rata']);
            $this->assertSame(18 * 30000, $a['nilai_stok']);
            $this->assertSame('perkiraan', $a['modal_status']);

            $this->assertSame('kosong', $rows[$noHistory->title_latin]['modal_status']);
            $this->assertSame(0, $rows[$noHistory->title_latin]['nilai_stok']);

            $this->assertSame('ok', $rows[$known->title_latin]['modal_status']);
            $this->assertSame(10 * 40000, $rows[$known->title_latin]['nilai_stok']);
        });
    }

    public function test_sold_items_with_zero_cost_are_flagged_as_empty_cost()
    {
        $p = $this->product('Kitab Stok Awal', 10, 0);
        $this->order($p, 2);

        $this->actingAs($this->owner)->get('/reports?tab=margin')->assertInertia(fn (Assert $r) => $r
            ->where('data.rows.0.modal', 0)
            ->where('data.rows.0.modal_kosong', 2));
    }

    public function test_dashboard_top_products_cut_order_discount_like_reports()
    {
        $p = $this->product('Fathul Qarib', 10, 60000);
        $this->order($p, 2, 20000); // bersih 280.000 - 20.000 = 280.000? subtotal 300.000 - 20.000 = 280.000; modal 120.000

        $report = null;
        $this->actingAs($this->owner)->get('/reports?tab=margin')->assertInertia(function (Assert $r) use (&$report) {
            $report = $r->toArray()['props']['data']['rows'][0];
        });

        $this->actingAs($this->owner)->get('/dashboard')->assertInertia(fn (Assert $d) => $d
            ->where('top_products.0.profit', $report['untung'])
            ->where('top_products.0.profit', 280000 - 120000));
    }

    public function test_dashboard_debtor_days_are_whole_numbers()
    {
        $p = $this->product('Fathul Qarib', 10, 60000);
        $o = $this->order($p, 1, 0, 'unpaid');
        DB::table('orders')->where('id', $o->id)->update(['created_at' => now()->subDays(3)->subHours(5)]);

        $this->actingAs($this->owner)->get('/dashboard')->assertInertia(function (Assert $d) {
            $days = $d->toArray()['props']['debtors'][0]['days'];
            $this->assertIsInt($days);
            $this->assertSame(3, $days);
        });
    }

    public function test_audit_filter_lists_every_action_in_indonesian()
    {
        $keys = ['customer.quick_create', 'shipping.book', 'shipping.waybill_manual', 'shipping.cancel_external', 'label.downloaded', 'product.quick_create', 'product.price_from_order', 'indo.ordered', 'indo.arrived', 'warehouse.receive_arrival', 'restock.create', 'stock.add', 'settings.everpro', 'settings.biteship', 'settings.shipping_provider', 'backup.download'];

        $this->actingAs($this->owner)->get('/audit')->assertInertia(function (Assert $a) use ($keys) {
            $actions = collect($a->toArray()['props']['actions'])->pluck('label', 'value');
            foreach ($keys as $k) {
                $this->assertArrayHasKey($k, $actions->all(), "Tindakan $k belum ada di filter.");
                $this->assertNotSame($k, $actions[$k]);
            }
        });
    }

    public function test_forced_password_change_shows_the_reason_banner()
    {
        $user = User::factory()->withTemporaryPassword()->create();

        $this->actingAs($user)->get('/dashboard')->assertRedirect('/settings/password');
        $this->actingAs($user)->get('/settings/password')->assertInertia(fn (Assert $a) => $a
            ->where('flash.status', 'Silakan ganti password sementara Anda sebelum mulai bekerja.'));
    }

    public function test_validation_messages_are_indonesian()
    {
        $this->actingAs($this->owner)->put('/settings/password', [
            'current_password' => 'password',
            'password' => 'pendek',
            'password_confirmation' => 'pendek',
        ])->assertSessionHasErrors(['password' => 'Password baru minimal 10 karakter.']);

        $this->actingAs($this->owner)->put('/settings/password', [
            'current_password' => 'salah-sekali',
            'password' => 'PasswordBaru123',
            'password_confirmation' => 'PasswordBaru123',
        ])->assertSessionHasErrors(['current_password' => 'Password saat ini salah.']);
    }
}
