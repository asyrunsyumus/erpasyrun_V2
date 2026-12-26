<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Services\OrderEditService;
use App\Services\OrderService;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrderController extends Controller
{
    public function index(Request $request): Response
    {
        $q = trim((string) $request->query('q', ''));
        $status = $request->query('status');
        $payment = $request->query('payment');

        $items = Order::query()
            ->with(['customer:id,name,type', 'label:id,order_id'])
            ->withSum('items', 'qty')
            ->withCount(['items as held_count' => fn ($i) => $i->whereHas('need', fn ($n) => $n->where('status', 'open')->whereNotNull('held_reason'))])
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('number', 'like', "%{$q}%")
                ->orWhereHas('customer', fn ($c) => $c->withTrashed()->where('name', 'like', "%{$q}%"))))
            ->when($status && OrderStatus::tryFrom($status), fn ($w) => $w->where('status', $status))
            ->when($status === 'aktif', fn ($w) => $w->whereNotIn('status', ['selesai', 'dibatalkan']))
            ->when($payment === 'belum', fn ($w) => $w->where('payment_status', '!=', 'paid')->where('status', '!=', 'dibatalkan'))
            ->when($payment === 'kosong', fn ($w) => $w->whereNotIn('status', ['selesai', 'dibatalkan', 'menunggu_pembatalan'])->whereHas('items.need', fn ($n) => $n->where('status', 'open')->whereNotNull('held_reason')))
            ->when($payment === 'tanpa_resi', fn ($w) => $w->whereNotIn('status', ['selesai', 'dibatalkan'])->whereDoesntHave('label'))
            ->latest('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (Order $o) => [
                'id' => $o->id,
                'number' => $o->number,
                'customer' => $o->customer?->name,
                'customer_type' => $o->customer?->type,
                'channel' => $o->channel,
                'payment_status' => $o->payment_status,
                'status' => $o->status->value,
                'status_label' => $o->status->label(),
                'total' => $o->total,
                'qty' => (int) $o->items_sum_qty,
                'has_label' => (bool) $o->label,
                'held' => $o->held_count > 0 && ! in_array($o->status, [OrderStatus::Selesai, OrderStatus::Dibatalkan, OrderStatus::MenungguPembatalan], true),
                'created_at' => $o->created_at->locale('id')->translatedFormat('j M Y'),
            ]);

        return Inertia::render('orders/index', [
            'items' => $items,
            'filters' => ['q' => $q, 'status' => $status ?? 'aktif', 'payment' => $payment],
            'statuses' => array_map(fn (OrderStatus $s) => ['value' => $s->value, 'label' => $s->label()], OrderStatus::cases()),
        ]);
    }

    public function create(): Response
    {
        $shipping = app(\App\Services\ShippingService::class);

        return Inertia::render('orders/create', ['shipping_enabled' => $shipping->enabled(), 'shipping_provider' => $shipping->driver()->label()]);
    }

    /** Form yang sama dengan Order baru, terisi isi order yang sekarang. */
    public function edit(Order $order): Response|RedirectResponse
    {
        if (! OrderEditService::editable($order->status)) {
            return redirect()->route('orders.show', $order)->withErrors(['order' => 'Pesanan ini sudah selesai atau sedang/sudah dibatalkan, jadi tidak bisa diubah.']);
        }
        $order->load(['customer', 'items.product.stock', 'items.need']);
        $shipping = app(\App\Services\ShippingService::class);

        return Inertia::render('orders/create', [
            'shipping_enabled' => $shipping->enabled(),
            'shipping_provider' => $shipping->driver()->label(),
            'order' => [
                'id' => $order->id,
                'number' => $order->number,
                'paid' => $order->payment_status === 'paid',
                'booked' => $shipping->activeShipment($order) !== null,
                'channel' => $order->channel,
                'customer' => $order->customer->only('id', 'code', 'name', 'type', 'city', 'phone'),
                'shipping_fee' => $order->shipping_fee,
                'discount' => $order->discount,
                'total' => $order->total,
                'notes' => $order->notes,
                'courier' => $order->courier_label,
                'lines' => $order->items->map(fn ($i) => [
                    'id' => $i->product_id,
                    'sku' => $i->product->sku,
                    'title_latin' => $i->product->title_latin,
                    'title_ar' => $i->product->title_ar,
                    'has_photo' => (bool) $i->product->photo_path,
                    'weight_grams' => $i->product->weight_grams,
                    'price' => $i->unit_price,
                    'stock' => max(0, (int) ($i->product->stock?->qty ?? 0)),
                    'qty' => $i->qty,
                    'held' => $i->need?->status === 'open' ? $i->need->held_reason : null,
                ]),
            ],
        ]);
    }

    public function update(Request $request, Order $order, OrderEditService $svc): RedirectResponse
    {
        $data = $request->validate($this->rules() + [
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')->where(fn ($q) => $q->whereNull('deleted_at')->orWhere('id', $order->customer_id))],
        ], $this->messages());

        $old = (int) $order->total;
        $new = $svc->update($order, [...$data, 'shipping_fee' => $data['shipping_fee'] ?? 0, 'discount' => $data['discount'] ?? 0], $request->user());
        $diff = (int) $new->total - $old;
        $msg = "Order {$order->number} diperbarui.";
        if ($diff !== 0 && $new->payment_status === 'paid') {
            $rp = 'Rp '.number_format(abs($diff), 0, ',', '.');
            $msg .= $diff > 0 ? " Order ini sudah lunas: tagih kekurangan {$rp} ke pembeli." : " Order ini sudah lunas: kembalikan kelebihan {$rp} ke pembeli.";
        }

        return redirect()->route('orders.show', $order)->with('success', $msg);
    }

    /** Hanya Owner (route), wajib ketik ulang password sendiri. */
    public function destroy(Request $request, Order $order, OrderEditService $svc): RedirectResponse
    {
        $d = $request->validate([
            'password' => ['required', 'current_password'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], ['password.required' => 'Isi password Anda.', 'password.current_password' => 'Password Anda salah.', 'reason.required' => 'Tulis alasan menghapus.', 'reason.min' => 'Alasan terlalu singkat.']);
        $svc->purge($order, $d['reason'], $request->user());

        return redirect()->route('orders.index')->with('success', "Order {$order->number} dihapus permanen. Salinan ringkasnya ada di Log Aktivitas.");
    }

    /** Pencarian customer untuk form order. */
    public function lookupCustomers(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        return response()->json(Customer::query()
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('name', 'like', "%{$q}%")->orWhere('phone', 'like', "%{$q}%")->orWhere('code', $q)))
            ->orderBy('name')->limit(1000)
            ->get(['id', 'code', 'name', 'type', 'city', 'phone']));
    }

    /** Pencarian kitab: harga sesuai tipe pembeli + stok gudang. Harga beli tidak pernah dikirim. */
    public function lookupProducts(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $type = $request->query('type') === 'reseller' ? 'reseller' : 'reguler';

        return response()->json(Product::query()
            ->where('is_active', true)
            ->with('stock')
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('title_latin', 'like', "%{$q}%")->orWhere('title_ar', 'like', "%{$q}%")->orWhere('sku', $q)))
            ->orderBy('title_latin')->limit(1000)
            ->get()
            // Urut abjad menurut judul, tanpa kode awal dalam kurung seperti (HC) atau (MDB ST).
            ->sortBy(fn (Product $p) => mb_strtolower(trim((string) preg_replace('/^\s*\([^)]*\)\s*/u', '', $p->title_latin))), SORT_NATURAL)->values()
            ->map(fn (Product $p) => [
                'id' => $p->id,
                'sku' => $p->sku,
                'title_latin' => $p->title_latin,
                'title_ar' => $p->title_ar,
                'has_photo' => (bool) $p->photo_path,
                'weight_grams' => $p->weight_grams,
                'price' => $p->priceFor($type),
                'stock' => max(0, (int) ($p->stock?->qty ?? 0)),
            ]));
    }

    /** Tambah pembeli baru langsung dari form order (JSON). */
    public function quickCustomer(Request $request): JsonResponse
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', Rule::in(['reguler', 'reseller'])],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:1000'],
            'city' => ['nullable', 'string', 'max:120'],
            'kelurahan' => ['nullable', 'string', 'max:120'],
            'kecamatan' => ['nullable', 'string', 'max:120'],
            'kode_pos' => ['nullable', 'string', 'max:10'],
        ], ['name.required' => 'Isi nama pembeli.']);
        $c = Customer::create($d);
        \App\Support\Audit::log('customer.quick_create', $c, null, ['name' => $c->name]);

        return response()->json($c->only('id', 'code', 'name', 'type', 'city', 'phone'), 201);
    }

    /** Tambah kitab baru langsung dari form order (JSON). Admin dan Owner boleh mengisi harga jual. */
    public function quickProduct(Request $request): JsonResponse
    {
        $d = $request->validate([
            'title_latin' => ['required', 'string', 'max:255'],
            'title_ar' => ['nullable', 'string', 'max:255'],
            'weight_grams' => ['nullable', 'integer', 'min:1', 'max:50000'],
            'price_regular' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'price_reseller' => ['nullable', 'integer', 'min:1', 'max:1000000000'],
        ], ['title_latin.required' => 'Isi judul kitab.', 'price_regular.required' => 'Isi harga reguler.']);
        $d['price_reseller'] = $d['price_reseller'] ?? 0; // kosong = reseller memakai harga reguler
        $p = Product::create($d + ['price_egp' => 0, 'is_active' => true]);
        \App\Support\Audit::log('product.quick_create', $p, null, ['sku' => $p->sku, 'title' => $p->title_latin]);

        return response()->json(['id' => $p->id, 'sku' => $p->sku], 201);
    }

    /** Aturan isian yang sama untuk order baru dan ubah order. */
    private function rules(): array
    {
        return [
            'shipping_fee' => ['nullable', 'integer', 'min:0'],
            // Ekspedisi yang dipilih dari cek ongkir; dipakai Tim Gudang saat booking resi.
            'courier_company' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9_.:\-]+$/', 'required_with:courier_type'],
            'courier_type' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9_.:\-]+$/', 'required_with:courier_company'],
            'courier_label' => ['nullable', 'string', 'max:150'],
            'discount' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:10000'],
            // Untuk kitab yang beratnya belum ada di master: diisi di form order, lalu disimpan ke master.
            'items.*.weight_grams' => ['nullable', 'integer', 'min:1', 'max:50000'],
            // Harga jual boleh diubah saat input order; harga terbaru tersimpan ke master produk.
            'items.*.unit_price' => ['nullable', 'integer', 'min:1', 'max:1000000000'],
        ];
    }

    private function messages(): array
    {
        return [
            'customer_id.required' => 'Pilih pembeli dulu.',
            'items.required' => 'Tambahkan minimal satu kitab.',
        ];
    }

    public function store(Request $request, OrderService $orders): RedirectResponse
    {
        $data = $request->validate($this->rules() + [
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')->whereNull('deleted_at')],
            'channel' => ['required', Rule::in(['whatsapp', 'shopee'])],
            // Form tidak lagi memilih pembayaran: WhatsApp selalu "belum bayar" sampai dikonfirmasi lunas.
            'payment_status' => ['nullable', Rule::in(['unpaid', 'trusted', 'paid'])],
        ], $this->messages());

        $order = $orders->create([
            ...$data,
            'payment_status' => $data['channel'] === 'shopee' ? 'paid' : ($data['payment_status'] ?? 'unpaid'),
            'shipping_fee' => $data['shipping_fee'] ?? 0,
            'discount' => $data['discount'] ?? 0,
        ], $request->user());

        return redirect()->route('orders.show', $order)->with('success', "Order {$order->number} tersimpan.");
    }

    public function show(Request $request, Order $order): Response
    {
        $order->load(['customer', 'creator:id,name', 'items.product', 'items.need', 'invoice', 'label.uploader:id,name', 'histories.user:id,name']);
        $isOwner = $request->user()->isOwner();

        $steps = [];
        $current = $order->status;
        $hasIndo = $order->items->sum('qty_indo') > 0;
        $indoOnly = $hasIndo && $order->items->sum('qty_to_buy') === 0;
        $stepList = OrderStatus::steps(! $indoOnly, $hasIndo);
        $order_ = array_map(fn ($s) => $s->value, $stepList);
        $pos = array_search($current->value, $order_, true);
        foreach ($stepList as $i => $s) {
            // Jalan pintas: pesanan dari gudang semua tidak melewati tahap Mesir & bagasi.
            $skipped = $pos !== false && $i < $pos && $order->items->sum('qty_to_buy') === 0 && ! $indoOnly && in_array($s, [OrderStatus::BelanjaMesir, OrderStatus::MenungguBagasi, OrderStatus::DalamBagasi], true);
            $steps[] = ['key' => $s->value, 'label' => $s->label(), 'state' => $pos === false ? 'todo' : ($i < $pos ? ($skipped ? 'skipped' : 'done') : ($i === $pos ? 'now' : 'todo'))];
        }

        $cost = null;
        if ($isOwner && $order->items->every(fn ($i) => $i->unit_cost !== null)) {
            $cogs = $order->items->sum(fn ($i) => $i->qty * $i->unit_cost);
            $net = $order->subtotal - $order->discount;
            $cost = ['cogs' => $cogs, 'profit' => $net - $cogs, 'margin' => $net > 0 ? round(($net - $cogs) / $net * 100) : 0];
        }

        $shipping = app(\App\Services\ShippingService::class);
        $shipment = $shipping->latestShipment($order);
        $active = $shipment && ! in_array($shipment->status, \App\Services\ShippingService::CANCELED, true);
        $driver = $shipping->driver($shipment?->provider);

        return Inertia::render('orders/show', [
            'shipment' => $shipment ? [
                'provider' => $driver->label(),
                'courier' => strtoupper($shipment->courier_company),
                'service' => $shipment->service_name,
                'price' => $shipment->price,
                'waybill_id' => $shipment->waybill_id,
                'status' => $shipment->status,
                'is_test' => $shipment->is_test,
                'active' => $active,
                'can_cancel' => $active && $driver->supportsCancel(),
                // Everpro dibatalkan di webnya; ERP hanya mencatat setelahnya.
                // Pesanan sudah batal tetapi order Everpro-nya masih hidup: harus dibatalkan di web Everpro.
                'cancel_pending' => $active && ! $driver->supportsCancel() && $current === OrderStatus::Dibatalkan,
                'can_mark_cancelled' => $active && ! $driver->supportsCancel() && ! in_array($current, [OrderStatus::Selesai], true),
                'can_refresh' => $active && $driver->key() === 'everpro' && ! in_array($current, [OrderStatus::Selesai], true),
                'type' => $shipment->shipment_type,
                'pickup_at' => $shipment->pickup_label,
            ] : null,
            'shipping_can' => [
                'enabled' => $shipping->enabled(),
                'provider' => $shipping->driver()->label(),
                'quote' => $shipping->canQuote($order),
                'book' => $shipping->canBook($order),
            ],
            'order' => [
                'id' => $order->id,
                'number' => $order->number,
                'channel' => $order->channel,
                'payment_status' => $order->payment_status,
                'status' => $current->value,
                'status_label' => $current->label(),
                'waiting_for' => $current->waitingFor(),
                'subtotal' => $order->subtotal,
                'discount' => $order->discount,
                'shipping_fee' => $order->shipping_fee,
                'total' => $order->total,
                'notes' => $order->notes,
                'paid_at' => $order->paid_at?->locale('id')->translatedFormat('j F Y'),
                'created_at' => $order->created_at->locale('id')->translatedFormat('j F Y'),
                'created_by' => $order->creator?->name,
                'customer' => $order->customer->only('id', 'code', 'name', 'type', 'phone', 'address', 'city'),
                'invoice' => $order->invoice?->only('number'),
                'courier' => $order->courier_label,
                'label' => $order->label ? ['name' => $order->label->original_name, 'is_pdf' => str_ends_with(strtolower($order->label->file_path), '.pdf'), 'by' => $order->label->uploader?->name, 'at' => $order->label->created_at->locale('id')->translatedFormat('j M Y'), 'downloaded' => $order->label->downloaded_at?->setTimezone('Asia/Jakarta')->locale('id')->translatedFormat('j M, H.i')] : null,
                'items' => $order->items->map(fn ($i) => [
                    'id' => $i->id,
                    'title_latin' => $i->product->title_latin,
                    'title_ar' => $i->product->title_ar,
                    'product_id' => $i->product_id,
                    'has_photo' => (bool) $i->product->photo_path,
                    'weight_grams' => $i->product->weight_grams,
                    'qty' => $i->qty,
                    'unit_price' => $i->unit_price,
                    'line_total' => $i->line_total,
                    'qty_from_stock' => $i->qty_from_stock,
                    'qty_to_buy' => $i->qty_to_buy,
                    'held' => $i->need?->status === 'open' && $i->need->held_reason ? ['reason' => $i->need->held_reason, 'note' => $i->need->held_note, 'qty' => $i->need->qty_needed - $i->need->qty_fulfilled] : null,
                ]),
                'histories' => $order->histories->map(fn ($h) => [
                    'at' => $h->created_at->locale('id')->translatedFormat('j M, H.i'),
                    'note' => $h->note ?: OrderStatus::from($h->to_status)->label(),
                    'by' => $h->user?->name,
                ]),
            ],
            'steps' => $steps,
            'cost' => $cost,
            'can' => [
                'mark_paid' => $order->payment_status !== 'paid' && ! in_array($current, [OrderStatus::Dibatalkan, OrderStatus::MenungguPembatalan], true),
                'upload_label' => ! in_array($current, [OrderStatus::Selesai, OrderStatus::Dibatalkan], true),
                'edit' => OrderEditService::editable($current),
                'purge' => $isOwner,
                'cancel' => ! in_array($current, [OrderStatus::Selesai, OrderStatus::Dibatalkan, OrderStatus::MenungguPembatalan], true),
            ],
        ]);
    }

    public function markPaid(Request $request, Order $order, OrderService $orders): RedirectResponse
    {
        $data = $request->validate(['paid_at' => ['required', 'date', 'before_or_equal:today']], ['paid_at.before_or_equal' => 'Tanggal bayar tidak boleh di masa depan.']);
        $orders->markPaid($order, $data['paid_at'], $request->user());

        return back()->with('success', 'Pesanan ditandai lunas.');
    }

    public function uploadLabel(Request $request, Order $order): RedirectResponse
    {
        abort_if(in_array($order->status, [OrderStatus::Selesai, OrderStatus::Dibatalkan], true), 409);
        $request->validate(['file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120']], ['file.mimes' => 'Resi harus PDF atau gambar (JPG/PNG).']);

        $file = $request->file('file');
        $path = $file->store('shipping-labels', 'local');

        DB::table('shipping_labels')->insert([
            'order_id' => $order->id,
            'file_path' => $path,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 200),
            'uploaded_by' => $request->user()->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Audit::log('order.label_upload', $order);

        return back()->with('success', 'Resi diunggah. Tim Gudang bisa langsung mencetaknya.');
    }

    /** Resi bisa dibuka Owner, Admin, dan Gudang (untuk dicetak). */
    public function label(Order $order): StreamedResponse
    {
        $label = $order->label;
        abort_unless($label && Storage::disk('local')->exists($label->file_path), 404);

        return Storage::disk('local')->response($label->file_path, $label->original_name, ['Cache-Control' => 'private, no-store']);
    }

    public function invoice(Order $order): Response
    {
        abort_unless($order->invoice, 404);
        $order->load(['customer', 'items.product', 'invoice']);

        return Inertia::render('orders/invoice', [
            'shop' => [
                'name' => 'Maktabah Asyrun Syumus',
                'bank' => DB::table('settings')->where('key', 'invoice_bank')->value('value'),
                'note' => DB::table('settings')->where('key', 'invoice_note')->value('value'),
                'phone' => DB::table('settings')->where('key', 'shop_phone')->value('value'),
            ],
            'invoice' => [
                'number' => $order->invoice->number,
                'issued_at' => $order->invoice->issued_at->locale('id')->translatedFormat('j F Y'),
                'order_number' => $order->number,
                'paid' => $order->payment_status === 'paid',
                'paid_at' => $order->paid_at?->locale('id')->translatedFormat('j F Y'),
                'customer' => $order->customer->only('name', 'phone', 'address', 'city'),
                'items' => $order->items->map(fn ($i) => ['title' => $i->product->title_latin, 'title_ar' => $i->product->title_ar, 'qty' => $i->qty, 'price' => $i->unit_price, 'total' => $i->line_total]),
                'subtotal' => $order->subtotal,
                'discount' => $order->discount,
                'shipping_fee' => $order->shipping_fee,
                'total' => $order->total,
            ],
        ]);
    }
}
