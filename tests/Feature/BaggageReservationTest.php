<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\Role;
use App\Models\Customer;
use App\Models\Maktabah;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\BaggageService;
use App\Services\CancellationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Revisi: pesanan lunas & restok memesan kuota bagasi sesuai berat; penuh → jadwal berikutnya. */
class BaggageReservationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    private User $mesir;

    private Product $heavy; // 1000 g

    private Customer $cust;

    private Maktabah $toko;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('settings')->updateOrInsert(['key' => 'default_rate'], ['value' => '3000000']);
        $this->owner = User::factory()->role(Role::Owner)->create();
        $this->admin = User::factory()->role(Role::Admin)->create();
        $this->mesir = User::factory()->role(Role::Mesir)->create();
        $this->toko = Maktabah::create(['name' => 'Dar al-Salam']);
        $this->heavy = Product::create(['title_latin' => 'Tafsir', 'weight_grams' => 1000, 'primary_maktabah_id' => $this->toko->id, 'price_egp' => 10000, 'price_regular' => 300000, 'price_reseller' => 280000]);
        $this->cust = Customer::create(['name' => 'Ahmad', 'type' => 'reguler']);
    }

    private function schedule(?float $kg, int $days = 7): int
    {
        $this->actingAs($this->owner)->post('/baggage', [
            'depart_date' => now()->addDays($days)->toDateString(), 'carrier_contact' => 'Ust. Hamid', 'quota_kg' => $kg, 'cost_idr' => 0,
        ])->assertSessionHasNoErrors();

        return (int) DB::table('baggage_schedules')->max('id');
    }

    private function order(int $qty, string $payment = 'paid'): Order
    {
        $this->actingAs($this->admin)->post('/orders', [
            'customer_id' => $this->cust->id, 'channel' => 'whatsapp', 'payment_status' => $payment,
            'items' => [['product_id' => $this->heavy->id, 'qty' => $qty]],
        ])->assertSessionHasNoErrors();

        return Order::latest('id')->first();
    }

    private function buy(int $qty): void
    {
        $this->actingAs($this->mesir)->post('/purchases', [
            'product_id' => $this->heavy->id, 'maktabah_id' => $this->toko->id, 'qty' => $qty,
            'price_egp' => 10000, 'purchased_at' => now()->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->travel(1)->minutes();
    }

    private function load(Order $o): ?object
    {
        return DB::table('baggage_loads')->where('order_id', $o->id)->first();
    }

    public function test_paid_order_reserves_quota_by_weight_without_leaving_shopping()
    {
        $s = $this->schedule(5);
        $o = $this->order(2);

        $this->assertSame(OrderStatus::BelanjaMesir, $o->fresh()->status);
        $l = $this->load($o);
        $this->assertSame($s, (int) $l->baggage_schedule_id);
        $this->assertSame(2000, (int) $l->weight_grams);
        $this->assertTrue((bool) $l->reserved);
        $this->assertSame(2000, app(BaggageService::class)->usedGrams($s));
        // Belum ada barang yang "datang": tidak ada baris terima gudang.
        $this->assertSame(0, DB::table('inbound_lines')->count());
    }

    public function test_unpaid_order_does_not_reserve_until_paid()
    {
        $this->schedule(5);
        $o = $this->order(1, 'unpaid');
        $this->assertNull($this->load($o));

        $this->actingAs($this->admin)->post("/orders/{$o->id}/paid", ['paid_at' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->assertTrue((bool) $this->load($o)->reserved);
    }

    public function test_full_nearest_schedule_overflows_to_the_next_one()
    {
        $a = $this->schedule(3, 7);
        $b = $this->schedule(null, 14);

        $o1 = $this->order(2); // 2 kg → A
        $o2 = $this->order(2); // sisa A hanya 1 kg: 1 buah ke A, sisanya 1 buah ke B (pesanan dipecah)
        $o3 = $this->order(1); // A sudah penuh → B

        $this->assertSame($a, (int) $this->load($o1)->baggage_schedule_id);
        $this->assertSame([$a => 1000, $b => 1000], DB::table('baggage_loads')->where('order_id', $o2->id)->pluck('weight_grams', 'baggage_schedule_id')->map(fn ($g) => (int) $g)->all());
        $this->assertSame($b, (int) $this->load($o3)->baggage_schedule_id);
    }

    public function test_order_waits_for_a_schedule_and_is_reserved_when_one_is_created()
    {
        $o = $this->order(2);
        $this->assertNull($this->load($o));

        $s = $this->schedule(10);
        $this->assertSame($s, (int) $this->load($o)->baggage_schedule_id);
        $this->assertTrue((bool) $this->load($o)->reserved);
    }

    public function test_finishing_shopping_activates_the_reserved_load_in_the_same_schedule()
    {
        $s = $this->schedule(5);
        $o = $this->order(2);
        $this->buy(2);

        $o->refresh();
        $this->assertSame(OrderStatus::DalamBagasi, $o->status);
        $l = $this->load($o);
        $this->assertFalse((bool) $l->reserved);
        $this->assertSame($s, (int) $l->baggage_schedule_id);
        $this->assertSame(2, (int) DB::table('inbound_lines')->where('baggage_schedule_id', $s)->sum('qty'));
    }

    public function test_cancelling_an_order_releases_the_reservation_for_the_next_waiting_order()
    {
        $this->schedule(2);
        $o1 = $this->order(2); // memenuhi seluruh kuota
        $o2 = $this->order(2); // menunggu
        $this->assertNull($this->load($o2));

        $svc = app(CancellationService::class);
        $svc->request($o1, 'batal', $this->admin);
        $svc->approve((int) DB::table('cancellations')->value('id'), 0, null, null, $this->owner);

        $this->assertNull($this->load($o1));
        $this->assertTrue((bool) $this->load($o2)->reserved);
    }

    public function test_restock_reserves_quota_and_cancel_releases_it()
    {
        $s = $this->schedule(3);

        $this->actingAs($this->owner)->post('/purchases/restock', ['product_id' => $this->heavy->id, 'qty' => 2])->assertSessionHasNoErrors();
        $this->assertSame(2000, (int) DB::table('baggage_restocks')->where('baggage_schedule_id', $s)->value('weight_grams'));
        $this->assertSame(2000, app(BaggageService::class)->usedGrams($s));

        // Pesanan 2 kg hanya muat 1 buah (sisa 1 kg); sisanya menunggu.
        $o = $this->order(2);
        $this->assertSame(1000, (int) $this->load($o)->weight_grams);

        $need = (int) DB::table('restock_needs')->value('id');
        $this->actingAs($this->owner)->post("/purchases/restock/{$need}/cancel")->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('baggage_restocks')->count());
        $this->assertSame(2000, (int) $this->load($o)->weight_grams);
        $this->assertTrue((bool) $this->load($o)->reserved);
    }

    public function test_quota_cannot_drop_below_reserved_and_schedule_with_reservations_cannot_be_deleted()
    {
        $s = $this->schedule(5);
        $this->order(2);

        $this->actingAs($this->owner)->put("/baggage/{$s}", ['depart_date' => now()->addDays(7)->toDateString(), 'carrier_contact' => 'Ust. Hamid', 'quota_kg' => 1, 'cost_idr' => 0])->assertSessionHasErrors('quota_kg');
        $this->actingAs($this->owner)->delete("/baggage/{$s}")->assertSessionHasErrors('delete');
    }

    public function test_move_all_carries_reserved_orders_and_restocks()
    {
        $a = $this->schedule(5, 7);
        $b = $this->schedule(null, 14);
        $o = $this->order(2);
        $this->actingAs($this->owner)->post('/purchases/restock', ['product_id' => $this->heavy->id, 'qty' => 1])->assertSessionHasNoErrors();

        $this->actingAs($this->owner)->post("/baggage/{$a}/move", ['target_id' => $b])->assertSessionHasNoErrors();

        $this->assertSame($b, (int) $this->load($o)->baggage_schedule_id);
        $this->assertTrue((bool) $this->load($o)->reserved);
        $this->assertSame($b, (int) DB::table('baggage_restocks')->value('baggage_schedule_id'));
        $this->assertSame(0, DB::table('inbound_lines')->count());
    }

    public function test_baggage_page_exposes_reserved_orders_and_restocks()
    {
        $this->schedule(5);
        $this->order(2);
        $this->actingAs($this->owner)->post('/purchases/restock', ['product_id' => $this->heavy->id, 'qty' => 1])->assertSessionHasNoErrors();

        $this->actingAs($this->owner)->get('/baggage')->assertInertia(fn ($p) => $p
            ->where('schedules.0.orders.0.reserved', true)
            ->where('schedules.0.restocks.0.grams', 1000)
            ->where('schedules.0.used_grams', 3000));
    }
}
