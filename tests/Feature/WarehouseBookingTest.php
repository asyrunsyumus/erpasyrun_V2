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

    private ?string $knownAwb = null;

    /** @param list<array<string, mixed>> $awbSeq isi data untuk setiap pemanggilan endpoint AWB berurutan (yang terakhir diulang) */
    private function fakeApi(int $cash = 150000, array $awbSeq = [['awb_number' => 'AWB-777']]): void
    {
        $awb = Http::sequence();
        foreach ($awbSeq as $d) {
            $awb->push(['status' => 'success', 'data' => $d]);
        }
        $awb->whenEmpty(Http::response(['status' => 'success', 'data' => end($awbSeq)]));
        $rate = fn (string $code, int $price, string $name) => ['rate_code' => $code, 'signed_key' => "sk-{$code}", 'price' => $price, 'insurance_price' => 0, 'cashback' => 0, 'surcharge' => 0, 'min_duration' => 2, 'max_duration' => 3, 'is_flat_rate' => false, 'logistic_name' => $name, 'logistic_code' => strtolower($name)];
        Http::fake([
            self::HOST.'/auth/v1/token' => Http::response(['status' => 'success', 'data' => ['token' => 'tok-1', 'expires' => 86400]]),
            self::HOST.'/shipment/v2/rates' => Http::response(['status' => 'success', 'data' => ['regular' => [$rate('JNE_REG', 30000, 'JNE'), $rate('SICEPAT_REG', 18000, 'SiCepat')]]]),
            self::HOST.'/shipment/v2/orders' => Http::response(['actual_price' => 18000, 'client_order_no' => 'x']),
            self::HOST.'/shipment/v1/orders/*/generate' => Http::response(['status' => 'success', 'data' => null]),
            self::HOST.'/shipment/v1/orders/*/awb' => $awb,
            // Resi yang dikenal Everpro; bila $knownAwb diisi, nomor lain dijawab 404 (resi asal-asalan).
            self::HOST.'/shipment/v1/orders/*/label' => fn (Request $r) => $this->knownAwb !== null && ! str_contains($r->url(), '/'.$this->knownAwb.'/') && ! str_contains($r->url(), '/AWB-777/')
                ? Http::response(['status' => 'error', 'errors' => [['code' => 'not_found', 'message' => 'data not found']]], 404)
                : Http::response(['status' => 'success', 'data' => ['url_label_pdf' => 'https://files.everpro.example/label.pdf']]),
            'files.everpro.example/label.pdf' => Http::response("%PDF-1.4\n%fake\n", 200, ['Content-Type' => 'application/pdf']),
            self::HOST.'/balance/v1/detail' => Http::response(['status' => 'success', 'data' => ['cash' => $cash]]),
            // Rincian order & pelacakan tidak dipakai di sini: jangan sampai keluar ke jaringan sungguhan.
            self::HOST.'/shipment/v1/orders/*' => Http::response(['status' => 'error', 'message' => 'not found'], 404),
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
    }

    public function test_package_name_is_book_and_quantity_only_and_note_is_fixed()
    {
        $this->fakeApi();
        $o = $this->readyOrder();
        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/book", ['mode' => 'drop'])->assertSessionHasNoErrors();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/shipment/v2/orders')
            && $r['package_desc'] === 'Arbain (2 pcs)'
            && ! str_contains($r['package_desc'], $o->number) && ! str_contains(strtolower($r['package_desc']), 'pesanan')
            && $r['shipping_note'] === 'Mohon Tidak Dibanting');
    }

    public function test_package_name_falls_back_to_buku_when_too_long()
    {
        $this->fakeApi();
        $o = $this->readyOrder();
        $o->items->first()->product->update(['title_latin' => str_repeat('Kitab Panjang Sekali ', 8)]);
        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/book", ['mode' => 'drop'])->assertSessionHasNoErrors();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/shipment/v2/orders') && $r['package_desc'] === 'Buku');
    }

    public function test_resi_is_fetched_after_manual_payment_even_with_another_field_name()
    {
        // Saat booking order di Everpro belum dibayar → resi belum ada; setelah dibayar manual, AWB muncul dengan nama field lain.
        $this->fakeApi(150000, [[], ['airwaybill' => 'AWB-555']]);
        $o = $this->readyOrder();
        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/book", ['mode' => 'drop'])->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'web Everpro'));
        $this->assertNull(Shipment::first()->waybill_id);

        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/shipping/refresh")->assertSessionHasNoErrors();
        $this->assertSame('AWB-555', Shipment::first()->waybill_id);
        $this->assertTrue(DB::table('shipping_labels')->where('order_id', $o->id)->exists());
    }

    public function test_unpaid_everpro_order_explains_what_to_do_and_waybill_can_be_pasted()
    {
        $this->fakeApi(150000, [[]]);
        $o = $this->readyOrder();
        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/book", ['mode' => 'drop'])->assertSessionHasNoErrors();

        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/shipping/refresh")
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'dibayar di web Everpro'));

        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/shipping/waybill", ['waybill' => 'x'])->assertSessionHasErrors('waybill');
        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/shipping/waybill", ['waybill' => '201919735813'])->assertSessionHasNoErrors();
        $this->assertSame('201919735813', Shipment::first()->waybill_id);
        $this->assertTrue(DB::table('shipping_labels')->where('order_id', $o->id)->exists());
    }

    public function test_warehouse_has_a_separate_category_for_cancelled_orders_and_labels()
    {
        $this->fakeApi();
        $o = $this->readyOrder();
        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/book", ['mode' => 'drop'])->assertSessionHasNoErrors();

        // Everpro dibatalkan lewat dashboard-nya; di ERP resi yang sudah dibatalkan ditandai CANCELED.
        DB::table('shipments')->where('order_id', $o->id)->update(['status' => 'CANCELED', 'updated_at' => now()]);
        $this->actingAs($this->gudang)->get('/warehouse')->assertInertia(fn ($p) => $p->has('cancelled.labels', 1)->where('cancelled.labels.0.number', $o->number)->where('cancelled.labels.0.rebook', true)->has('cancelled.orders', 0));

        $svc = app(\App\Services\CancellationService::class);
        $svc->request($o->fresh(), 'pembeli batal', $this->admin);
        $this->actingAs($this->gudang)->get('/warehouse')->assertInertia(fn ($p) => $p->has('cancelled.orders', 1)->where('cancelled.orders.0.final', false)->where('cancelled.orders.0.reason', 'pembeli batal'));
        $svc->approve((int) DB::table('cancellations')->value('id'), 0, null, null, $this->owner);
        $this->actingAs($this->gudang)->get('/warehouse')->assertInertia(fn ($p) => $p->where('cancelled.orders.0.final', true));
    }

    public function test_refreshing_or_pasting_a_waybill_without_active_shipment_explains_instead_of_404()
    {
        $this->fakeApi();
        $o = $this->readyOrder();

        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/shipping/refresh")->assertSessionHasErrors('shipping');
        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/shipping/waybill", ['waybill' => '201919735813'])->assertSessionHasErrors('waybill');
        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping/cancel", ['reason' => 'tes'])->assertSessionHasErrors('shipping');
    }

    public function test_made_up_waybill_is_rejected_and_a_wrong_one_can_be_replaced()
    {
        Storage::fake('local');
        $this->knownAwb = '201919735813';
        $this->fakeApi(150000, [[]]);
        $o = $this->readyOrder();
        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/book", ['mode' => 'drop'])->assertSessionHasNoErrors();

        // Nomor asal-asalan tidak dikenali Everpro → ditolak, tidak tersimpan.
        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/shipping/waybill", ['waybill' => '625453782'])->assertSessionHasErrors('waybill');
        $this->assertNull(Shipment::first()->waybill_id);

        // Nomor benar tersimpan; lalu dikoreksi ke nomor lain, resi PDF lama diganti.
        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/shipping/waybill", ['waybill' => '201919735813'])->assertSessionHasNoErrors();
        $this->assertSame('resi-201919735813.pdf', DB::table('shipping_labels')->where('order_id', $o->id)->value('original_name'));
        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/shipping/waybill", ['waybill' => 'AWB-777'])->assertSessionHasNoErrors();
        $this->assertSame('AWB-777', Shipment::first()->waybill_id);
        $this->assertSame(1, DB::table('shipping_labels')->where('order_id', $o->id)->count());
        $this->assertSame('resi-AWB-777.pdf', DB::table('shipping_labels')->where('order_id', $o->id)->value('original_name'));
    }

    public function test_everpro_cannot_be_cancelled_from_erp_but_can_be_marked_cancelled_after_doing_it_on_their_web()
    {
        Storage::fake('local');
        $this->fakeApi();
        $o = $this->readyOrder();
        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/book", ['mode' => 'drop'])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get("/orders/{$o->id}")->assertInertia(fn ($p) => $p->where('shipment.can_cancel', false)->where('shipment.can_mark_cancelled', true));
        // Tidak ada panggilan pembatalan ke API Everpro (selalu error 500 di sana).
        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping/cancel", ['reason' => 'tes'])->assertSessionHasErrors('shipping');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/cancel'));

        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping/cancelled", ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping/cancelled", ['reason' => 'pembeli batal'])->assertSessionHasNoErrors();
        $this->assertSame('CANCELED', Shipment::first()->status);
        $this->assertSame(0, DB::table('shipping_labels')->where('order_id', $o->id)->count(), 'resi lama yang sudah tidak berlaku dibuang');
        $this->assertDatabaseHas('audit_logs', ['action' => 'shipping.cancel_external']);
        $this->actingAs($this->gudang)->get('/warehouse')->assertInertia(fn ($p) => $p->where('cancelled.labels.0.rebook', true));
    }

    public function test_cancelled_order_with_live_everpro_booking_is_flagged_until_cancelled_on_everpro()
    {
        Storage::fake('local');
        $this->fakeApi();
        $o = $this->readyOrder();
        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/book", ['mode' => 'drop'])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->post("/orders/{$o->id}/cancel", ['reason' => 'pembeli batal'])->assertSessionHasNoErrors();
        $cid = DB::table('cancellations')->value('id');
        $this->actingAs($this->owner)->post("/cancellations/{$cid}/approve", ['refund_amount' => 0])->assertSessionHas('success', fn ($m) => str_contains($m, 'PENTING'));

        // Peringatan tidak hilang bersama notifikasi: tampil di order, tab Gudang, dan tugas dasbor.
        $this->actingAs($this->admin)->get("/orders/{$o->id}")->assertInertia(fn ($p) => $p->where('shipment.cancel_pending', true));
        $this->actingAs($this->gudang)->get('/warehouse')->assertInertia(fn ($p) => $p->has('cancelled.pending', 1)->where('cancelled.pending.0.number', $o->number));
        $this->actingAs($this->owner)->get('/dashboard')->assertInertia(fn ($p) => $p->where('tasks', fn ($t) => collect($t)->contains(fn ($x) => str_contains($x['title'], 'dibatalkan di web Everpro') && $x['count'] === 1)));

        // Setelah dicatat batal, peringatan hilang dan resi lama dibuang.
        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping/cancelled", ['reason' => 'sudah di web'])->assertSessionHasNoErrors();
        $this->actingAs($this->gudang)->get('/warehouse')->assertInertia(fn ($p) => $p->has('cancelled.pending', 0));
        $this->assertSame(0, DB::table('shipping_labels')->where('order_id', $o->id)->count());
    }

    public function test_waybill_arrives_automatically_after_payment_and_is_queued_for_sending_to_the_customer()
    {
        Storage::fake('local');
        $this->fakeApi(150000, [[], ['awb_number' => 'AWB-555']]);
        $o = $this->readyOrder();
        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/book", ['mode' => 'drop'])->assertSessionHasNoErrors();
        $this->assertNull(Shipment::first()->waybill_id);
        $this->actingAs($this->admin)->get('/labels')->assertInertia(fn ($p) => $p->where('waiting', 1));

        // Halaman yang terbuka memanggil cek otomatis; setelah dibayar di Everpro resi masuk sendiri.
        $this->actingAs($this->gudang)->postJson('/labels/sync')->assertOk()->assertJsonPath('got', 1)->assertJsonPath('waiting', 0);
        $this->assertSame('AWB-555', Shipment::first()->waybill_id);
        $this->assertTrue(DB::table('shipping_labels')->where('order_id', $o->id)->exists());
        $this->actingAs($this->gudang)->postJson('/labels/sync')->assertOk()->assertJsonPath('got', 0);

        // Antrean "belum dikirim ke customer": hanya Owner/Admin, lengkap dengan nomor WhatsApp.
        $this->actingAs($this->admin)->get('/labels?scope=kirim')->assertInertia(fn ($p) => $p->where('scope', 'kirim')->has('labels', 1)->where('labels.0.waybill_id', 'AWB-555')->where('labels.0.sent', null)->where('labels.0.phone', fn ($v) => ! empty($v)));
        $this->actingAs($this->gudang)->get('/labels?scope=kirim')->assertInertia(fn ($p) => $p->where('scope', 'siap')->where('labels.0.phone', null));
        $this->actingAs($this->owner)->get('/dashboard')->assertInertia(fn ($p) => $p->where('tasks', fn ($t) => collect($t)->contains(fn ($x) => $x['title'] === 'Resi siap dikirim ke customer' && $x['count'] === 1)));

        $this->actingAs($this->gudang)->post('/labels/sent', ['order_ids' => [$o->id]])->assertForbidden();
        $this->actingAs($this->admin)->post('/labels/sent', ['order_ids' => [$o->id]])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->get('/labels?scope=kirim')->assertInertia(fn ($p) => $p->has('labels', 0));
    }

    public function test_label_downloaded_marker_is_shown_and_reset_for_a_new_label()
    {
        Storage::fake('local');
        $this->fakeApi();
        $o = $this->readyOrder();
        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/book", ['mode' => 'drop'])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get('/labels')->assertInertia(fn ($p) => $p->where('labels.0.downloaded', null));
        $this->actingAs($this->admin)->post('/labels/downloaded', ['order_ids' => [$o->id]])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->get('/labels')->assertInertia(fn ($p) => $p->where('labels.0.downloaded', fn ($v) => is_string($v) && $v !== ''));
        $this->actingAs($this->gudang)->get('/warehouse')->assertInertia(fn ($p) => $p->where('groups.0.orders.0.label_downloaded', fn ($v) => is_string($v) && $v !== ''));
        $this->actingAs($this->admin)->get("/orders/{$o->id}")->assertInertia(fn ($p) => $p->where('order.label.downloaded', fn ($v) => is_string($v) && $v !== ''));

        // Resi dengan nomor baru = berkas baru, belum pernah diunduh.
        $this->actingAs($this->gudang)->post("/warehouse/orders/{$o->id}/shipping/waybill", ['waybill' => 'AWB-888'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->get('/labels')->assertInertia(fn ($p) => $p->where('labels.0.downloaded', null));
    }

    public function test_egypt_inbound_list_is_sequential_without_buyer_or_maktabah_names()
    {
        $this->actingAs($this->gudang)->get('/warehouse/inbound/print')->assertOk()->assertInertia(fn ($p) => $p->component('warehouse/inbound-print')->has('groups', 0));

        $sid = DB::table('baggage_schedules')->insertGetId(['depart_date' => now()->addDays(3)->toDateString(), 'carrier_contact' => 'Pak Ali', 'created_by' => $this->admin->id, 'created_at' => now(), 'updated_at' => now()]);
        $toko = Maktabah::create(['name' => 'Dar al-Salam']);
        $b = Product::create(['title_latin' => 'Bidayah', 'weight_grams' => 300, 'primary_maktabah_id' => $toko->id, 'price_egp' => 100, 'price_regular' => 50000, 'price_reseller' => 40000]);
        $a = Product::create(['title_latin' => 'Arbain', 'weight_grams' => 300, 'primary_maktabah_id' => $toko->id, 'price_egp' => 100, 'price_regular' => 50000, 'price_reseller' => 40000]);
        foreach ([[$b, 2], [$a, 3]] as [$p, $q]) {
            DB::table('inbound_lines')->insert(['baggage_schedule_id' => $sid, 'product_id' => $p->id, 'qty' => $q, 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->actingAs($this->gudang)->get('/warehouse/inbound/print')->assertOk()->assertInertia(fn ($p) => $p
            ->has('groups', 1)->where('groups.0.total_qty', 5)
            ->where('groups.0.items.0.title_latin', 'Arbain')->where('groups.0.items.0.qty', 3)
            ->where('groups.0.items.1.title_latin', 'Bidayah')
            ->missing('groups.0.items.0.maktabah')->missing('groups.0.items.0.customer'));
    }
}