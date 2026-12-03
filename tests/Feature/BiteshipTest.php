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
use Tests\TestCase;

class BiteshipTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'biteship_test.abc123secret';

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

    private function configure(): void
    {
        $this->actingAs($this->owner)->put('/shop-settings/shipping', [
            'api_key' => self::KEY,
            'origin_name' => 'Maktabah Asyrun Syumus',
            'origin_phone' => '081200000000',
            'origin_address' => 'Jl. Gudang 1, Jombang',
            'origin_postal_code' => '61419',
            'couriers' => 'jne,sicepat',
        ])->assertSessionHasNoErrors();
    }

    private function order(array $customer = [], array $product = []): Order
    {
        $toko = Maktabah::create(['name' => 'Dar al-Salam']);
        $p = Product::create($product + ['title_latin' => 'Arbain', 'weight_grams' => 420, 'primary_maktabah_id' => $toko->id, 'price_egp' => 2000, 'price_regular' => 70000, 'price_reseller' => 60000]);
        $c = Customer::create($customer + ['name' => 'Ahmad', 'type' => 'reguler', 'phone' => '081234567890', 'address' => 'Jl. Mawar 3', 'city' => 'Surabaya', 'kecamatan' => 'Gubeng', 'kode_pos' => '60281']);
        $this->actingAs($this->admin)->post('/orders', [
            'customer_id' => $c->id, 'channel' => 'whatsapp', 'payment_status' => 'paid',
            'items' => [['product_id' => $p->id, 'qty' => 2]],
        ])->assertSessionHasNoErrors();

        return Order::latest('id')->first();
    }

    private function fakeApi(): void
    {
        Http::fake([
            'api.biteship.com/v1/rates/couriers' => Http::response(['success' => true, 'pricing' => [
                ['courier_code' => 'jne', 'courier_name' => 'JNE', 'courier_service_code' => 'yes', 'courier_service_name' => 'YES', 'duration' => '1 day', 'price' => 30000],
                ['courier_code' => 'sicepat', 'courier_name' => 'SiCepat', 'courier_service_code' => 'reg', 'courier_service_name' => 'REG', 'duration' => '2 - 3 days', 'price' => 18000],
            ]]),
            'api.biteship.com/v1/orders' => Http::response(['success' => true, 'id' => 'bs-order-1', 'price' => 18000, 'status' => 'confirmed', 'courier' => ['tracking_id' => 'trk-1', 'waybill_id' => 'WYB-123', 'company' => 'sicepat', 'type' => 'reg']]),
            'api.biteship.com/v1/couriers' => Http::response(['success' => true, 'couriers' => [['courier_code' => 'jne'], ['courier_code' => 'sicepat']]]),
        ]);
    }

    public function test_only_owner_manages_settings_and_key_is_encrypted_and_never_returned()
    {
        $this->actingAs($this->admin)->put('/shop-settings/shipping', ['api_key' => self::KEY])->assertForbidden();
        $this->actingAs($this->owner)->put('/shop-settings/shipping', ['api_key' => 'sembarang'])->assertSessionHasErrors('api_key');

        $this->configure();
        $raw = (string) DB::table('settings')->where('key', 'biteship_api_key_test')->value('value');
        $this->assertNotSame('', $raw);
        $this->assertStringNotContainsString('abc123secret', $raw);

        $res = $this->actingAs($this->owner)->get('/shop-settings')->assertOk();
        $this->assertStringNotContainsString('abc123secret', $res->getContent());
        $res->assertInertia(fn ($p) => $p->where('shipping.has_key', true)->where('shipping.mode', 'uji coba')->where('shipping.origin_postal_code', '61419'));
    }

    public function test_test_and_live_keys_are_stored_separately_and_mode_switches_without_losing_either()
    {
        $this->fakeApi();
        $live = 'biteship_live.zzz999secret';
        $this->configure(); // kunci uji coba pertama → mode awal uji coba
        $api = fn () => app(\App\Services\Biteship::class);
        $this->assertSame('test', $api()->env());

        // Kunci produksi ditambahkan; mode tetap uji coba sampai Owner memilih.
        $this->actingAs($this->owner)->put('/shop-settings/shipping', ['api_key' => $live])->assertSessionHasNoErrors();
        foreach (['biteship_api_key_test' => 'abc123secret', 'biteship_api_key_live' => 'zzz999secret'] as $k => $plain) {
            $raw = (string) DB::table('settings')->where('key', $k)->value('value');
            $this->assertNotSame('', $raw);
            $this->assertStringNotContainsString($plain, $raw);
        }
        $this->assertSame('test', $api()->env());
        $this->assertSame(self::KEY, $api()->key());

        // Pindah ke produksi: Tes koneksi memakai kunci produksi, kunci uji coba tetap tersimpan.
        $this->actingAs($this->owner)->put('/shop-settings/shipping', ['env' => 'live'])->assertSessionHasNoErrors();
        $this->assertSame($live, $api()->key());
        $this->assertFalse($api()->isTest());
        $this->actingAs($this->owner)->post('/shop-settings/shipping/test')->assertSessionHas('success', fn ($m) => str_contains($m, 'produksi'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/couriers') && $r->hasHeader('authorization', $live));

        // Kembali ke uji coba semudah memilihnya.
        $this->actingAs($this->owner)->put('/shop-settings/shipping', ['env' => 'test'])->assertSessionHasNoErrors();
        $this->assertSame(self::KEY, $api()->key());
        $this->assertTrue($api()->isTest());
        $this->actingAs($this->owner)->get('/shop-settings')->assertInertia(fn ($p) => $p->where('shipping.has_key_test', true)->where('shipping.has_key_live', true)->where('shipping.env', 'test'));
    }

    public function test_cannot_switch_to_a_mode_without_its_key_and_legacy_single_key_still_works()
    {
        // Data lama di server: satu kunci terenkripsi di baris biteship_api_key.
        DB::table('settings')->insert(['key' => 'biteship_api_key', 'value' => \Illuminate\Support\Facades\Crypt::encryptString(self::KEY), 'created_at' => now(), 'updated_at' => now()]);
        $api = app(\App\Services\Biteship::class);
        $this->assertTrue($api->configured());
        $this->assertSame('test', $api->env());
        $this->assertSame(self::KEY, $api->key());

        $this->actingAs($this->owner)->put('/shop-settings/shipping', ['env' => 'live'])->assertSessionHasErrors('env');
        $this->assertSame('test', app(\App\Services\Biteship::class)->env());
        $this->actingAs($this->admin)->put('/shop-settings/shipping', ['env' => 'live'])->assertForbidden();

        // Menambah kunci produksi tidak memindahkan mode dari uji coba dengan sendirinya.
        $this->actingAs($this->owner)->put('/shop-settings/shipping', ['api_key' => 'biteship_live.xyz789'])->assertSessionHasNoErrors();
        $this->assertSame('test', app(\App\Services\Biteship::class)->env());
        $this->assertSame(self::KEY, app(\App\Services\Biteship::class)->key());
        $this->assertTrue(app(\App\Services\Biteship::class)->hasKey('live'));
    }

    public function test_empty_key_keeps_the_saved_one()
    {
        $this->configure();
        $this->actingAs($this->owner)->put('/shop-settings/shipping', ['api_key' => '', 'origin_postal_code' => '61419'])->assertSessionHasNoErrors();
        $this->assertTrue(app(\App\Services\Biteship::class)->configured());
        $this->assertSame(self::KEY, app(\App\Services\Biteship::class)->key());
    }

    public function test_courier_list_is_normalised_and_bad_input_explained()
    {
        $this->configure();
        // Spasi dan huruf besar dibereskan otomatis.
        $this->actingAs($this->owner)->put('/shop-settings/shipping', ['couriers' => ' JNE, Si Cepat ,jne'])->assertSessionHasNoErrors();
        $this->assertSame('jne,sicepat', DB::table('settings')->where('key', 'biteship_couriers')->value('value'));

        // Karakter aneh tetap ditolak dengan pesan yang jelas.
        $this->actingAs($this->owner)->put('/shop-settings/shipping', ['couriers' => 'jne;sicepat'])->assertSessionHasErrors(['couriers' => 'Isi dengan kode kurir yang dipisah koma, mis. jne,sicepat. Klik Tes koneksi untuk melihat kode yang tersedia.']);
    }

    public function test_connection_test_lists_courier_codes()
    {
        $this->fakeApi();
        $this->configure();
        $this->actingAs($this->owner)->post('/shop-settings/shipping/test')->assertSessionHas('success', fn ($m) => str_contains($m, 'Kode kurir: jne, sicepat'));
    }

    public function test_connection_test_uses_the_key()
    {
        $this->fakeApi();
        $this->configure();
        $this->actingAs($this->owner)->post('/shop-settings/shipping/test')->assertSessionHas('success', fn ($m) => str_contains($m, '2 kurir'));
        Http::assertSent(fn (Request $r) => $r->hasHeader('authorization', self::KEY) && str_ends_with($r->url(), '/v1/couriers'));
    }

    public function test_rates_are_sorted_cheapest_first_and_payload_is_correct()
    {
        $this->fakeApi();
        $this->configure();
        $o = $this->order();

        $res = $this->actingAs($this->admin)->postJson("/orders/{$o->id}/shipping/rates")->assertOk();
        $this->assertSame([18000, 30000], array_column($res->json('rates'), 'price'));
        $this->assertSame('sicepat', $res->json('rates.0.company'));

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/rates/couriers')
            && $r['origin_postal_code'] === 61419 && $r['destination_postal_code'] === 60281
            && $r['couriers'] === 'jne,sicepat' && $r['items'][0]['weight'] === 420 && $r['items'][0]['quantity'] === 2);
    }

    public function test_rates_explain_what_is_missing()
    {
        $this->fakeApi();
        $o = $this->order();
        // Belum diaktifkan
        $this->actingAs($this->admin)->postJson("/orders/{$o->id}/shipping/rates")->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'belum diaktifkan'));

        $this->configure();
        $o->customer->update(['kode_pos' => null]);
        $this->actingAs($this->admin)->postJson("/orders/{$o->id}/shipping/rates")->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Kode pos'));
    }

    public function test_rates_blocked_when_product_weight_missing()
    {
        $this->fakeApi();
        $this->configure();
        $o = $this->order();
        // ERP menolak order tanpa berat, jadi berat dikosongkan setelah order dibuat (mis. data diubah belakangan).
        Product::query()->update(['weight_grams' => null]);
        $this->actingAs($this->admin)->postJson("/orders/{$o->id}/shipping/rates")->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Berat'));
    }

    public function test_quote_from_new_order_form_works_before_order_exists()
    {
        $this->fakeApi();
        $this->configure();
        $toko = Maktabah::create(['name' => 'Dar al-Salam']);
        $p = Product::create(['title_latin' => 'Arbain', 'weight_grams' => null, 'primary_maktabah_id' => $toko->id, 'price_egp' => 1, 'price_regular' => 70000, 'price_reseller' => 60000]);
        $c = Customer::create(['name' => 'Budi', 'type' => 'reseller', 'phone' => '0812', 'kode_pos' => '60281']);

        // Berat kitab kosong di master → memakai berat yang diisi di form.
        $res = $this->actingAs($this->admin)->postJson('/orders/shipping/quote', [
            'customer_id' => $c->id, 'items' => [['product_id' => $p->id, 'qty' => 3, 'weight_grams' => 300]],
        ])->assertOk();
        $this->assertSame([18000, 30000], array_column($res->json('rates'), 'price'));
        $this->assertSame(0, Order::count());
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/rates/couriers')
            && $r['destination_postal_code'] === 60281 && $r['items'][0]['weight'] === 300
            && $r['items'][0]['quantity'] === 3 && $r['items'][0]['value'] === 60000);

        // Tanpa berat sama sekali → pesan jelas.
        $this->actingAs($this->admin)->postJson('/orders/shipping/quote', ['customer_id' => $c->id, 'items' => [['product_id' => $p->id, 'qty' => 1]]])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Berat'));
        // Keranjang kosong ditolak validasi.
        $this->actingAs($this->admin)->postJson('/orders/shipping/quote', ['customer_id' => $c->id, 'items' => []])->assertStatus(422)->assertJsonValidationErrors('items');
    }

    public function test_quote_is_blocked_for_warehouse_and_create_page_knows_if_enabled()
    {
        $this->actingAs($this->gudang)->postJson('/orders/shipping/quote', ['customer_id' => 1, 'items' => []])->assertForbidden();

        $this->actingAs($this->admin)->get('/orders/create')->assertInertia(fn ($p) => $p->where('shipping_enabled', false));
        $this->configure();
        $this->actingAs($this->admin)->get('/orders/create')->assertInertia(fn ($p) => $p->where('shipping_enabled', true));
    }

    public function test_warehouse_cannot_use_shipping()
    {
        $this->configure();
        $o = $this->order();
        $this->actingAs($this->gudang)->postJson("/orders/{$o->id}/shipping/rates")->assertForbidden();
        $this->actingAs($this->gudang)->post("/orders/{$o->id}/shipping", ['courier_company' => 'jne', 'courier_type' => 'reg'])->assertForbidden();
    }

    public function test_booking_requires_packing_stage_then_saves_waybill_once()
    {
        $this->fakeApi();
        $this->configure();
        $o = $this->order();

        // Belum siap packing → ditolak, tidak ada panggilan ke Biteship untuk order.
        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping", ['courier_company' => 'sicepat', 'courier_type' => 'reg'])->assertStatus(409);
        $this->assertSame(0, Shipment::count());

        $o->update(['status' => OrderStatus::SiapPacking]);
        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping", ['courier_company' => 'sicepat', 'courier_type' => 'reg'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, 'WYB-123'));

        $s = Shipment::first();
        $this->assertSame('WYB-123', $s->waybill_id);
        $this->assertSame('bs-order-1', $s->biteship_order_id);
        $this->assertTrue($s->is_test);
        $this->assertDatabaseHas('audit_logs', ['action' => 'shipping.book']);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/orders')
            && $r['reference_id'] === $o->number && $r['destination_contact_phone'] === '081234567890'
            && $r['courier_company'] === 'sicepat' && $r['delivery_type'] === 'now');

        // Tidak boleh dobel.
        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping", ['courier_company' => 'sicepat', 'courier_type' => 'reg'])->assertStatus(409);
        $this->assertSame(1, Shipment::count());
    }

    public function test_api_error_is_shown_and_nothing_is_saved()
    {
        $this->configure();
        $o = $this->order();
        $o->update(['status' => OrderStatus::SiapPacking]);
        Http::fake(['api.biteship.com/v1/orders' => Http::response(['success' => false, 'error' => 'Saldo Biteship tidak cukup', 'code' => 40200000], 400)]);

        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping", ['courier_company' => 'jne', 'courier_type' => 'reg'])->assertSessionHasErrors(['shipping' => 'Saldo Biteship tidak cukup']);
        $this->assertSame(0, Shipment::count());
    }

    public function test_webhook_is_hidden_until_secret_exists_and_checks_it()
    {
        $this->post('/webhooks/biteship', [])->assertNotFound();

        $this->fakeApi();
        $this->configure();
        $secret = (string) DB::table('settings')->where('key', 'biteship_webhook_secret')->value('value');
        $this->assertGreaterThanOrEqual(40, strlen($secret));

        $this->postJson('/webhooks/biteship', [], ['X-Erp-Signature' => 'salah'])->assertUnauthorized();
        // Permintaan uji saat webhook didaftarkan: tanpa isi, header benar → 200.
        $this->postJson('/webhooks/biteship', [], ['X-Erp-Signature' => $secret])->assertOk();
    }

    public function test_webhook_updates_status_waybill_and_price_of_existing_shipment_only()
    {
        $this->fakeApi();
        $this->configure();
        $o = $this->order();
        $o->update(['status' => OrderStatus::SiapPacking]);
        $this->actingAs($this->admin)->post("/orders/{$o->id}/shipping", ['courier_company' => 'sicepat', 'courier_type' => 'reg']);
        $secret = (string) DB::table('settings')->where('key', 'biteship_webhook_secret')->value('value');
        $h = ['X-Erp-Signature' => $secret];

        $this->postJson('/webhooks/biteship', ['event' => 'order.status', 'order_id' => 'bs-order-1', 'status' => 'delivered', 'courier_waybill_id' => 'WYB-999'], $h)->assertOk();
        $s = Shipment::first();
        $this->assertSame('delivered', $s->status);
        $this->assertSame('WYB-999', $s->waybill_id);

        $this->postJson('/webhooks/biteship', ['event' => 'order.price', 'order_id' => 'bs-order-1', 'price' => 21000, 'status' => 'picked'], $h)->assertOk();
        $this->assertSame(21000, Shipment::first()->price);

        // Order yang tidak dikenal diabaikan, tanpa error dan tanpa membuat data baru.
        $this->postJson('/webhooks/biteship', ['event' => 'order.status', 'order_id' => 'tidak-ada', 'status' => 'delivered'], $h)->assertOk();
        $this->assertSame(1, Shipment::count());
    }

    public function test_order_page_exposes_shipping_state()
    {
        $this->configure();
        $o = $this->order();
        $this->actingAs($this->admin)->get("/orders/{$o->id}")->assertInertia(fn ($p) => $p->where('shipping_can.enabled', true)->where('shipping_can.quote', true)->where('shipping_can.book', false)->where('shipment', null));
    }
}
