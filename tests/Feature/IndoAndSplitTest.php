<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\Role;
use App\Models\Customer;
use App\Models\Maktabah;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\CancellationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Revisi: supplier Indonesia punya jalur sendiri, dan pesanan yang melebihi kuota bagasi dipecah ke jadwal berikutnya. */
class IndoAndSplitTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    private User $mesir;

    private User $gudang;

    private Product $egypt; // 1000 g, supplier Mesir

    private Product $indo; // 300 g, supplier "(Indo) ..."

    private Maktabah $toko;

    private Customer $cust;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('settings')->updateOrInsert(['key' => 'default_rate'], ['value' => '3000000']);
        $this->owner = User::factory()->role(Role::Owner)->create();
        $this->admin = User::factory()->role(Role::Admin)->create();
        $this->mesir = User::factory()->role(Role::Mesir)->create();
        $this->gudang = User::factory()->role(Role::Gudang)->create();
        $this->toko = Maktabah::create(['name' => 'Dar al-Salam']);
        $alWadi = Maktabah::create(['name' => '(Indo) Al Wadi']);
        $this->egypt = Product::create(['title_latin' => 'Tafsir', 'weight_grams' => 1000, 'primary_maktabah_id' => $this->toko->id, 'price_egp' => 10000, 'price_regular' => 300000, 'price_reseller' => 280000]);
        $this->indo = Product::create(['title_latin' => 'Matan Jazariyyah', 'weight_grams' => 300, 'primary_maktabah_id' => $alWadi->id, 'price_egp' => 0, 'price_regular' => 25000, 'price_reseller' => 20000]);
        $this->cust = Customer::create(['name' => 'Ahmad', 'type' => 'reguler']);
    }

    private function order(array $items, string $payment = 'paid'): Order
    {
        $this->actingAs($this->admin)->post('/orders', [
            'customer_id' => $this->cust->id, 'channel' => 'whatsapp', 'payment_status' => $payment,
            'items' => array_map(fn ($p) => ['product_id' => $p[0]->id, 'qty' => $p[1]], $items),
        ])->assertSessionHasNoErrors();

        return Order::latest('id')->first();
    }

    private function schedule(?float $kg, int $days = 7): int
    {
        $this->actingAs($this->owner)->post('/baggage', ['depart_date' => now()->addDays($days)->toDateString(), 'carrier_contact' => 'Ust. Hamid', 'quota_kg' => $kg, 'cost_idr' => 0])->assertSessionHasNoErrors();

        return (int) DB::table('baggage_schedules')->max('id');
    }

    private function buyEgypt(int $qty): void
    {
        $this->actingAs($this->mesir)->post('/purchases', ['product_id' => $this->egypt->id, 'maktabah_id' => $this->toko->id, 'qty' => $qty, 'price_egp' => 10000, 'purchased_at' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->travel(1)->minutes();
    }

    public function test_indo_supplier_books_skip_the_egypt_shopping_list_and_follow_their_own_flow()
    {
        $o = $this->order([[$this->indo, 2]]);

        $this->assertSame(OrderStatus::BelanjaIndo, $o->fresh()->status);
        $this->assertSame(0, DB::table('purchase_needs')->count());
        $this->assertSame(0, (int) DB::table('order_items')->value('qty_to_buy'));
        $this->assertSame(2, (int) DB::table('order_items')->value('qty_indo'));
        $this->assertSame('to_order', DB::table('indo_purchases')->where('order_id', $o->id)->value('status'));

        // Admin melihat daftarnya; Tim Mesir tidak boleh membukanya.
        $this->actingAs($this->mesir)->get('/indo')->assertForbidden();
        $this->actingAs($this->gudang)->get('/indo')->assertForbidden();
        $this->actingAs($this->admin)->get('/indo')->assertOk()->assertInertia(fn ($p) => $p->has('toOrder', 1)->where('toOrder.0.number', $o->number)->has('recap', 1)->has('ordered', 0));

        // Admin menandai sudah dipesan → dalam perjalanan; Gudang baru melihatnya sekarang.
        $this->actingAs($this->gudang)->get('/warehouse')->assertInertia(fn ($p) => $p->has('indo', 0));
        $this->actingAs($this->admin)->post('/indo/ordered', ['order_ids' => [$o->id]])->assertSessionHasNoErrors();
        $this->assertSame(OrderStatus::PerjalananIndo, $o->fresh()->status);
        $this->actingAs($this->gudang)->get('/warehouse')->assertInertia(fn ($p) => $p->has('indo', 1)->where('indo.0.number', $o->number)->where('indo.0.items.0.qty', 2));

        // Hanya Gudang yang boleh mengonfirmasi sampai.
        $this->actingAs($this->admin)->post("/warehouse/indo/{$o->id}/receive")->assertForbidden();
        $this->actingAs($this->gudang)->post("/warehouse/indo/{$o->id}/receive")->assertSessionHasNoErrors();
        $this->assertSame(OrderStatus::SiapPacking, $o->fresh()->status);
        $this->actingAs($this->gudang)->post("/warehouse/indo/{$o->id}/receive")->assertSessionHasErrors('indo');
    }

    public function test_unpaid_indo_order_only_enters_the_list_once_paid()
    {
        $o = $this->order([[$this->indo, 1]], 'unpaid');
        $this->assertSame(0, DB::table('indo_purchases')->count());

        $this->actingAs($this->admin)->post("/orders/{$o->id}/paid", ['paid_at' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame(OrderStatus::BelanjaIndo, $o->fresh()->status);
        $this->assertSame('to_order', DB::table('indo_purchases')->where('order_id', $o->id)->value('status'));
    }

    public function test_mixed_order_waits_for_both_the_egypt_and_the_indo_streams()
    {
        $this->schedule(null);
        $o = $this->order([[$this->egypt, 1], [$this->indo, 1]]);
        $this->assertSame(OrderStatus::BelanjaMesir, $o->fresh()->status);
        $this->assertSame(1, DB::table('purchase_needs')->count()); // hanya kitab Mesir

        $this->actingAs($this->admin)->post('/indo/ordered', ['order_ids' => [$o->id]])->assertSessionHasNoErrors();
        $this->assertSame(OrderStatus::BelanjaMesir, $o->fresh()->status); // jalur Mesir belum selesai

        $this->buyEgypt(1);
        $this->assertSame(OrderStatus::DalamBagasi, $o->fresh()->status);

        // Kitab Mesir diterima, tetapi kitab Indo belum sampai → menunggu supplier Indonesia.
        $line = (int) DB::table('inbound_lines')->value('id');
        $this->actingAs($this->gudang)->post("/warehouse/inbound/{$line}/receive")->assertSessionHasNoErrors();
        $this->assertSame(OrderStatus::PerjalananIndo, $o->fresh()->status);

        $this->actingAs($this->gudang)->post("/warehouse/indo/{$o->id}/receive")->assertSessionHasNoErrors();
        $this->assertSame(OrderStatus::SiapPacking, $o->fresh()->status);
    }

    public function test_cancelling_an_order_stops_its_indo_purchase()
    {
        $o = $this->order([[$this->indo, 1]]);
        $svc = app(CancellationService::class);
        $svc->request($o, 'batal', $this->admin);
        $svc->approve((int) DB::table('cancellations')->value('id'), 0, null, null, $this->owner);

        $this->assertSame('cancelled', DB::table('indo_purchases')->where('order_id', $o->id)->value('status'));
        $this->actingAs($this->admin)->get('/indo')->assertInertia(fn ($p) => $p->has('toOrder', 0));
    }

    public function test_order_beyond_the_nearest_quota_is_split_and_ready_only_when_every_part_is_received()
    {
        $a = $this->schedule(2, 7);
        $b = $this->schedule(null, 14);
        $o = $this->order([[$this->egypt, 3]]); // 3 kg: 2 kg muat di A, sisanya 1 kg ke B

        $loads = DB::table('baggage_loads')->where('order_id', $o->id)->pluck('weight_grams', 'baggage_schedule_id')->map(fn ($g) => (int) $g)->all();
        $this->assertSame([$a => 2000, $b => 1000], $loads);
        $this->assertSame(OrderStatus::BelanjaMesir, $o->fresh()->status);

        $this->buyEgypt(3);
        $this->assertSame(OrderStatus::DalamBagasi, $o->fresh()->status);
        $this->assertSame(2, (int) DB::table('inbound_lines')->where('baggage_schedule_id', $a)->sum('qty'));
        $this->assertSame(1, (int) DB::table('inbound_lines')->where('baggage_schedule_id', $b)->sum('qty'));

        // Bagian pertama diterima: pesanan belum siap, bagian kedua masih di jalan.
        $this->actingAs($this->gudang)->post('/warehouse/inbound/'.DB::table('inbound_lines')->where('baggage_schedule_id', $a)->value('id').'/receive')->assertSessionHasNoErrors();
        $this->assertSame(OrderStatus::DalamBagasi, $o->fresh()->status);

        $this->actingAs($this->gudang)->post('/warehouse/inbound/'.DB::table('inbound_lines')->where('baggage_schedule_id', $b)->value('id').'/receive')->assertSessionHasNoErrors();
        $this->assertSame(OrderStatus::SiapPacking, $o->fresh()->status);
    }

    public function test_the_latest_order_is_the_one_that_gets_split()
    {
        $a = $this->schedule(3, 7);
        $b = $this->schedule(null, 14);
        $first = $this->order([[$this->egypt, 2]]);
        $last = $this->order([[$this->egypt, 2]]); // sisa A hanya 1 kg → pesanan terakhir yang dipecah

        $this->assertSame(1, DB::table('baggage_loads')->where('order_id', $first->id)->count());
        $this->assertSame([$a => 1000, $b => 1000], DB::table('baggage_loads')->where('order_id', $last->id)->pluck('weight_grams', 'baggage_schedule_id')->map(fn ($g) => (int) $g)->all());

        // Halaman jadwal menandai pesanan yang dipecah.
        $this->actingAs($this->owner)->get('/baggage')->assertOk();
    }

    public function test_order_pickers_list_every_match_sorted_by_title_without_the_leading_code()
    {
        foreach (['(MDB ST) Matan Durrah', '(HC) at Tuhfatu', 'Zad al-Ma\'ad', 'Bulughul Maram'] as $t) {
            Product::create(['title_latin' => $t, 'weight_grams' => 100, 'primary_maktabah_id' => $this->toko->id, 'price_regular' => 10000]);
        }
        $titles = $this->actingAs($this->admin)->getJson('/orders/lookup/products?q=')->json();
        $latin = array_column($titles, 'title_latin');
        $this->assertSame(['(HC) at Tuhfatu', 'Bulughul Maram', '(MDB ST) Matan Durrah', 'Matan Jazariyyah', 'Tafsir', 'Zad al-Ma\'ad'], array_values(array_filter($latin, fn ($t) => $t !== null)));
    }
}
