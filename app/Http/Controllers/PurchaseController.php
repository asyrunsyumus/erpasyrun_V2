<?php

namespace App\Http\Controllers;

use App\Models\Maktabah;
use App\Services\BaggageService;
use App\Services\PurchaseService;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tim Mesir hanya menerima: kitab, foto, jumlah dibutuhkan, maktabah, harga beli EGP.
 * TIDAK pernah menerima harga jual, nama pembeli, atau nilai tagihan.
 */
class PurchaseController extends Controller
{
    private function defaultRate(): int
    {
        return (int) (DB::table('settings')->where('key', 'default_rate')->value('value') ?? 0);
    }

    /** Daftar belanja dikelompokkan per maktabah utama. */
    private function shoppingList(): Collection
    {
        $rows = DB::table('purchase_needs as n')
            ->join('products as p', 'p.id', '=', 'n.product_id')
            ->leftJoin('maktabahs as m', 'm.id', '=', 'p.primary_maktabah_id')
            ->where('n.status', 'open')->whereNull('n.held_reason')
            // Kitab dari supplier Indonesia punya jalur sendiri (menu Belanja Indo), tidak ikut belanja Mesir.
            ->where(fn ($q) => $q->whereNull('m.name')->orWhere('m.name', 'not like', '(Indo)%'))
            ->groupBy('p.id', 'p.sku', 'p.title_latin', 'p.title_ar', 'p.author', 'p.photo_path', 'p.price_egp', 'p.weight_grams', 'p.primary_maktabah_id', 'm.name')
            ->orderBy('m.name')->orderBy('p.title_latin')
            ->get([
                'p.id', 'p.sku', 'p.title_latin', 'p.title_ar', 'p.author', 'p.photo_path', 'p.price_egp', 'p.weight_grams', 'p.primary_maktabah_id', 'm.name as maktabah',
                DB::raw('SUM(n.qty_needed - n.qty_fulfilled) as qty'),
                DB::raw('COUNT(DISTINCT n.order_item_id) as orders'),
                DB::raw('MIN(n.created_at) as since'),
            ]);

        $alts = DB::table('product_maktabah as pm')->join('maktabahs as m', 'm.id', '=', 'pm.maktabah_id')
            ->whereIn('pm.product_id', $rows->pluck('id'))->whereNull('m.deleted_at')
            ->get(['pm.product_id', 'm.name'])->groupBy('product_id');

        $needs = $this->needDetails(held: false);

        return $rows->map(fn ($r) => [
            'needs' => ($needs[$r->id] ?? collect())->values(),
            'product_id' => $r->id,
            'sku' => $r->sku,
            'title_latin' => $r->title_latin,
            'title_ar' => $r->title_ar,
            'author' => $r->author,
            'has_photo' => (bool) $r->photo_path,
            'price_egp' => (int) $r->price_egp,
            'weight_grams' => (int) $r->weight_grams,
            'maktabah_id' => $r->primary_maktabah_id,
            'maktabah' => $r->maktabah,
            'alternates' => ($alts[$r->id] ?? collect())->pluck('name')->values(),
            'qty' => (int) $r->qty,
            'orders' => (int) $r->orders,
            'waiting_days' => (int) now()->diffInDays($r->since, true),
        ])->groupBy(fn ($r) => $r['maktabah'] ?? '— Belum ada maktabah —')
            ->map(fn ($items, $name) => ['maktabah' => $name, 'items' => $items->values(), 'total_qty' => $items->sum('qty')])
            ->values();
    }

    /** Rincian per pesanan (nomor saja, tanpa pembeli atau harga) + jadwal bagasinya. */
    private function needDetails(bool $held): Collection
    {
        $rows = DB::table('purchase_needs as n')->join('order_items as i', 'i.id', '=', 'n.order_item_id')->join('orders as o', 'o.id', '=', 'i.order_id')
            ->join('products as p', 'p.id', '=', 'n.product_id')->leftJoin('users as u', 'u.id', '=', 'n.held_by')
            ->where('n.status', 'open')->whereNull('o.deleted_at')->whereNotIn('o.status', ['dibatalkan', 'menunggu_pembatalan'])
            ->when($held, fn ($q) => $q->whereNotNull('n.held_reason'), fn ($q) => $q->whereNull('n.held_reason'))
            ->orderBy('n.created_at')->orderBy('n.id')
            ->get(['n.id', 'n.product_id', 'i.order_id', 'o.number', DB::raw('n.qty_needed - n.qty_fulfilled as qty'), 'n.held_reason', 'n.held_note', 'n.held_at', 'u.name as held_by', 'p.title_latin', 'p.title_ar']);
        $loads = DB::table('baggage_load_items as li')->join('baggage_loads as l', 'l.id', '=', 'li.baggage_load_id')->join('baggage_schedules as s', 's.id', '=', 'l.baggage_schedule_id')
            ->whereIn('l.order_id', $rows->pluck('order_id')->unique())->where('l.reserved', true)->orderBy('s.depart_date')
            ->get(['li.id', 'li.product_id', 'l.order_id', 's.depart_date'])->groupBy(fn ($l) => $l->order_id.'-'.$l->product_id);

        return $rows->map(function ($r) use ($loads) {
            $mine = $loads[$r->order_id.'-'.$r->product_id] ?? collect();

            return [
                'id' => $r->id,
                'product_id' => $r->product_id,
                'title_latin' => $r->title_latin,
                'title_ar' => $r->title_ar,
                'number' => $r->number,
                'qty' => (int) $r->qty,
                'load_item_ids' => $mine->pluck('id')->values(),
                'schedules' => $mine->map(fn ($l) => $this->shortDate($l->depart_date))->unique()->values(),
                'reason' => $r->held_reason,
                'note' => $r->held_note,
                'by' => $r->held_by,
                'at' => $r->held_at ? $this->shortDate($r->held_at) : null,
            ];
        })->groupBy('product_id');
    }

    private function shortDate(string $date): string
    {
        return \Carbon\CarbonImmutable::parse($date)->locale('id')->translatedFormat('j M Y');
    }

    /** Isi tiap jadwal bagasi yang belum seluruhnya diterima gudang, per kitab per pesanan. */
    private function baggageContents(BaggageService $svc): Collection
    {
        $items = DB::table('baggage_load_items as li')->join('baggage_loads as l', 'l.id', '=', 'li.baggage_load_id')->join('orders as o', 'o.id', '=', 'l.order_id')
            ->join('products as p', 'p.id', '=', 'li.product_id')
            ->leftJoin('inbound_lines as inb', fn ($j) => $j->on('inb.product_id', '=', 'li.product_id')->on('inb.baggage_schedule_id', '=', 'l.baggage_schedule_id'))
            ->where(fn ($q) => $q->where('l.reserved', true)->orWhereNull('inb.received_at'))
            ->whereNull('o.deleted_at')->whereNotIn('o.status', ['dibatalkan', 'menunggu_pembatalan', 'selesai', 'siap_packing', 'belanja_indo', 'perjalanan_indo'])
            ->orderBy('p.title_latin')->orderBy('o.number')
            ->get(['li.id', 'l.baggage_schedule_id', 'li.qty', 'l.reserved', 'o.number', 'p.title_latin', 'p.title_ar', 'p.weight_grams'])->groupBy('baggage_schedule_id');
        $restocks = DB::table('baggage_restocks as b')->join('restock_needs as r', 'r.id', '=', 'b.restock_need_id')->join('products as p', 'p.id', '=', 'r.product_id')
            ->where('r.status', 'open')->orderBy('p.title_latin')
            ->get(['r.id', 'b.baggage_schedule_id', 'b.weight_grams', 'p.title_latin', 'p.title_ar', DB::raw('r.qty_needed - r.qty_fulfilled as qty')])->groupBy('baggage_schedule_id');
        $today = now()->toDateString();

        return DB::table('baggage_schedules')->where('status', 'open')
            ->where(fn ($q) => $q->where('depart_date', '>=', $today)->orWhereIn('id', $items->keys()->merge($restocks->keys())))
            ->orderBy('depart_date')->orderBy('id')->get()
            ->map(fn ($s) => [
                'id' => $s->id,
                'date' => \Carbon\CarbonImmutable::parse($s->depart_date)->locale('id')->translatedFormat('l, j F Y'),
                'upcoming' => $s->depart_date >= $today,
                'quota_grams' => $s->quota_grams,
                'used_grams' => $svc->usedGrams($s->id),
                'items' => ($items[$s->id] ?? collect())->map(fn ($i) => [
                    'key' => "b{$i->id}", 'id' => $i->id, 'restock' => false, 'title_latin' => $i->title_latin, 'title_ar' => $i->title_ar, 'qty' => (int) $i->qty,
                    'grams' => $i->qty * $i->weight_grams, 'for' => $i->number, 'bought' => ! $i->reserved,
                ])->concat(($restocks[$s->id] ?? collect())->map(fn ($r) => [
                    'key' => "r{$r->id}", 'id' => $r->id, 'restock' => true, 'title_latin' => $r->title_latin, 'title_ar' => $r->title_ar, 'qty' => (int) $r->qty,
                    'grams' => (int) $r->weight_grams, 'for' => 'Restok gudang', 'bought' => false,
                ]))->values(),
            ]);
    }

    /** Tandai kitab kosong di Mesir atau batal dibeli. Kuota bagasinya lepas otomatis; Owner & Admin diberi tahu. */
    public function hold(Request $request, PurchaseService $service): RedirectResponse
    {
        $d = $request->validate([
            'need_ids' => ['array', 'max:500', 'required_without:restock_ids'],
            'need_ids.*' => ['integer'],
            'restock_ids' => ['array', 'max:100'],
            'restock_ids.*' => ['integer'],
            'reason' => ['required', Rule::in(['kosong', 'batal'])],
            'note' => ['nullable', 'string', 'max:150', 'required_if:reason,batal'],
        ], ['need_ids.required_without' => 'Pilih minimal satu pesanan.', 'note.required_if' => 'Tulis alasan batal dibeli.']);
        $n = $service->hold($d['need_ids'] ?? [], $d['restock_ids'] ?? [], $d['reason'], $d['note'] ?? null, $request->user());
        if ($n < 1) {
            return back()->withErrors(['need_ids' => 'Tidak ada yang bisa ditandai. Mungkin sudah dibeli atau sudah ditandai orang lain; muat ulang halaman.']);
        }

        return back()->with('success', ($d['reason'] === 'kosong' ? 'Kitab ditandai kosong.' : 'Belanja kitab ini dibatalkan.').' Kuota bagasinya dilepas dan '.(empty($d['need_ids']) ? 'Owner' : 'Admin').' sudah diberi tahu.');
    }

    public function resume(Request $request, PurchaseService $service): RedirectResponse
    {
        $d = $request->validate(['need_ids' => ['array', 'max:500'], 'need_ids.*' => ['integer'], 'restock_ids' => ['array', 'max:100'], 'restock_ids.*' => ['integer']]);
        $n = $service->resume($d['need_ids'] ?? [], $d['restock_ids'] ?? [], $request->user());

        return $n > 0 ? back()->with('success', 'Kitab kembali ke daftar belanja.') : back()->withErrors(['need_ids' => 'Kitab ini sudah tidak ditahan. Muat ulang halaman.']);
    }

    /** Pindahkan kitab ke jadwal bagasi lain. */
    public function move(Request $request, BaggageService $svc): RedirectResponse
    {
        $d = $request->validate([
            'load_item_ids' => ['array', 'max:500'], 'load_item_ids.*' => ['integer'],
            'restock_ids' => ['array', 'max:100'], 'restock_ids.*' => ['integer'],
            'target_id' => ['required', 'integer'],
        ], ['target_id.required' => 'Pilih jadwal tujuan.']);
        $n = $svc->moveItems($d['load_item_ids'] ?? [], $d['restock_ids'] ?? [], (int) $d['target_id'], $request->user());

        return back()->with('success', "{$n} kitab dipindah ke jadwal bagasi lain.");
    }

    public function index(Request $request, BaggageService $baggage): Response
    {
        $isOwner = $request->user()->isOwner();

        $history = DB::table('purchases as pu')
            ->join('products as p', 'p.id', '=', 'pu.product_id')
            ->join('maktabahs as m', 'm.id', '=', 'pu.maktabah_id')
            ->join('users as u', 'u.id', '=', 'pu.user_id')
            ->when(! $isOwner, fn ($q) => $q->where('pu.user_id', $request->user()->id))
            ->orderByDesc('pu.id')->limit(100)
            ->get(['pu.*', 'p.title_latin', 'p.title_ar', 'm.name as maktabah', 'u.name as by'])
            ->map(fn ($r) => [
                'id' => $r->id,
                'product_id' => $r->product_id,
                'title_latin' => $r->title_latin,
                'title_ar' => $r->title_ar,
                'maktabah_id' => $r->maktabah_id,
                'maktabah' => $r->maktabah,
                'qty' => $r->qty,
                'price_egp' => $r->price_egp,
                'rate' => $r->rate,
                'cost_idr' => $isOwner ? $r->cost_idr : null,
                'purchased_at' => $r->purchased_at,
                'by' => $r->by,
                'corrected' => (bool) $r->corrected_at,
            ]);

        $restocks = DB::table('restock_needs as n')->join('products as p', 'p.id', '=', 'n.product_id')
            ->leftJoin('maktabahs as m', 'm.id', '=', 'p.primary_maktabah_id')
            ->where('n.status', 'open')->orderBy('n.created_at')
            ->get(['n.held_reason', 'n.held_note', 'n.id', 'n.qty_needed', 'n.qty_fulfilled', 'p.id as product_id', 'p.sku', 'p.title_latin', 'p.title_ar', 'p.author', 'p.photo_path', 'p.price_egp', 'p.weight_grams', 'p.primary_maktabah_id', 'm.name as maktabah'])
            ->map(fn ($r) => [
                'id' => $r->id,
                'product_id' => $r->product_id,
                'sku' => $r->sku,
                'title_latin' => $r->title_latin,
                'title_ar' => $r->title_ar,
                'author' => $r->author,
                'has_photo' => (bool) $r->photo_path,
                'price_egp' => (int) $r->price_egp,
                'weight_grams' => (int) $r->weight_grams,
                'maktabah_id' => $r->primary_maktabah_id,
                'maktabah' => $r->maktabah,
                'qty' => (int) $r->qty_needed - (int) $r->qty_fulfilled,
                'reason' => $r->held_reason,
                'note' => $r->held_note,
            ]);

        return Inertia::render('purchases/index', [
            'restocks' => $restocks->whereNull('reason')->values(),
            'heldRestocks' => $restocks->whereNotNull('reason')->values(),
            'held' => $this->needDetails(held: true)->flatten(1),
            'baggage' => $this->baggageContents($baggage),
            'products' => DB::table('products')->whereNull('deleted_at')->where('is_active', true)->orderBy('title_latin')->limit(1000)->get(['id', 'sku', 'title_latin', 'title_ar']),
            'groups' => $this->shoppingList(),
            'history' => $history,
            'maktabahs' => Maktabah::orderBy('name')->get(['id', 'name']),
            'defaultRate' => $this->defaultRate(),
            'isOwner' => $isOwner,
            'today' => now()->toDateString(),
        ]);
    }

    public function print(): Response
    {
        return Inertia::render('purchases/print', [
            'groups' => $this->shoppingList(),
            'printedAt' => now()->locale('id')->translatedFormat('l, j F Y H.i'),
        ]);
    }

    private function rules(): array
    {
        return [
            'maktabah_id' => ['required', 'integer', Rule::exists('maktabahs', 'id')->whereNull('deleted_at')],
            'qty' => ['required', 'integer', 'min:1', 'max:10000'],
            'price_egp' => ['required', 'integer', 'min:1', 'max:100000000'],
            'rate' => ['required', 'integer', 'min:10000', 'max:100000000'],
            'purchased_at' => ['required', 'date', 'before_or_equal:today', 'after:-60 days'],
        ];
    }

    private function messages(): array
    {
        return [
            'maktabah_id.required' => 'Pilih maktabah tempat membeli.',
            'qty.min' => 'Jumlah minimal 1.',
            'price_egp.min' => 'Isi harga EGP.',
            'rate.min' => 'Isi kurs EGP ke Rupiah.',
            'purchased_at.before_or_equal' => 'Tanggal beli tidak boleh di masa depan.',
            'purchased_at.after' => 'Tanggal beli terlalu lama. Hubungi Owner.',
        ];
    }

    public function store(Request $request, PurchaseService $service): RedirectResponse
    {
        $rules = $this->rules();
        unset($rules['rate']); // kurs tidak diisi Tim Mesir: selalu kurs baku dari pengaturan Owner
        $data = $request->validate($rules + ['product_id' => ['required', 'integer', Rule::exists('products', 'id')]], $this->messages());

        $rate = $this->defaultRate();
        if ($rate < 10000) {
            return back()->withErrors(['rate' => 'Kurs baku belum diatur. Minta Owner mengisinya di Toko & Invoice.']);
        }
        $data['rate'] = $rate;

        $r = $service->record($data, $request->user());

        $msg = "Tersimpan: {$data['qty']} buah.";
        if ($r['surplus'] > 0) {
            $msg .= " Kelebihan {$r['surplus']} buah masuk daftar terima gudang (stok bertambah setelah dicentang).";
        }
        if ($r['shortfall'] > 0) {
            $msg .= " Masih kurang {$r['shortfall']} buah — tetap di daftar, Owner sudah diberi tahu.";
        }
        if ($r['price_changed']) {
            $msg .= ' Harga di Master Produk diperbarui: EGP '.number_format($r['price_changed']['from'] / 100, 2, ',', '.').' → EGP '.number_format($r['price_changed']['to'] / 100, 2, ',', '.').'.';
        }
        if ($r['orders_ready']) {
            $msg .= ' Pesanan lengkap: '.implode(', ', $r['orders_ready']).'.';
        }

        return back()->with('success', $msg);
    }

    /** Hanya Owner (route). */
    public function update(Request $request, int $purchase, PurchaseService $service): RedirectResponse
    {
        $data = $request->validate(array_merge($this->rules(), ['purchased_at' => ['required', 'date', 'before_or_equal:today']]), $this->messages());
        $service->correct($purchase, $data, $request->user());

        return back()->with('success', 'Catatan belanja dikoreksi. Stok dan status pesanan dihitung ulang.');
    }

    /** Hanya Owner: tambah kebutuhan restok gudang (stok yang ingin diisi, tanpa pesanan). */
    public function restockStore(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'qty' => ['required', 'integer', 'min:1', 'max:100000'],
        ], ['qty.min' => 'Jumlah minimal 1.']);

        DB::table('restock_needs')->insert(['product_id' => $d['product_id'], 'qty_needed' => $d['qty'], 'qty_fulfilled' => 0, 'status' => 'open', 'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);
        Audit::log('restock.create', null, null, $d);

        // Langsung pesan kuota di jadwal bagasi terdekat yang masih muat.
        app(\App\Services\BaggageService::class)->matchWaiting($request->user());
        $booked = DB::table('baggage_restocks as b')->join('restock_needs as r', 'r.id', '=', 'b.restock_need_id')->where('r.product_id', $d['product_id'])->orderByDesc('b.id')->exists();

        return back()->with('success', 'Restok ditambahkan ke daftar belanja Tim Mesir.'.($booked ? ' Kuota bagasi sudah dipesan.' : ' Belum ada jadwal bagasi yang muat; akan dipasang otomatis saat jadwal dibuat.'));
    }

    /** Hanya Owner: batalkan restok yang belum dibelanjakan sama sekali. */
    public function restockCancel(int $restock): RedirectResponse
    {
        $n = DB::table('restock_needs')->where('id', $restock)->first();
        abort_unless($n, 404);
        if ($n->qty_fulfilled > 0) {
            return back()->withErrors(['restock' => 'Restok ini sudah mulai dibelanjakan, tidak bisa dibatalkan.']);
        }
        DB::table('restock_needs')->where('id', $restock)->update(['status' => 'cancelled', 'updated_at' => now()]);
        app(\App\Services\BaggageService::class)->releaseRestock($restock, request()->user());
        Audit::log('restock.cancel', null, (array) $n);

        return back()->with('success', 'Restok dibatalkan.');
    }

    /** Hanya Owner: kurs default yang otomatis terisi di form Tim Mesir. */
    public function setRate(Request $request): RedirectResponse
    {
        $data = $request->validate(['rate' => ['required', 'integer', 'min:10000', 'max:100000000']]);
        $old = $this->defaultRate();
        DB::table('settings')->updateOrInsert(['key' => 'default_rate'], ['value' => (string) $data['rate'], 'updated_at' => now(), 'created_at' => now()]);
        Audit::log('settings.default_rate', null, ['rate' => $old], ['rate' => $data['rate']]);

        return back()->with('success', 'Kurs default diperbarui.');
    }
}
