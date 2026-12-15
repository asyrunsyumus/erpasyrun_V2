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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EverproTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'client-api-sandbox.everpro.id';

    private User $owner;

    private User $admin;

    private User $gudang;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->role(Role::Owner)->create();
        $this->admin = User::factory()->role(Role::Admin)->create();
        $this->gudang = User::factory()->role(Role::Gudang)->create();
    }

    private function configure(bool $activate = true): void
    {
        $this->actingAs($this->owner)->put('/shop-settings/shipping/everpro', [
            'client_key' => 'ck-rahasia-123', 'client_secret' => 'cs-rahasia-456', 'callback_key' => 'cb-rahasia-789',
            'env' => 'sandbox',
            'origin_name' => 'Maktabah Asyrun Syumus', 'origin_phone' => '081200000000', 'origin_address' => 'Jl. Gudang 1, Jombang',
            'origin_postal_code' => '61419', 'origin_sub_district' => 'Denanyar',
            'pkg_length' => 25, 'pkg_width' => 18, 'pkg_height' => 5, 'package_type_id' => 1, 'couriers' => '',
        ])->assertSessionHasNoErrors();
        if ($activate) {
            $this->actingAs($this->owner)->put('/shop-settings/shipping/provider', ['provider' => 'everpro'])->assertSessionHasNoErrors();
        }
    }

    private function order(array $customer = [], string $title = 'Arbain'): Order
    {
        $toko = Maktabah::create(['name' => 'Dar al-Salam']);
        $p = Product::create(['title_latin' => $title, 'weight_grams' => 420, 'primary_maktabah_id' => $toko->id, 'price_egp' => 2000, 'price_regular' => 70000, 'price_reseller' => 60000]);
        $c = Customer::create($customer + ['name' => 'Ahmad', 'type' => 'reguler', 'phone' => '081234567890', 'address' => 'Jl. Mawar 3', 'city' => 'Surabaya', 'kelurahan' => 'Gubeng', 'kecamatan' => 'Gubeng', 'kode_pos' => '60281']);
        $this->actingAs($this->admin)->post('/orders', [
            'customer_id' => $c->id, 'channel' => 'whatsapp', 'payment_status' => 'paid',
            'items' => [['product_id' => $p->id, 'qty' => 2]],
        ])->assertSessionHasNoErrors();

        return Order::latest('id')->first();
    }

    private function fakeApi(bool $awbReady = true, bool $generateFails = false, bool $createFails = false, bool $cancelFails = false, array $createBody = ['actual_price' => 18000, 'actual_insurance_price' => 0, 'client_order_no' => 'x', 'requested_price' => 18000]): void
    {
        $rate = fn (string $code, int $price, string $name) => ['rate_code' => $code, 'signed_key' => "sk-{$code}", 'price' => $price, 'insurance_price' => 0, 'cashback' => 0, 'surcharge' => 0, 'min_duration' => 2, 'max_duration' => 3, 'is_flat_rate' => false, 'logistic_name' => $name, 'logistic_code' => strtolower($name)];
        Http::fake([
            self::HOST.'/auth/v1/token' => Http::response(['status' => 'success', 'data' => ['token' => 'tok-1', 'token_type' => 'Bearer', 'expires' => 86400]]),
            self::HOST.'/shipment/v2/rates' => Http::response(['status' => 'success', 'data' => [
                'regular' => [$rate('JNE_REG', 30000, 'JNE'), $rate('SICEPAT_REG', 18000, 'SiCepat')],
                'express' => [$rate('JNE_YES', 45000, 'JNE')],
                'instant' => [$rate('GOJEK_INSTANT', 20000, 'Gojek')],
            ]]),
            // Dokumentasi Everpro PRABAYAR: POST /shipment/v2/orders; respons sukses berisi data null.
            self::HOST.'/shipment/v2/orders' => $createFails
                ? Http::response(['status' => 'error', 'errors' => [['code' => 'forbidden', 'message' => 'create order access is not enabled']]], 403)
                : Http::response($createBody),
            self::HOST.'/shipment/v1/orders/*/generate' => $generateFails
                ? Http::response(['status' => 'error', 'errors' => [['code' => 'x', 'message' => 'Akses generate AWB belum aktif']]], 400)
                : Http::response(['status' => 'success', 'data' => null]),
            // Bila AWB belum siap: panggilan pertama (saat booking) kosong, panggilan berikutnya sudah ada.
            self::HOST.'/shipment/v1/orders/*/awb' => $awbReady
                ? Http::response(['status' => 'success', 'data' => ['awb_number' => 'AWB-777', 'logistic_reference_number' => 'LRN-1']])
                : Http::sequence()->push(['status' => 'success', 'data' => ['awb_number' => null]])->whenEmpty(Http::response(['status' => 'success', 'data' => ['awb_number' => 'AWB-777', 'logistic_reference_number' => 'LRN-1']])),
            self::HOST.'/shipment/v1/orders/*/label' => Http::response(['status' => 'success', 'data' => ['url_label_pdf' => 'https://files.everpro.example/label.pdf']]),
            'files.everpro.example/label.pdf' => Http::response("%PDF-1.4\n%fake\n", 200, ['Content-Type' => 'application/pdf']),
            self::HOST.'/shipment/v1/orders/*/track' => Http::response(['status' => 'success', 'data' => ['tracking_code' => 'PICKEDUP']]),
            self::HOST.'/shipment/v1/orders/*/cancel' => $cancelFails ? Http::response(['status' => 'error', 'errors' => [['code' => 'x', 'message' => 'paket sudah dijemput']]], 400) : Http::response(['status' => 'success', 'data' => null]),
            // Dokumentasi Everpro: data = { logistics: [...] }
            self::HOST.'/shipment/v1/logistics' => Http::response(['status' => 'success', 'data' => ['logistics' => [['logistic_code' => 'jne', 'logistic_name' => 'JNE'], ['logistic_code' => 'sentral', 'logistic_name' => 'Sentral Cargo']]]]),
            self::HOST.'/balance/v1/detail' => Http::response(['status' => 'success', 'data' => ['cash' => 150000, 'name' => 'Asyrun']]),
        ]);
    }

    public function test_approving_order_cancellation_does_not_block_and_reminds_to_cancel_on_everpro_web()
    {
        Storage::fake('local');
        $this->fakeApi();
        $this->configure();
        $o = $this->order();
        $o->update(['status' => OrderStatus::SiapPacking]);
        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping", ['courier_company' => 'sicepat', 'courier_type' => 'SICEPAT_REG'])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->post("/orders/{$o->id}/cancel", ['reason' => 'Pembeli batal beli'])->assertSessionHasNoErrors();
        $cid = DB::table('cancellations')->value('id');
        // API pembatalan Everpro tidak dipakai (selalu error 500): pesanan tetap batal, pengguna diingatkan membatalkan di web Everpro.
        $this->actingAs($this->owner)->post("/cancellations/{$cid}/approve", ['refund_amount' => 0])->assertSessionHas('success', fn ($m) => str_contains($m, 'PENTING') && str_contains($m, 'web Everpro'));

        $this->assertSame(OrderStatus::Dibatalkan, $o->fresh()->status);
        $this->assertNotSame('CANCELED', Shipment::where('order_id', $o->id)->value('status'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/cancel'));
    }

    public function test_only_owner_manages_everpro_and_secrets_are_encrypted_and_never_returned()
    {
        $this->actingAs($this->admin)->put('/shop-settings/shipping/everpro', ['env' => 'sandbox', 'pkg_length' => 1, 'pkg_width' => 1, 'pkg_height' => 1, 'package_type_id' => 1])->assertForbidden();
        $this->configure(false);

        foreach (['everpro_client_key' => 'ck-rahasia-123', 'everpro_client_secret' => 'cs-rahasia-456', 'everpro_callback_key' => 'cb-rahasia-789'] as $k => $plain) {
            $raw = (string) DB::table('settings')->where('key', $k)->value('value');
            $this->assertNotSame('', $raw);
            $this->assertStringNotContainsString($plain, $raw);
        }
        $res = $this->actingAs($this->owner)->get('/shop-settings')->assertOk();
        foreach (['ck-rahasia-123', 'cs-rahasia-456', 'cb-rahasia-789'] as $secret) {
            $this->assertStringNotContainsString($secret, $res->getContent());
        }
        $res->assertInertia(fn ($p) => $p->where('shipping.everpro.configured', true)->where('shipping.everpro.has_callback_key', true)->where('shipping.everpro.origin_sub_district', 'Denanyar'));
    }

    public function test_production_requires_https_url_and_empty_secret_keeps_saved_one()
    {
        $this->configure(false);
        $base = ['env' => 'production', 'pkg_length' => 25, 'pkg_width' => 18, 'pkg_height' => 5, 'package_type_id' => 1];
        $this->actingAs($this->owner)->put('/shop-settings/shipping/everpro', $base)->assertSessionHasErrors('production_url');
        $this->actingAs($this->owner)->put('/shop-settings/shipping/everpro', $base + ['production_url' => 'http://tidak-aman.example'])->assertSessionHasErrors('production_url');
        $this->actingAs($this->owner)->put('/shop-settings/shipping/everpro', ['env' => 'sandbox', 'client_key' => ''] + $base)->assertSessionHasNoErrors();
        $this->assertSame('ck-rahasia-123', \App\Support\Settings::secret('everpro_client_key'));
    }

    public function test_provider_switch_requires_configured_provider_and_rolls_back_to_biteship()
    {
        // Everpro belum diisi → tidak bisa dijadikan aktif.
        $this->actingAs($this->owner)->put('/shop-settings/shipping/provider', ['provider' => 'everpro'])->assertSessionHasErrors('provider');
        $this->actingAs($this->admin)->put('/shop-settings/shipping/provider', ['provider' => 'everpro'])->assertForbidden();

        $this->configure();
        $this->assertSame('everpro', \App\Support\Settings::get('shipping_provider'));

        // Biteship juga terisi → bisa kembali kapan saja.
        $this->actingAs($this->owner)->put('/shop-settings/shipping', ['api_key' => 'biteship_test.abc'])->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->put('/shop-settings/shipping/provider', ['provider' => 'biteship'])->assertSessionHasNoErrors();
        $this->assertSame('biteship', \App\Support\Settings::get('shipping_provider'));
    }

    public function test_connection_test_requests_token_and_reads_balance()
    {
        $this->fakeApi();
        $this->configure();
        $this->actingAs($this->owner)->post('/shop-settings/shipping/everpro/test')->assertSessionHas('success', fn ($m) => str_contains($m, 'sandbox') && str_contains($m, '150.000')
            && str_contains($m, 'Kurir tersedia (2)') && str_contains($m, 'Sentral Cargo (sentral)'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/auth/v1/token') && $r['client_key'] === 'ck-rahasia-123' && $r['client_secret'] === 'cs-rahasia-456');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/balance/v1/detail') && $r->hasHeader('Authorization', 'Bearer tok-1'));
    }

    public function test_wrong_credentials_give_a_clear_message()
    {
        Http::fake([self::HOST.'/auth/v1/token' => Http::response(['status' => 'error', 'errors' => [['code' => 'x', 'message' => 'bad']]], 401)]);
        $this->configure();
        $this->actingAs($this->owner)->post('/shop-settings/shipping/everpro/test')->assertSessionHasErrors('everpro');
        $msg = session('errors')->first('everpro');
        $this->assertStringContainsString('Client Key atau Client Secret Everpro ditolak', $msg);
        $this->assertStringContainsString('Pesan Everpro: bad', $msg);
        $this->assertStringContainsString('HTTP 401', $msg);
    }

    public function test_forbidden_on_create_order_shows_everpros_own_message_and_endpoint()
    {
        Storage::fake('local');
        $this->fakeApi(createFails: true); // token dan cek ongkir lolos, endpoint buat order menolak akses
        $this->configure();
        $o = $this->order();
        $o->update(['status' => OrderStatus::SiapPacking]);

        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping", ['courier_company' => 'sicepat', 'courier_type' => 'SICEPAT_REG'])->assertSessionHasErrors('shipping');
        $msg = session('errors')->first('shipping');
        $this->assertStringContainsString('create order access is not enabled', $msg);
        $this->assertStringContainsString('HTTP 403', $msg);
        $this->assertStringContainsString('POST /shipment/v2/orders', $msg);
        $this->assertSame(0, Shipment::count());
    }

    public function test_rates_use_kg_postal_and_kelurahan_and_skip_instant()
    {
        $this->fakeApi();
        $this->configure();
        $o = $this->order();

        $res = $this->actingAs($this->admin)->postJson("/orders/{$o->id}/shipping/rates")->assertOk();
        $rates = $res->json('rates');
        $this->assertSame([18000, 30000, 45000], array_column($rates, 'price'));
        $this->assertSame('SICEPAT_REG', $rates[0]['type']);
        $this->assertSame('SiCepat', $rates[0]['courier_name']);
        $this->assertNotContains('GOJEK_INSTANT', array_column($rates, 'type'));

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/shipment/v2/rates')
            && $r['origin_postal_code'] === '61419' && $r['origin_sub_district_name'] === 'Denanyar'
            && $r['destination_postal_code'] === '60281' && $r['destination_sub_district_name'] === 'Gubeng'
            && (float) $r['weight'] === 0.84 && $r['length'] === 25 && $r['shipment_type'] === 'DROP' && $r['item_price'] === 140000);
    }

    public function test_quote_from_new_order_form_uses_active_provider()
    {
        $this->fakeApi();
        $this->configure();
        $toko = Maktabah::create(['name' => 'Dar al-Salam']);
        $p = Product::create(['title_latin' => 'Arbain', 'weight_grams' => 500, 'primary_maktabah_id' => $toko->id, 'price_egp' => 1, 'price_regular' => 70000, 'price_reseller' => 60000]);
        $c = Customer::create(['name' => 'Budi', 'type' => 'reguler', 'phone' => '0812', 'kelurahan' => 'Gubeng', 'kode_pos' => '60281']);

        $this->actingAs($this->admin)->postJson('/orders/shipping/quote', ['customer_id' => $c->id, 'items' => [['product_id' => $p->id, 'qty' => 1]]])->assertOk();
        $this->assertSame(0, Order::count());

        // Kelurahan wajib untuk Everpro.
        $c->update(['kelurahan' => null]);
        $this->actingAs($this->admin)->postJson('/orders/shipping/quote', ['customer_id' => $c->id, 'items' => [['product_id' => $p->id, 'qty' => 1]]])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Kelurahan'));
    }

    public function test_new_order_form_names_the_active_provider()
    {
        $this->fakeApi();
        $this->configure(); // Everpro aktif
        $this->actingAs($this->admin)->get('/orders/create')->assertInertia(fn ($p) => $p->where('shipping_enabled', true)->where('shipping_provider', 'Everpro'));

        $this->actingAs($this->owner)->put('/shop-settings/shipping', ['api_key' => 'biteship_test.abc'])->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->put('/shop-settings/shipping/provider', ['provider' => 'biteship'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->get('/orders/create')->assertInertia(fn ($p) => $p->where('shipping_provider', 'Biteship'));
    }

    public function test_booking_rechecks_rate_then_saves_waybill_and_attaches_label_for_warehouse()
    {
        Storage::fake('local');
        $this->fakeApi();
        $this->configure();
        $o = $this->order();
        $o->update(['status' => OrderStatus::SiapPacking]);

        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping", ['courier_company' => 'sicepat', 'courier_type' => 'SICEPAT_REG'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, 'AWB-777'));

        $s = Shipment::first();
        $this->assertSame('everpro', $s->provider);
        $this->assertSame('AWB-777', $s->waybill_id);
        $this->assertSame(18000, $s->price);
        $this->assertSame('WAITING', $s->status);
        $this->assertTrue($s->is_test);

        // Harga dicek ulang saat booking, dibatasi ke layanan yang dipilih (rate_codes).
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/shipment/v2/rates') && ($r['rate_codes'] ?? null) === ['SICEPAT_REG']);
        // Akun prabayar: order dibuat lewat /shipment/v2/orders dengan rate_code, signed_key, dan harga/durasi dari cek ongkir.
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/shipment/v2/orders')
            && $r['rate_code'] === 'SICEPAT_REG' && $r['shipment_price'] === 18000 && $r['signed_key'] === 'sk-SICEPAT_REG' && $r['min_duration'] === 2 && $r['max_duration'] === 3
            && $r['client_order_no'] === $o->number
            && $r['receiver_phone'] === '6281234567890' && $r['shipper_phone'] === '6281200000000'
            && $r['receiver_sub_district_name'] === 'Gubeng' && $r['shipper_sub_district_name'] === 'Denanyar' && $r['shipment_type'] === 'DROP');
        $this->assertSame($o->number, $s->tracking_id, 'referensi Everpro disimpan di tracking_id');

        // Resi PDF langsung tersimpan seperti unggahan manual, jadi Tim Gudang bisa mencetak dan menyelesaikan packing.
        $label = DB::table('shipping_labels')->where('order_id', $o->id)->first();
        $this->assertNotNull($label);
        $this->assertSame('resi-AWB-777.pdf', $label->original_name);
        Storage::disk('local')->assertExists($label->file_path);
        $this->actingAs($this->gudang)->get("/orders/{$o->id}/label")->assertOk();
    }

    public function test_everpro_own_order_number_is_captured_wherever_it_appears_in_the_response()
    {
        Storage::fake('local');
        $this->fakeApi(createBody: ['status' => 'success', 'data' => ['detail' => ['trx' => 'TRD2026120814129'], 'client_order_no' => 'x']]);
        $this->configure();
        $o = $this->order();
        $o->update(['status' => OrderStatus::SiapPacking]);

        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping", ['courier_company' => 'sicepat', 'courier_type' => 'SICEPAT_REG'])->assertSessionHasNoErrors();
        $this->assertSame('TRD2026120814129', Shipment::first()->biteship_order_id);
    }

    public function test_booking_unavailable_service_asks_to_recheck_and_saves_nothing()
    {
        $this->fakeApi();
        $this->configure();
        $o = $this->order();
        $o->update(['status' => OrderStatus::SiapPacking]);

        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping", ['courier_company' => 'x', 'courier_type' => 'TIDAK_ADA'])
            ->assertSessionHasErrors(['shipping' => 'Layanan yang dipilih sudah tidak tersedia untuk tujuan ini. Cek ongkir ulang lalu pilih lagi.']);
        $this->assertSame(0, Shipment::count());
    }

    public function test_booking_without_awb_yet_is_kept_and_refresh_fills_it_in()
    {
        Storage::fake('local');
        $this->fakeApi(awbReady: false);
        $this->configure();
        $o = $this->order();
        $o->update(['status' => OrderStatus::SiapPacking]);

        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping", ['courier_company' => 'sicepat', 'courier_type' => 'SICEPAT_REG'])->assertSessionHasNoErrors();
        $s = Shipment::first();
        $this->assertNull($s->waybill_id);
        $this->assertSame(0, DB::table('shipping_labels')->count());

        // AWB sudah terbit di sisi Everpro → "Ambil resi".
        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping/refresh")->assertSessionHasNoErrors();
        $s->refresh();
        $this->assertSame('AWB-777', $s->waybill_id);
        $this->assertSame('PICKEDUP', $s->status);
        $this->assertSame(1, DB::table('shipping_labels')->count());
    }

    public function test_package_description_only_contains_characters_everpro_accepts()
    {
        Storage::fake('local');
        $this->fakeApi();
        $this->configure();
        // Judul sungguhan sering memuat titik dua, tanda kutip melengkung, diakritik, dan huruf Arab.
        $o = $this->order([], "Fathul Qarib: Syarh “Taqrib” li-Ibn Qāsim (Ṭabʿah 2) فتح القريب & Co. #1");
        $o->update(['status' => OrderStatus::SiapPacking]);

        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping", ['courier_company' => 'sicepat', 'courier_type' => 'SICEPAT_REG'])->assertSessionHasNoErrors();
        Http::assertSent(function (Request $r) {
            if (! str_ends_with($r->url(), '/shipment/v2/orders')) {
                return false;
            }
            foreach (['package_desc', 'shipping_note'] as $f) {
                if (! is_string($r[$f]) || trim($r[$f]) === '' || ! preg_match('/^[A-Za-z0-9 \-,.\/()\']+$/', $r[$f])) {
                    return false;
                }
            }

            return str_contains($r['package_desc'], 'Fathul Qarib') && ! str_contains($r['package_desc'], '#');
        });
    }

    public function test_booking_tells_why_the_waybill_is_not_ready_instead_of_hiding_it()
    {
        Storage::fake('local');
        $this->fakeApi(generateFails: true); // pembuatan AWB ditolak Everpro; order sudah terbentuk
        $this->configure();
        $o = $this->order();
        $o->update(['status' => OrderStatus::SiapPacking]);

        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping", ['courier_company' => 'sicepat', 'courier_type' => 'SICEPAT_REG'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, 'belum tersedia') && str_contains($m, 'Akses generate AWB belum aktif'));
        $this->assertNull(Shipment::first()->waybill_id);
    }

    public function test_cancel_marks_shipment_canceled_and_allows_rebooking()
    {
        Storage::fake('local');
        $this->fakeApi();
        $this->configure();
        $o = $this->order();
        $o->update(['status' => OrderStatus::SiapPacking]);
        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping", ['courier_company' => 'sicepat', 'courier_type' => 'SICEPAT_REG']);

        // Pembatalan dilakukan di web Everpro; ERP hanya mencatat (tanpa memanggil API pembatalan).
        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping/cancelled", ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping/cancelled", ['reason' => 'pembeli batal'])->assertSessionHasNoErrors();
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/cancel'));
        $this->assertSame('CANCELED', Shipment::first()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'shipping.cancel_external']);

        // Setelah dibatalkan, order bisa dibooking ulang. Everpro melarang client_order_no yang
        // sudah CANCELED dipakai lagi, jadi referensinya diberi akhiran -R2.
        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping", ['courier_company' => 'jne', 'courier_type' => 'JNE_REG'])->assertSessionHasNoErrors();
        $this->assertSame(2, Shipment::count());
        $this->assertSame(1, Shipment::where('status', '!=', 'CANCELED')->count());
        $this->assertSame([$o->number, $o->number.'-R2'], Shipment::orderBy('id')->pluck('tracking_id')->all());
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/shipment/v2/orders') && $r['client_order_no'] === $o->number.'-R2');

        // Pembatalan berikutnya memakai referensi booking yang aktif.
        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping/cancelled", ['reason' => 'ganti kurir lagi'])->assertSessionHasNoErrors();
        $this->assertSame(2, Shipment::where('status', 'CANCELED')->count());

        // Callback CANCELED untuk pengiriman yang sudah dibatalkan tetap bisa dicocokkan.
        $this->postJson('/webhooks/everpro', ['client_order_no' => $o->number, 'tracking_code' => 'CANCELED', 'awb_number' => 'AWB-777'], ['x-everpro-key' => 'cb-rahasia-789'])->assertOk();
        $this->assertSame('CANCELED', Shipment::orderBy('id')->first()->status);
    }

    public function test_phone_and_name_rules_of_everpro_are_checked_before_booking()
    {
        $this->fakeApi();
        $this->configure();

        // Nomor non-Indonesia ditolak sebelum memanggil Everpro.
        $o = $this->order(['phone' => '+20 100 123 4567']);
        $o->update(['status' => OrderStatus::SiapPacking]);
        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping", ['courier_company' => 'sicepat', 'courier_type' => 'SICEPAT_REG'])->assertSessionHasErrors('shipping');
        $this->assertStringContainsString('Gunakan nomor Indonesia', session('errors')->first('shipping'));
        $this->assertSame(0, Shipment::count());
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/shipment/v2/orders'));

        // Nama penerima minimal 3 karakter.
        $o->customer->update(['phone' => '0812 3456 7890', 'name' => 'Al']);
        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping", ['courier_company' => 'sicepat', 'courier_type' => 'SICEPAT_REG'])->assertSessionHasErrors('shipping');
        $this->assertStringContainsString('minimal 3 karakter', session('errors')->first('shipping'));
        $this->assertSame(0, Shipment::count());

        // Nomor ditulis 8xxx (tanpa 0) dirapikan menjadi 08xxx.
        $o->customer->update(['name' => 'Ahmad', 'phone' => '812-3456-7890']);
        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping", ['courier_company' => 'sicepat', 'courier_type' => 'SICEPAT_REG'])->assertSessionHasNoErrors();
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/shipment/v2/orders') && $r['receiver_phone'] === '6281234567890');
    }

    public function test_callback_is_hidden_until_key_exists_and_checks_header()
    {
        $this->postJson('/webhooks/everpro', [])->assertNotFound();
        $this->fakeApi();
        $this->configure();

        $this->postJson('/webhooks/everpro', ['awb_number' => 'X'], ['x-everpro-key' => 'salah'])->assertUnauthorized();
        $this->postJson('/webhooks/everpro', [], ['x-everpro-key' => 'cb-rahasia-789'])->assertOk();
    }

    public function test_callbacks_update_awb_and_status_and_fetch_label()
    {
        Storage::fake('local');
        $this->fakeApi(awbReady: false);
        $this->configure();
        $o = $this->order();
        $o->update(['status' => OrderStatus::SiapPacking]);
        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping", ['courier_company' => 'sicepat', 'courier_type' => 'SICEPAT_REG']);
        $this->assertNull(Shipment::first()->waybill_id);
        $h = ['x-everpro-key' => 'cb-rahasia-789'];

        // Callback AWB: nomor resi terbit → resi PDF diambil otomatis.
        $this->postJson('/webhooks/everpro', ['awb_number' => 'AWB-777', 'client_order_no' => $o->number, 'logistic_reference_number' => 'LRN-1'], $h)->assertOk();
        $this->assertSame('AWB-777', Shipment::first()->waybill_id);
        $this->assertSame(1, DB::table('shipping_labels')->count());

        // Callback tracking: status berubah.
        $this->postJson('/webhooks/everpro', ['awb_number' => 'AWB-777', 'client_order_no' => $o->number, 'tracking_code' => 'DELIVERED'], $h)->assertOk();
        $this->assertSame('DELIVERED', Shipment::first()->status);

        // Callback CANCELED (dibatalkan di web Everpro): status batal, resi PDF lama dibuang dan tidak diambil lagi.
        $this->postJson('/webhooks/everpro', ['awb_number' => 'AWB-777', 'client_order_no' => $o->number, 'tracking_code' => 'CANCELED'], $h)->assertOk();
        $this->assertSame('CANCELED', Shipment::first()->status);
        $this->assertSame(0, DB::table('shipping_labels')->count());
        $this->postJson('/webhooks/everpro', ['awb_number' => 'AWB-777', 'client_order_no' => $o->number, 'tracking_code' => 'CANCELED'], $h)->assertOk();
        $this->assertSame(0, DB::table('shipping_labels')->count());

        // Order yang tidak dikenal diabaikan tanpa error dan tanpa membuat data.
        $this->postJson('/webhooks/everpro', ['awb_number' => 'AWB-0', 'client_order_no' => 'ASY-0000-0000', 'tracking_code' => 'DELIVERED'], $h)->assertOk();
        $this->assertSame(1, Shipment::count());
    }

    public function test_existing_biteship_shipment_keeps_working_after_switching_provider()
    {
        $this->fakeApi();
        $this->configure();
        $o = $this->order();
        Shipment::create(['order_id' => $o->id, 'provider' => 'biteship', 'courier_company' => 'jne', 'courier_type' => 'reg', 'service_name' => 'jne reg', 'price' => 9000, 'biteship_order_id' => 'bs-1', 'waybill_id' => 'WYB-1', 'status' => 'confirmed', 'is_test' => true, 'created_by' => $this->admin->id]);

        $this->actingAs($this->admin)->get("/orders/{$o->id}")->assertInertia(fn ($p) => $p->where('shipment.provider', 'Biteship')->where('shipment.waybill_id', 'WYB-1')->where('shipment.can_cancel', false)->where('shipping_can.provider', 'Everpro'));
    }
}
