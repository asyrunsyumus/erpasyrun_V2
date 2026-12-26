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
use App\Services\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Ubah order, hapus permanen (verifikasi Owner), dan kosong/batal/pindah bagasi dari Belanja Mesir. */
class OrderEditAndHoldTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    private User $mesir;

    private User $gudang;

    private Product $a; // 1000 g

    private Product $b; // 500 g

    private Product $indo;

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
        $wadi = Maktabah::create(['name' => '(Indo) Al Wadi']);
        $this->a = Product::create(['title_latin' => 'Tafsir', 'weight_grams' => 1000, 'primary_maktabah_id' => $this->toko->id, 'price_egp' => 10000, 'price_regular' => 300000, 'price_reseller' => 280000]);
        $this->b = Product::create(['title_latin' => 'Riyadh', 'weight_grams' => 500, 'primary_maktabah_id' => $this->toko->id, 'price_egp' => 5000, 'price_regular' => 100000, 'price_reseller' => 90000]);
        $this->indo = Product::create(['title_latin' => 'Matan', 'weight_grams' => 300, 'primary_maktabah_id' => $wadi->id, 'price_egp' => 0, 'price_regular' => 25000, 'price_reseller' => 20000]);
        $this->cust = Customer::create(['name' => 'Ahmad', 'type' => 'reguler']);
    }

    private function lines(array $items): array
    {
        return array_map(fn ($p) => ['product_id' => $p[0]->id, 'qty' => $p[1]] + (isset($p[2]) ? ['unit_price' => $p[2]] : []), $items);
    }

    private function order(array $items, string $payment = 'paid'): Order
    {
        $this->actingAs($this->admin)->post('/orders', ['customer_id' => $this->cust->id, 'channel' => 'whatsapp', 'payment_status' => $payment, 'items' => $this->lines($items)])->assertSessionHasNoErrors();
        $this->travel(1)->minutes();

        return Order::latest('id')->first();
    }

    private function edit(Order $o, array $items, array $extra = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->admin)->put("/orders/{$o->id}", ['customer_id' => $o->customer_id, 'items' => $this->lines($items)] + $extra);
    }

    private function schedule(?float $kg, int $days = 7): int
    {
        $this->actingAs($this->owner)->post('/baggage', ['depart_date' => now()->addDays($days)->toDateString(), 'carrier_contact' => 'Ust. Hamid', 'quota_kg' => $kg, 'cost_idr' => 100000])->assertSessionHasNoErrors();

        return (int) DB::table('baggage_schedules')->max('id');
    }

    private function buy(Product $p, int $qty): void
    {
        $this->actingAs($this->mesir)->post('/purchases', ['product_id' => $p->id, 'maktabah_id' => $this->toko->id, 'qty' => $qty, 'price_egp' => 10000, 'purchased_at' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->travel(1)->minutes();
    }

    private function stock(Product $p): int
    {
        return (int) DB::table('product_stock')->where('product_id', $p->id)->value('qty');
    }

    private function receiveAll(): void
    {
        foreach (DB::table('inbound_lines')->whereNull('received_at')->pluck('id') as $id) {
            $this->actingAs($this->gudang)->post("/warehouse/inbound/{$id}/receive")->assertSessionHasNoErrors();
        }
    }

    private function hold(array $needIds, string $reason = 'kosong', ?string $note = null)
    {
        return $this->actingAs($this->mesir)->post('/purchases/hold', ['need_ids' => $needIds, 'reason' => $reason, 'note' => $note]);
    }

    private function needId(Order $o, Product $p): int
    {
        return (int) DB::table('purchase_needs as n')->join('order_items as i', 'i.id', '=', 'n.order_item_id')->where('i.order_id', $o->id)->where('i.product_id', $p->id)->value('n.id');
    }

    /** Pemeriksaan umum: pembagian baris, stok = jumlah mutasi, belanja = alokasi + kedatangan, muatan tidak melebihi kebutuhan. */
    private function assertConsistent(): void
    {
        foreach (DB::table('order_items')->get() as $i) {
            $this->assertSame((int) $i->qty, $i->qty_from_stock + $i->qty_to_buy + $i->qty_indo);
        }
        foreach (DB::table('product_stock')->get() as $s) {
            $this->assertSame((int) DB::table('stock_movements')->where('product_id', $s->product_id)->sum('qty'), (int) $s->qty);
            $this->assertGreaterThanOrEqual(0, (int) $s->qty);
        }
        foreach (DB::table('purchases')->get() as $p) {
            $this->assertSame((int) $p->qty, (int) DB::table('purchase_allocations')->where('purchase_id', $p->id)->sum('qty') + (int) DB::table('purchase_arrivals')->where('purchase_id', $p->id)->sum('qty'));
        }
        foreach (DB::table('purchase_needs')->get() as $n) {
            $this->assertSame((int) $n->qty_fulfilled, (int) DB::table('purchase_allocations')->where('purchase_need_id', $n->id)->sum('qty'));
        }
        foreach (DB::table('baggage_loads')->get() as $l) {
            foreach (DB::table('baggage_load_items')->where('baggage_load_id', $l->id)->get() as $li) {
                $need = (int) DB::table('order_items')->where('order_id', $l->order_id)->where('product_id', $li->product_id)->sum('qty_to_buy');
                $placed = (int) DB::table('baggage_load_items as x')->join('baggage_loads as y', 'y.id', '=', 'x.baggage_load_id')->where('y.order_id', $l->order_id)->where('x.product_id', $li->product_id)->sum('x.qty');
                $this->assertLessThanOrEqual($need, $placed);
            }
        }
        foreach (DB::table('inbound_lines')->whereNull('received_at')->get() as $r) {
            $this->assertSame((int) DB::table('baggage_load_items as x')->join('baggage_loads as y', 'y.id', '=', 'x.baggage_load_id')->where('y.reserved', false)->where('y.baggage_schedule_id', $r->baggage_schedule_id)->where('x.product_id', $r->product_id)->sum('x.qty'), (int) $r->qty);
        }
    }

    public function test_admin_edits_an_unpaid_order_and_stock_follows()
    {
        app(StockLedger::class)->move($this->a->id, 3, 'tambah_stok', $this->owner->id, 50000);
        $o = $this->order([[$this->a, 2]], 'unpaid');
        $this->assertSame(1, $this->stock($this->a));

        $this->actingAs($this->admin)->get("/orders/{$o->id}/edit")->assertOk()->assertInertia(fn ($p) => $p->component('orders/create')->where('order.lines.0.qty', 2)->where('order.lines.0.stock', 1));

        $this->edit($o, [[$this->a, 1], [$this->b, 2, 95000]], ['discount' => 10000, 'shipping_fee' => 20000, 'notes' => 'kirim cepat'])->assertSessionHasNoErrors()->assertRedirect("/orders/{$o->id}");
        $o->refresh();
        $this->assertSame(2, $this->stock($this->a));
        $this->assertSame([490000, 10000, 20000, 500000], [(int) $o->subtotal, (int) $o->discount, (int) $o->shipping_fee, (int) $o->total]);
        $this->assertSame(OrderStatus::MenungguBayar, $o->status);
        $this->assertSame(0, DB::table('purchase_needs')->count());
        $this->assertSame(100000, (int) $this->b->fresh()->price_regular); // harga master tidak ikut berubah
        $this->assertSame(50000, (int) DB::table('order_items')->where('product_id', $this->a->id)->value('unit_cost')); // modal ikut berkurang
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.update']);
        $this->assertConsistent();

        $this->actingAs($this->admin)->post("/orders/{$o->id}/paid", ['paid_at' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame(2, (int) DB::table('purchase_needs')->value('qty_needed'));
        $this->assertConsistent();
    }

    public function test_only_owner_and_admin_can_edit_and_finished_orders_are_locked()
    {
        $o = $this->order([[$this->a, 1]]);
        foreach ([$this->mesir, $this->gudang] as $u) {
            $this->edit($o, [[$this->a, 2]], as: $u)->assertForbidden();
            $this->actingAs($u)->get("/orders/{$o->id}/edit")->assertForbidden();
        }
        foreach (['selesai', 'dibatalkan', 'menunggu_pembatalan'] as $s) {
            DB::table('orders')->where('id', $o->id)->update(['status' => $s]);
            $this->edit($o, [[$this->a, 2]])->assertSessionHasErrors('items');
            $this->actingAs($this->admin)->get("/orders/{$o->id}/edit")->assertRedirect("/orders/{$o->id}");
        }
        $this->edit($o, [])->assertSessionHasErrors('items');
    }

    public function test_removing_the_only_unbought_book_moves_a_paid_order_forward()
    {
        $this->schedule(null);
        $o = $this->order([[$this->a, 1], [$this->b, 2]]);
        $this->buy($this->a, 1);
        $this->assertSame(OrderStatus::BelanjaMesir, $o->fresh()->status);

        $this->edit($o, [[$this->a, 1]])->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, 'kembalikan kelebihan Rp 200.000'));
        $this->assertSame(OrderStatus::DalamBagasi, $o->fresh()->status);
        $this->assertSame(1000, (int) DB::table('baggage_loads')->sum('weight_grams'));
        $this->assertSame(1, DB::table('inbound_lines')->count());
        $this->assertConsistent();
    }

    public function test_reducing_bought_books_turns_them_into_an_arrival_and_adding_sends_the_order_back()
    {
        $sid = $this->schedule(null);
        $o = $this->order([[$this->a, 3]]);
        $this->buy($this->a, 3);
        $this->assertSame(OrderStatus::DalamBagasi, $o->fresh()->status);

        $this->edit($o, [[$this->a, 1]])->assertSessionHasNoErrors();
        $this->assertSame(OrderStatus::DalamBagasi, $o->fresh()->status);
        $arr = DB::table('purchase_arrivals')->first();
        $this->assertSame([2, 'lebih', $sid, null], [(int) $arr->qty, $arr->source, (int) $arr->baggage_schedule_id, $arr->received_at]);
        $this->assertSame(1, (int) DB::table('inbound_lines')->value('qty'));
        $this->assertConsistent();

        // Tambah kitab baru: kembali belanja; muatan yang sudah jalan tidak terganggu.
        $this->edit($o, [[$this->a, 1], [$this->b, 1]])->assertSessionHasNoErrors();
        $this->assertSame(OrderStatus::BelanjaMesir, $o->fresh()->status);
        $this->assertConsistent();
        $this->buy($this->b, 1);
        $this->assertSame(OrderStatus::DalamBagasi, $o->fresh()->status);
        $this->assertSame(2, DB::table('inbound_lines')->count());
        $this->assertConsistent();

        $this->receiveAll();
        $this->assertSame(OrderStatus::SiapPacking, $o->fresh()->status);

        // Sudah di gudang: yang dikurangi langsung jadi stok.
        $this->edit($o, [[$this->b, 1]])->assertSessionHasNoErrors();
        $this->assertSame(OrderStatus::SiapPacking, $o->fresh()->status);
        $this->assertSame(1, $this->stock($this->a));
        $this->assertConsistent();
    }

    public function test_adding_to_a_packed_ready_order_goes_through_shopping_and_baggage_again()
    {
        app(StockLedger::class)->move($this->a->id, 1, 'tambah_stok', $this->owner->id, 50000);
        $this->schedule(null);
        $o = $this->order([[$this->a, 1]]);
        $this->assertSame(OrderStatus::SiapPacking, $o->fresh()->status);

        $this->edit($o, [[$this->a, 2]])->assertSessionHasNoErrors();
        $this->assertSame(OrderStatus::BelanjaMesir, $o->fresh()->status);
        $this->buy($this->a, 1);
        $this->receiveAll();
        $this->assertSame(OrderStatus::SiapPacking, $o->fresh()->status);
        $this->assertNotNull(DB::table('order_items')->value('unit_cost'));
        $this->assertConsistent();
    }

    public function test_indo_books_already_ordered_cannot_be_reduced_but_unordered_ones_can()
    {
        $o = $this->order([[$this->indo, 2], [$this->a, 1]]);
        $this->edit($o, [[$this->indo, 1], [$this->a, 1]])->assertSessionHasNoErrors();
        $this->assertSame(1, (int) DB::table('order_items')->where('product_id', $this->indo->id)->value('qty_indo'));

        $this->actingAs($this->admin)->post('/indo/ordered', ['order_ids' => [$o->id]])->assertSessionHasNoErrors();
        $this->edit($o, [[$this->a, 1]])->assertSessionHasErrors('items');
        $this->edit($o, [[$this->indo, 3], [$this->a, 1]])->assertSessionHasErrors('items');
        $this->assertSame(1, (int) DB::table('order_items')->where('product_id', $this->indo->id)->value('qty')); // semua dibatalkan bersama transaksi
        $this->assertConsistent();
    }

    public function test_items_are_locked_while_a_courier_is_booked()
    {
        $o = $this->order([[$this->a, 1]]);
        Shipment::create(['order_id' => $o->id, 'provider' => 'everpro', 'courier_company' => 'jne', 'courier_type' => 'reg', 'price' => 1, 'status' => 'confirmed', 'created_by' => $this->owner->id]);
        $this->edit($o, [[$this->a, 2]])->assertSessionHasErrors('items');
        $this->edit($o, [[$this->a, 1]], ['notes' => 'boleh'])->assertSessionHasNoErrors();
        $this->assertSame('boleh', $o->fresh()->notes);

        $this->actingAs($this->owner)->delete("/orders/{$o->id}", ['password' => 'password', 'reason' => 'order dobel'])->assertSessionHasErrors('password');
        $this->assertNotNull($o->fresh());
    }

    public function test_marking_a_book_empty_releases_baggage_and_tells_admin()
    {
        $this->schedule(2);
        $o1 = $this->order([[$this->a, 1], [$this->b, 1]]);
        $o2 = $this->order([[$this->a, 1]]); // tidak muat: 1,5 kg sudah dipesan
        $this->assertSame(1500, (int) DB::table('baggage_loads')->sum('weight_grams'));

        $this->actingAs($this->admin)->post('/purchases/hold', ['need_ids' => [$this->needId($o1, $this->a)], 'reason' => 'kosong'])->assertForbidden();
        $this->hold([$this->needId($o1, $this->a)], 'kosong', 'cetakan habis')->assertSessionHasNoErrors();

        // Kuota 1 kg yang lepas langsung dipakai pesanan kedua.
        $this->assertSame(500, (int) DB::table('baggage_loads')->where('order_id', $o1->id)->value('weight_grams'));
        $this->assertSame(1000, (int) DB::table('baggage_loads')->where('order_id', $o2->id)->value('weight_grams'));
        $this->assertSame(1, $this->admin->notifications()->count());
        $this->assertStringContainsString('kosong di Mesir', $this->admin->notifications()->first()->data['message']);
        $this->assertSame(1, $this->owner->notifications()->count());

        $this->actingAs($this->mesir)->get('/purchases')->assertInertia(fn ($p) => $p->has('held', 1)->where('groups.0.items.1.qty', 1)->where('groups.0.items.1.needs.0.number', $o2->number));
        $this->actingAs($this->admin)->get('/orders?payment=kosong')->assertInertia(fn ($p) => $p->has('items.data', 1)->where('items.data.0.held', true));

        // Belanja berikutnya tidak mengisi kebutuhan yang ditahan, dan ordernya tidak maju.
        $this->buy($this->a, 1);
        $this->buy($this->b, 1);
        $this->assertSame(OrderStatus::DalamBagasi, $o2->fresh()->status);
        $this->assertSame(OrderStatus::BelanjaMesir, $o1->fresh()->status);

        // Admin menghapus kitab kosong dari order → jalan lagi.
        $this->edit($o1, [[$this->b, 1]])->assertSessionHasNoErrors();
        $this->assertSame(OrderStatus::DalamBagasi, $o1->fresh()->status);
        $this->assertConsistent();
    }

    public function test_cancelled_buying_needs_a_reason_and_can_be_resumed()
    {
        $this->schedule(null);
        $o = $this->order([[$this->a, 2]]);
        $id = $this->needId($o, $this->a);
        $this->hold([$id], 'batal')->assertSessionHasErrors('note');
        $this->hold([$id], 'batal', 'harga naik')->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('baggage_loads')->count());
        $this->hold([$id], 'batal', 'dua kali')->assertSessionHasErrors('need_ids');

        $this->actingAs($this->mesir)->post('/purchases/resume', ['need_ids' => [$id]])->assertSessionHasNoErrors();
        $this->assertSame(2000, (int) DB::table('baggage_loads')->value('weight_grams'));
        $this->buy($this->a, 2);
        $this->assertSame(OrderStatus::DalamBagasi, $o->fresh()->status);
        $this->assertConsistent();
    }

    public function test_restock_can_be_marked_empty()
    {
        $this->schedule(null);
        $this->actingAs($this->owner)->post('/purchases/restock', ['product_id' => $this->a->id, 'qty' => 3])->assertSessionHasNoErrors();
        $id = (int) DB::table('restock_needs')->value('id');
        $this->assertSame(1, DB::table('baggage_restocks')->count());
        $this->actingAs($this->mesir)->post('/purchases/hold', ['restock_ids' => [$id], 'reason' => 'kosong'])->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('baggage_restocks')->count());
        $this->assertSame(1, $this->owner->notifications()->count());
        $this->actingAs($this->mesir)->get('/purchases')->assertInertia(fn ($p) => $p->has('restocks', 0)->has('heldRestocks', 1));
    }

    public function test_moving_books_to_another_schedule_before_and_after_buying()
    {
        $s1 = $this->schedule(3, 3);
        $s2 = $this->schedule(1.2, 20);
        $o = $this->order([[$this->a, 1], [$this->b, 1]]);
        $item = fn (Product $p) => (int) DB::table('baggage_load_items')->where('product_id', $p->id)->value('id');

        $this->actingAs($this->admin)->post('/purchases/move', ['load_item_ids' => [$item($this->a)], 'target_id' => $s2])->assertForbidden();
        $this->actingAs($this->mesir)->post('/purchases/move', ['load_item_ids' => [$item($this->a), $item($this->b)], 'target_id' => $s2])->assertSessionHasErrors('target_id'); // 1,5 kg > 1,2 kg
        $this->actingAs($this->mesir)->post('/purchases/move', ['load_item_ids' => [$item($this->a)], 'target_id' => $s2])->assertSessionHasNoErrors();
        $this->assertSame([500, 1000], [(int) DB::table('baggage_loads')->where('baggage_schedule_id', $s1)->value('weight_grams'), (int) DB::table('baggage_loads')->where('baggage_schedule_id', $s2)->value('weight_grams')]);

        $this->buy($this->a, 1);
        $this->buy($this->b, 1);
        $this->assertSame(OrderStatus::DalamBagasi, $o->fresh()->status);
        $this->assertSame(2, DB::table('inbound_lines')->count());

        // Sudah dibeli: baris terima gudang ikut pindah, muatan digabung.
        $this->actingAs($this->mesir)->get('/purchases')->assertInertia(fn ($p) => $p->has('baggage', 2)->has('baggage.1.items', 1)->where('baggage.1.items.0.bought', true));
        $this->actingAs($this->mesir)->post('/purchases/move', ['load_item_ids' => [$item($this->a)], 'target_id' => $s1])->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('baggage_loads')->where('baggage_schedule_id', $s2)->count());
        $this->assertSame(1500, (int) DB::table('baggage_loads')->where('baggage_schedule_id', $s1)->value('weight_grams'));
        $this->assertSame(2, DB::table('inbound_lines')->where('baggage_schedule_id', $s1)->count());
        $this->assertConsistent();

        $this->receiveAll();
        $this->assertSame(OrderStatus::SiapPacking, $o->fresh()->status);
        $this->actingAs($this->mesir)->post('/purchases/move', ['load_item_ids' => [$item($this->a)], 'target_id' => $s2])->assertSessionHasErrors('target_id');
    }

    public function test_only_owner_deletes_with_their_password()
    {
        app(StockLedger::class)->move($this->a->id, 1, 'tambah_stok', $this->owner->id, 50000);
        $this->schedule(null);
        $o = $this->order([[$this->a, 3], [$this->b, 1]]); // Tafsir: 1 stok + 2 beli
        $this->buy($this->a, 2);

        $this->actingAs($this->admin)->delete("/orders/{$o->id}", ['password' => 'password', 'reason' => 'order dobel'])->assertForbidden();
        $this->actingAs($this->admin)->get("/orders/{$o->id}")->assertInertia(fn ($p) => $p->where('can.purge', false)->where('can.edit', true));
        $this->assertNotNull($o->fresh());

        $this->actingAs($this->owner)->delete("/orders/{$o->id}", ['password' => 'salah', 'reason' => 'order dobel'])->assertSessionHasErrors('password');
        $this->actingAs($this->owner)->delete("/orders/{$o->id}", ['password' => 'password', 'reason' => 'order dobel'])->assertSessionHasNoErrors()->assertRedirect('/orders');

        $this->assertNull(Order::withTrashed()->find($o->id));
        foreach (['order_items', 'invoices', 'purchase_needs', 'purchase_allocations', 'baggage_loads', 'baggage_load_items', 'order_status_histories', 'notifications'] as $t) {
            $this->assertSame(0, DB::table($t)->count(), $t);
        }
        $this->assertSame(1, $this->stock($this->a)); // yang dari gudang kembali
        $this->assertSame(2, (int) DB::table('purchase_arrivals')->whereNull('received_at')->sum('qty')); // yang dibeli menunggu dicentang
        $log = DB::table('audit_logs')->where('action', 'order.purge')->first();
        $this->assertStringContainsString($o->number, $log->before);
        $this->assertConsistent();

        // Nomor tidak dipakai ulang.
        $next = $this->order([[$this->b, 1]]);
        $this->assertSame((int) substr($o->number, -4) + 1, (int) substr($next->number, -4));
        $this->assertSame((int) substr($o->number, -4) + 1, (int) substr($next->invoice->number, -4));
    }

    public function test_deleting_a_finished_order_does_not_bring_stock_back()
    {
        $this->schedule(null);
        $o = $this->order([[$this->a, 1]]);
        $this->buy($this->a, 1);
        $this->receiveAll();
        DB::table('orders')->where('id', $o->id)->update(['status' => 'selesai']);
        $pid = (int) DB::table('purchases')->value('id');

        $this->actingAs($this->owner)->delete("/orders/{$o->id}", ['password' => 'password', 'reason' => 'data uji'])->assertSessionHasNoErrors();
        $this->assertSame(0, $this->stock($this->a));
        $this->assertSame(0, DB::table('purchase_arrivals')->count());
        // Catatan belanjanya terkunci, supaya koreksi tidak memunculkan stok palsu.
        $this->actingAs($this->owner)->put("/purchases/{$pid}", ['maktabah_id' => $this->toko->id, 'qty' => 5, 'price_egp' => 10000, 'rate' => 3000000, 'purchased_at' => now()->toDateString()])->assertSessionHasErrors('qty');
    }
}
