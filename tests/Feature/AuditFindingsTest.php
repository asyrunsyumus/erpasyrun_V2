<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\Role;
use App\Models\Customer;
use App\Models\Maktabah;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\CostCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Temuan audit: pengaman harga order dan hitung ulang modal bagasi. */
class AuditFindingsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    private User $mesir;

    private Product $p;

    private Maktabah $toko;

    private Customer $cust;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('settings')->updateOrInsert(['key' => 'default_rate'], ['value' => '3000000']);
        $this->owner = User::factory()->role(Role::Owner)->create();
        $this->admin = User::factory()->role(Role::Admin)->create();
        $this->mesir = User::factory()->role(Role::Mesir)->create();
        $this->toko = Maktabah::create(['name' => 'Dar al-Salam']);
        $this->p = Product::create(['title_latin' => 'Fathul Qarib', 'weight_grams' => 400, 'primary_maktabah_id' => $this->toko->id, 'price_egp' => 8500, 'price_regular' => 150000, 'price_reseller' => 135000]);
        $this->cust = Customer::create(['name' => 'Ahmad', 'type' => 'reguler']);
    }

    private function order(int $qty = 1, ?int $unitPrice = null)
    {
        return $this->actingAs($this->admin)->post('/orders', [
            'customer_id' => $this->cust->id, 'channel' => 'whatsapp', 'payment_status' => 'paid',
            'items' => [['product_id' => $this->p->id, 'qty' => $qty, 'unit_price' => $unitPrice]],
        ]);
    }

    public function test_order_price_more_than_double_or_less_than_half_of_master_is_refused()
    {
        foreach ([1500, 1_500_000, 74_999, 300_001] as $typo) {
            $this->order(1, $typo)->assertSessionHasErrors('items');
        }
        $this->assertSame(0, Order::count());
        $this->assertSame(150000, (int) $this->p->refresh()->price_regular); // harga master tidak ikut berubah
    }

    public function test_order_price_within_double_still_updates_master_price()
    {
        $this->order(1, 170000)->assertSessionHasNoErrors();
        $this->assertSame(170000, (int) $this->p->refresh()->price_regular);
        $this->assertSame(170000, (int) DB::table('order_items')->value('unit_price'));
    }

    /** Memasang banyak pesanan sekaligus tidak menyisir jadwal yang sama berulang kali. */
    public function test_activating_many_reserved_orders_recomputes_each_schedule_once()
    {
        $this->actingAs($this->owner)->post('/baggage', ['depart_date' => now()->addDay()->toDateString(), 'carrier_contact' => 'Hamid', 'quota_kg' => null])->assertSessionHasNoErrors();
        for ($i = 0; $i < 3; $i++) {
            $this->order(1)->assertSessionHasNoErrors(); // kuota dipesan selagi Tim Mesir belanja
        }
        $this->assertSame(3, DB::table('baggage_loads')->where('reserved', true)->count());

        $counter = new class extends CostCalculator
        {
            public array $schedules = [];

            public function recomputeSchedule(int $scheduleId): void
            {
                $this->schedules[] = $scheduleId;
                parent::recomputeSchedule($scheduleId);
            }
        };
        $this->app->instance(CostCalculator::class, $counter);

        // Satu belanja melengkapi ketiganya: kuota yang dipesan langsung jadi "dalam perjalanan".
        $this->actingAs($this->mesir)->post('/purchases', ['product_id' => $this->p->id, 'maktabah_id' => $this->toko->id, 'qty' => 3, 'price_egp' => 8500, 'rate' => 3000000, 'purchased_at' => now()->toDateString()])->assertSessionHasNoErrors();

        $this->assertSame(3, Order::where('status', OrderStatus::DalamBagasi->value)->count());
        // Satu kali saat mengaktifkan + satu kali saat mengisi jadwal; sebelumnya satu kali per pesanan.
        $this->assertLessThanOrEqual(2, count($counter->schedules));
    }
}
