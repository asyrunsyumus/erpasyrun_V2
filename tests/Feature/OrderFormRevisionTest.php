<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Customer;
use App\Models\Maktabah;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Revisi "Edit ERP": form order (pembeli/kitab baru, harga), pembayaran default, dan kurs baku. */
class OrderFormRevisionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    private User $mesir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->role(Role::Admin)->create();
        $this->owner = User::factory()->role(Role::Owner)->create();
        $this->mesir = User::factory()->role(Role::Mesir)->create();
    }

    private function product(): Product
    {
        return Product::create(['title_latin' => 'Arbain', 'weight_grams' => 400, 'primary_maktabah_id' => Maktabah::create(['name' => 'Toko'])->id, 'price_egp' => 2000, 'price_regular' => 70000, 'price_reseller' => 60000]);
    }

    public function test_order_without_payment_choice_is_unpaid_and_waits_for_payment()
    {
        $p = $this->product();
        $c = Customer::create(['name' => 'Ahmad', 'type' => 'reguler']);
        $this->actingAs($this->admin)->post('/orders', ['customer_id' => $c->id, 'channel' => 'whatsapp', 'items' => [['product_id' => $p->id, 'qty' => 1]]])->assertSessionHasNoErrors();

        $o = Order::latest('id')->first();
        $this->assertSame('unpaid', $o->payment_status);
        $this->assertSame(0, DB::table('purchase_needs')->count());
    }

    public function test_shopee_is_always_paid()
    {
        $p = $this->product();
        $c = Customer::create(['name' => 'Ahmad', 'type' => 'reguler']);
        $this->actingAs($this->admin)->post('/orders', ['customer_id' => $c->id, 'channel' => 'shopee', 'items' => [['product_id' => $p->id, 'qty' => 1]]])->assertSessionHasNoErrors();
        $this->assertSame('paid', Order::latest('id')->first()->payment_status);
    }

    public function test_edited_price_is_used_and_saved_to_master_for_that_customer_type()
    {
        $p = $this->product();
        $reg = Customer::create(['name' => 'Ahmad', 'type' => 'reguler']);
        $res = Customer::create(['name' => 'Toko Barokah', 'type' => 'reseller']);

        $this->actingAs($this->admin)->post('/orders', ['customer_id' => $reg->id, 'channel' => 'whatsapp', 'items' => [['product_id' => $p->id, 'qty' => 2, 'unit_price' => 80000]]])->assertSessionHasNoErrors();
        $o = Order::latest('id')->first();
        $this->assertSame(80000, (int) $o->items()->first()->unit_price);
        $this->assertSame(160000, (int) $o->subtotal);
        $this->assertSame(80000, (int) $p->fresh()->price_regular);
        $this->assertSame(60000, (int) $p->fresh()->price_reseller);

        // Order berikutnya (harga master baru) tidak mengubah order lama.
        $this->actingAs($this->admin)->post('/orders', ['customer_id' => $reg->id, 'channel' => 'whatsapp', 'items' => [['product_id' => $p->id, 'qty' => 1]]])->assertSessionHasNoErrors();
        $this->assertSame(80000, (int) Order::latest('id')->first()->subtotal);
        $this->assertSame(160000, (int) $o->fresh()->subtotal);

        // Reseller: hanya kolom reseller yang berubah.
        $this->actingAs($this->admin)->post('/orders', ['customer_id' => $res->id, 'channel' => 'whatsapp', 'items' => [['product_id' => $p->id, 'qty' => 1, 'unit_price' => 55000]]])->assertSessionHasNoErrors();
        $this->assertSame(55000, (int) $p->fresh()->price_reseller);
        $this->assertSame(80000, (int) $p->fresh()->price_regular);
        $this->assertTrue(DB::table('audit_logs')->where('action', 'product.price_from_order')->exists());
    }

    public function test_missing_master_price_can_be_filled_in_the_order()
    {
        $p = Product::create(['title_latin' => 'Baru', 'weight_grams' => 300, 'price_egp' => 0, 'price_regular' => 0, 'price_reseller' => 0]);
        $c = Customer::create(['name' => 'Ahmad', 'type' => 'reguler']);
        $this->actingAs($this->admin)->post('/orders', ['customer_id' => $c->id, 'channel' => 'whatsapp', 'items' => [['product_id' => $p->id, 'qty' => 1]]])->assertSessionHasErrors('items');
        $this->actingAs($this->admin)->post('/orders', ['customer_id' => $c->id, 'channel' => 'whatsapp', 'items' => [['product_id' => $p->id, 'qty' => 1, 'unit_price' => 50000]]])->assertSessionHasNoErrors();
        $this->assertSame(50000, (int) $p->fresh()->price_regular);
    }

    public function test_quick_add_customer_and_product_from_order_form()
    {
        $this->actingAs($this->admin)->postJson('/orders/quick/customer', ['name' => '', 'type' => 'reguler'])->assertStatus(422);
        $r = $this->actingAs($this->admin)->postJson('/orders/quick/customer', ['name' => 'Fatimah', 'type' => 'reseller', 'phone' => '081234567890', 'city' => 'Malang'])->assertCreated();
        $this->assertSame('Fatimah', $r->json('name'));
        $this->assertSame('reseller', Customer::find($r->json('id'))->type);

        $this->actingAs($this->admin)->postJson('/orders/quick/product', ['title_latin' => 'Kitab Baru'])->assertStatus(422);
        $r = $this->actingAs($this->admin)->postJson('/orders/quick/product', ['title_latin' => 'Kitab Baru', 'price_regular' => 90000, 'price_reseller' => 80000])->assertCreated();
        $p = Product::find($r->json('id'));
        $this->assertTrue($p->is_active);
        $this->assertSame($p->sku, $r->json('sku'));

        // Tim Mesir tidak boleh.
        $this->actingAs($this->mesir)->postJson('/orders/quick/customer', ['name' => 'X', 'type' => 'reguler'])->assertForbidden();
    }

    public function test_reseller_price_is_optional_and_falls_back_to_regular()
    {
        $r = $this->actingAs($this->admin)->postJson('/orders/quick/product', ['title_latin' => 'Tanpa Reseller', 'price_regular' => 90000, 'weight_grams' => 300])->assertCreated();
        $p = Product::find($r->json('id'));
        $this->assertSame(0, (int) $p->price_reseller);

        $res = Customer::create(['name' => 'Toko Barokah', 'type' => 'reseller']);
        $this->actingAs($this->admin)->post('/orders', ['customer_id' => $res->id, 'channel' => 'whatsapp', 'items' => [['product_id' => $p->id, 'qty' => 2]]])->assertSessionHasNoErrors();
        $this->assertSame(180000, (int) Order::latest('id')->first()->subtotal);

        // Harga yang diedit untuk reseller tanpa harga reseller masuk ke harga reguler.
        $this->actingAs($this->admin)->post('/orders', ['customer_id' => $res->id, 'channel' => 'whatsapp', 'items' => [['product_id' => $p->id, 'qty' => 1, 'unit_price' => 85000]]])->assertSessionHasNoErrors();
        $this->assertSame(85000, (int) $p->fresh()->price_regular);
        $this->assertSame(0, (int) $p->fresh()->price_reseller);

        // Lookup form order menampilkan harga reguler untuk reseller.
        $this->actingAs($this->admin)->getJson("/orders/lookup/products?type=reseller&q={$p->sku}")->assertJsonPath('0.price', 85000);

        // Owner boleh menyimpan produk tanpa harga reseller.
        $this->actingAs($this->owner)->post("/products/{$p->id}", ['title_latin' => 'Tanpa Reseller', 'price_egp' => 0, 'price_regular' => 85000, 'price_reseller' => null])->assertSessionHasNoErrors();
    }

    public function test_purchases_always_use_the_standard_rate_from_settings()
    {
        $p = $this->product();
        $toko = Maktabah::first();
        $c = Customer::create(['name' => 'Ahmad', 'type' => 'reguler']);
        $this->actingAs($this->admin)->post('/orders', ['customer_id' => $c->id, 'channel' => 'whatsapp', 'payment_status' => 'paid', 'items' => [['product_id' => $p->id, 'qty' => 1]]])->assertSessionHasNoErrors();
        $buy = ['product_id' => $p->id, 'maktabah_id' => $toko->id, 'qty' => 1, 'price_egp' => 2000, 'purchased_at' => now()->toDateString()];

        // Kurs baku belum diatur → ditolak dengan pesan jelas.
        $this->actingAs($this->mesir)->post('/purchases', $buy)->assertSessionHasErrors('rate');

        $this->actingAs($this->owner)->post('/purchases/rate', ['rate' => 3100000])->assertSessionHasNoErrors();
        // Kurs yang dikirim dari form diabaikan.
        $this->actingAs($this->mesir)->post('/purchases', $buy + ['rate' => 9999999])->assertSessionHasNoErrors();
        $this->assertSame(3100000, (int) DB::table('purchases')->value('rate'));

        // Owner mengubah kurs → pembelian berikutnya ikut, yang lama tetap.
        $this->actingAs($this->owner)->post('/purchases/rate', ['rate' => 3200000])->assertSessionHasNoErrors();
        $this->assertSame(3100000, (int) DB::table('purchases')->value('rate'));
    }

    public function test_add_ready_stock_is_logged_and_respects_roles_and_cost()
    {
        $p = $this->product();
        $gudang = User::factory()->role(Role::Gudang)->create();

        $this->actingAs($this->mesir)->post("/products/{$p->id}/stock", ['qty' => 5, 'unit_cost' => 99999])->assertSessionHasNoErrors();
        // Bukan Owner: modal diabaikan.
        $this->assertSame(0, (int) DB::table('stock_movements')->where('type', 'tambah_stok')->value('unit_cost_idr'));
        $this->assertSame(5, (int) DB::table('product_stock')->where('product_id', $p->id)->value('qty'));

        $this->actingAs($this->owner)->post("/products/{$p->id}/stock", ['qty' => 5, 'unit_cost' => 50000, 'note' => 'stok lama'])->assertSessionHasNoErrors();
        $this->assertSame(10, (int) DB::table('product_stock')->where('product_id', $p->id)->value('qty'));
        // Rata-rata bergerak: 5 buah tanpa modal + 5 buah @50.000.
        $this->assertSame(25000, (int) DB::table('product_stock')->where('product_id', $p->id)->value('avg_cost_idr'));
        $this->assertSame(2, DB::table('stock_movements')->where('type', 'tambah_stok')->count());

        $this->actingAs($this->admin)->post("/products/{$p->id}/stock", ['qty' => 0])->assertSessionHasErrors('qty');
        $this->actingAs($gudang)->post("/products/{$p->id}/stock", ['qty' => 1])->assertForbidden();
    }

    public function test_rate_setting_is_shown_on_shop_settings_for_owner()
    {
        $this->actingAs($this->owner)->post('/purchases/rate', ['rate' => 3150000])->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->get('/shop-settings')->assertInertia(fn ($p) => $p->where('default_rate', 3150000));
        $this->actingAs($this->admin)->post('/purchases/rate', ['rate' => 3150000])->assertForbidden();
    }
}
