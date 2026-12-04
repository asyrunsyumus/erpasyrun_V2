<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\Role;
use App\Models\Customer;
use App\Models\Maktabah;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\User;
use App\Notifications\OrderReadyToShip;
use App\Services\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Revisi: booking kurir oleh Tim Gudang memakai ekspedisi dari order (Drop/Pickup), resi otomatis masuk order. */
class WarehouseBookingTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'client-api-sandbox.everpro.id';

    private User $owner;

    private User $admin;

    private User $gudang;

    private Product $product;

    private Customer $cust;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->role(Role::Owner)->create();
        $this->admin = User::factory()->role(Role::Admin)->create();
        $this->gudang = User::factory()->role(Role::Gudang)->create();
        $toko = Maktabah::create(['name' => 'Dar al-Salam']);
        $this->product = Product::create(['title_latin' => 'Arbain', 'weight_grams' => 420, 'primary_maktabah_id' => $toko->id, 'price_egp' => 2000, 'price_regular' => 70000, 'price_reseller' => 60000]);
        $this->cust = Customer::create(['name' => 'Ahmad', 'type' => 'reguler', 'phone' => '081234567890', 'address' => 'Jl. Mawar 3', 'city' => 'Surabaya', 'kelurahan' => 'Gubeng', 'kecamatan' => 'Gubeng', 'kode_pos' => '60281']);
        Storage::fake('local');
        $this->actingAs($this->owner)->put('/shop-settings/shipping/everpro', [
            'client_key' => 'ck-rahasia-123', 'client_secret' => 'cs-rahasia-456', 'callback_key' => 'cb-rahasia-789', 'env' => 'sandbox',
            'origin_name' => 'Maktabah Asyrun Syumus', 'origin_phone' => '081200000000', 'origin_address' => 'Jl. Gudang 1, Jombang',
            'origin_postal_code' => '61419', 'origin_sub_district' => 'Denanyar',
            'pkg_length' => 25, 'pkg_width' => 18, 'pkg_height' => 5, 'package_type_id' => 1, 'couriers' => '',
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->put('/shop-settings/shipping/provider', ['provider' => 'everpro'])->assertSessionHasNoErrors();
    }

    private function fakeApi(int $cash = 150000): void
    {
        $rate = fn (string $code, int $price, string $name) => ['rate_code' => $code, 'signed_key' => "sk-{$code}", 'price' => $price, 'insurance_price' => 0, 'cashback' => 0, 'surcharge' => 0, 'min_duration' => 2, 'max_duration' => 3, 'is_flat_rate' => false, 'logistic_name' => $name, 'logistic_code' => strtolower($name)];
        Http::fake([
            self::HOST.'/auth/v1/token' => Http::response(['status' => 'success', 'data' => ['token' => 'tok-1', 'expires' => 86400]]),
            self::HOST.'/shipment/v2/rates' => Http::response(['status' => 'success', 'data' => ['regular' => [$rate('JNE_REG', 30000, 'JNE'), $rate('SICEPAT_REG', 18000, 'SiCepat')]]]),
            self::HOST.'/shipment/v2/orders' => Http::response(['actual_price' => 18000, 'client_order_no' => 'x']),
            self::HOST.'/shipment/v1/orders/*/generate' => Http::response(['status' => 'success', 'data' => null]),
            self::HOST.'/shipment/v1/orders/*/awb' => Http::response(['status' => 'success', 'data' => ['awb_number' => 'AWB-777']]),
            self::HOST.'/shipment/v1/orders/*/label' => Http::response(['status' => 'success', 'data' => ['url_label_pdf' => 'https://files.everpro.example/label.pdf']]),
            'files.everpro.example/label.pdf' => Http::response("%PDF-1.4\n%fake\n", 200, ['Content-Type' => 'application/pdf']),
            self::HOST.'/balance/v1/detail' => Http::response(['status' => 'success', 'data' => ['cash' => $cash]]),
        ]);
    }

    /** Order lunas yang sudah siap packing, dengan atau tanpa ekspedisi pilihan. */
    private function readyOrder(bool $withCourier = true): Order
    {
        $this->actingAs($this->admin)->post('/orders', [
            'customer_id' => $this->cust->id, 'channel' => 'whatsapp', 'payment_status' => 'paid', 'shipping_fee' => 18000,
            'items' => [['product_id' => $this->product->id, 'qty' => 2]],
        ] + ($withCourier ? ['courier_company' => 'sicepat', 'courier_type' => 'SICEPAT_REG', 'courier_label' => 'SiCepat Reguler'] : []))->assertSessionHasNoErrors();
        $o = Order::latest('id')->first();
        $o->update(['status' => OrderStatus::SiapPacking]);

        return $o;
    }

    public function test_order_form_saves_the_chosen_courier()
    {
        $o = $this->readyOrder();
        $this->assertSame('sicepat', $o->courier_company);
        $this->assertSame('SICEPAT_REG', $o->courier_type);
        $this->assertSame('SiCepat Reguler', $o->courier_label);
        $this->assertSame(18000, (int) $o->shipping_fee);

        // Setengah terisi ditolak.
        $this->actingAs($this->admin)->post('/orders', ['customer_id' => $this->cust->id, 'channel' => 'whatsapp', 'courier_company' => 'jne', 'items' => [['product_id' => $this->product->id, 'qty' => 1]]])->assertSessionHasErrors('courier_type');
    }

    public function test_warehouse_books_with_the_order_courier_by_drop_and_the_label_lands_on_the_order()
    {
        $this->fakeApi();
        $o = $this->readyOrder();

        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/book", ['mode' => 'drop'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, 'AWB-777'));

        $s = Shipment::first();
        $this->assertSame('drop', $s->shipment_type);
        $this->assertNull($s->pickup_at);
        $this->assertSame('AWB-777', $s->waybill_id);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/shipment/v2/orders') && $r['rate_code'] === 'SICEPAT_REG' && $r['shipment_type'] === 'DROP');
        $this->assertTrue(DB::table('shipping_labels')->where('order_id', $o->id)->exists());

        // Halaman order menampilkan resi dan kurirnya; halaman gudang menampilkan booking.
        $this->actingAs($this->admin)->get("/orders/{$o->id}")->assertInertia(fn ($p) => $p->where('order.label.is_pdf', true)->where('order.courier', 'SiCepat Reguler')->where('shipment.type', 'drop'));
        $this->actingAs($this->gudang)->get('/warehouse')->assertInertia(fn ($p) => $p->where('groups.0.orders.0.shipment.waybill_id', 'AWB-777')->where('groups.0.orders.0.has_label', true));

        // Sudah dibooking: booking kedua ditolak.
        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/book", ['mode' => 'drop'])->assertSessionHasErrors('shipping');
        $this->assertSame(1, Shipment::count());
    }

    public function test_pickup_needs_a_future_schedule_and_sends_it_to_the_courier()
    {
        $this->fakeApi();
        $o = $this->readyOrder();

        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/book", ['mode' => 'pickup'])->assertSessionHasErrors(['pickup_date', 'pickup_time']);
        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/book", ['mode' => 'pickup', 'pickup_date' => now()->subDay()->toDateString(), 'pickup_time' => '10:00'])->assertSessionHasErrors('pickup_date');
        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/book", ['mode' => 'pickup', 'pickup_date' => now()->addDays(10)->toDateString(), 'pickup_time' => '10:00'])->assertSessionHasErrors('pickup_date');
        $this->assertSame(0, Shipment::count());

        $day = now('Asia/Jakarta')->addDay()->toDateString();
        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/book", ['mode' => 'pickup', 'pickup_date' => $day, 'pickup_time' => '14:30'])->assertSessionHasNoErrors();

        $s = Shipment::first();
        $this->assertSame('pickup', $s->shipment_type);
        $this->assertSame("{$day} 14:30", $s->pickup_at->setTimezone('Asia/Jakarta')->format('Y-m-d H:i'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/shipment/v2/orders') && $r['shipment_type'] === 'PICKUP' && $r['pickup_time'] === "{$day}T14:30:00+07:00");
    }

    public function test_order_without_courier_needs_gudang_to_pick_one_and_it_is_remembered()
    {
        $this->fakeApi();
        $o = $this->readyOrder(false);

        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/book", ['mode' => 'drop'])->assertSessionHasErrors('shipping');
        $this->actingAs($this->gudang)->postJson("/warehouse/orders/{$o->id}/rates")->assertOk()->assertJsonPath('rates.0.type', 'SICEPAT_REG');

        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/book", ['mode' => 'drop', 'courier_company' => 'sicepat', 'courier_type' => 'SICEPAT_REG'])->assertSessionHasNoErrors();
        $this->assertSame('SICEPAT_REG', $o->fresh()->courier_type);
    }

    public function test_not_enough_everpro_balance_is_explained_and_nothing_is_ordered()
    {
        $this->fakeApi(cash: 5000);
        $o = $this->readyOrder();

        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/book", ['mode' => 'drop'])
            ->assertSessionHasErrors('shipping');
        $this->assertStringContainsString('Saldo Everpro kurang', session('errors')->first('shipping'));
        $this->assertSame(0, Shipment::count());
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/shipment/v2/orders'));
    }

    public function test_unpaid_or_not_ready_orders_cannot_be_booked_and_only_gudang_books()
    {
        $this->fakeApi();
        $o = $this->readyOrder();

        $this->actingAs($this->admin)->post("/warehouse/orders/{$o->id}/book", ['mode' => 'drop'])->assertForbidden();
        $this->actingAs($this->owner)->post("/warehouse/orders/{$o->id}/book", ['mode' => 'drop'])->assertForbidden();

        $o->update(['status' => OrderStatus::BelanjaMesir]);
        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/book", ['mode' => 'drop'])->assertSessionHasErrors('shipping');
        $this->assertSame(0, Shipment::count());
    }

    public function test_gudang_is_notified_when_a_paid_order_comes_entirely_from_stock()
    {
        app(StockLedger::class)->move($this->product->id, 10, 'tambah_stok', $this->admin->id, 1000, null, null, 'uji');

        $this->actingAs($this->admin)->post('/orders', ['customer_id' => $this->cust->id, 'channel' => 'whatsapp', 'payment_status' => 'paid', 'items' => [['product_id' => $this->product->id, 'qty' => 2]]])->assertSessionHasNoErrors();
        $this->assertSame(OrderStatus::SiapPacking, Order::latest('id')->first()->status);
        $this->assertSame(1, $this->gudang->notifications()->where('type', OrderReadyToShip::class)->count());
        $this->assertSame(0, $this->admin->notifications()->count());

        // Dibayar belakangan: notifikasi muncul saat dilunasi.
        $this->actingAs($this->admin)->post('/orders', ['customer_id' => $this->cust->id, 'channel' => 'whatsapp', 'items' => [['product_id' => $this->product->id, 'qty' => 1]]])->assertSessionHasNoErrors();
        $late = Order::latest('id')->first();
        $this->assertSame(1, $this->gudang->notifications()->count());
        $this->actingAs($this->admin)->post("/orders/{$late->id}/paid", ['paid_at' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame(2, $this->gudang->notifications()->count());
    }

    public function test_label_batch_page_lists_labels_for_owner_admin_gudang_only()
    {
        $this->fakeApi();
        $o = $this->readyOrder();
        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/book", ['mode' => 'drop'])->assertSessionHasNoErrors();

        foreach ([$this->gudang, $this->admin, $this->owner] as $u) {
            $this->actingAs($u)->get('/labels')->assertOk()->assertInertia(fn ($p) => $p->where('scope', 'siap')->has('labels', 1)->where('labels.0.waybill_id', 'AWB-777')->where('labels.0.is_pdf', true));
        }
        $this->actingAs($this->gudang)->get('/labels?scope=hari')->assertInertia(fn ($p) => $p->has('labels', 1));
        $o->update(['status' => OrderStatus::Selesai]);
        $this->actingAs($this->gudang)->get('/labels?scope=siap')->assertInertia(fn ($p) => $p->has('labels', 0));
        $this->actingAs($this->gudang)->get('/labels?scope=minggu')->assertInertia(fn ($p) => $p->has('labels', 1));

        $mesir = User::factory()->role(Role::Mesir)->create();
        $this->actingAs($mesir)->get('/labels')->assertForbidden();
    }

    public function test_bulk_booking_books_every_ready_order_with_one_schedule_and_reports_each()
    {
        $this->fakeApi();
        $a = $this->readyOrder();
        $b = $this->readyOrder();
        $c = $this->readyOrder(false); // tanpa ekspedisi: tidak ikut booking massal

        $this->actingAs($this->gudang)->get('/warehouse')->assertInertia(fn ($p) => $p->has('bookable', 2)->has('bookSkipped', 1)->where('bookSkipped.0.number', $c->number));

        $day = now('Asia/Jakarta')->addDay()->toDateString();
        foreach ([$a, $b] as $o) {
            $this->actingAs($this->gudang)->postJson("/warehouse/orders/{$o->id}/book", ['mode' => 'pickup', 'pickup_date' => $day, 'pickup_time' => '09:00'])
                ->assertOk()->assertJsonPath('ok', true)->assertJsonPath('waybill_id', 'AWB-777');
        }
        $this->assertSame(2, Shipment::where('shipment_type', 'pickup')->count());
        $this->actingAs($this->gudang)->get('/warehouse')->assertInertia(fn ($p) => $p->has('bookable', 0));

        // Jam yang sudah lewat (WIB) ditolak dengan pesan jelas dalam JSON; yang sudah dibooking → 409.
        $this->actingAs($this->gudang)->postJson("/warehouse/orders/{$c->id}/book", ['mode' => 'pickup', 'pickup_date' => now('Asia/Jakarta')->toDateString(), 'pickup_time' => now('Asia/Jakarta')->subHour()->format('H:i'), 'courier_company' => 'sicepat', 'courier_type' => 'SICEPAT_REG'])
            ->assertStatus(422)->assertJsonPath('ok', false);
        $this->actingAs($this->gudang)->postJson("/warehouse/orders/{$a->id}/book", ['mode' => 'drop'])->assertStatus(409)->assertJsonPath('ok', false);
    }}
