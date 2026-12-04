<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Shipment;
use App\Services\BiteshipException;
use App\Services\ShippingService;
use App\Services\WarehouseService;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Hanya Tim Gudang (route). Tidak ada harga beli, HPP, atau data hutang di sini. */
class WarehouseController extends Controller
{
    public function index(): Response
    {
        $inbound = DB::table('inbound_lines as l')
            ->join('products as p', 'p.id', '=', 'l.product_id')
            ->join('baggage_schedules as s', 's.id', '=', 'l.baggage_schedule_id')
            ->leftJoin('maktabahs as m', 'm.id', '=', 'p.primary_maktabah_id')
            ->whereNull('l.received_at')
            ->orderBy('s.depart_date')->orderBy('p.title_latin')
            ->get(['l.id', 'l.qty', 'p.id as product_id', 'p.title_latin', 'p.title_ar', 'p.photo_path', 'm.name as maktabah', 's.id as schedule_id', 's.depart_date', 's.carrier_contact'])
            ->map(fn ($r) => [
                'id' => $r->id,
                'schedule_id' => $r->schedule_id,
                'qty' => $r->qty,
                'product_id' => $r->product_id,
                'title_latin' => $r->title_latin,
                'title_ar' => $r->title_ar,
                'has_photo' => (bool) $r->photo_path,
                'maktabah' => $r->maktabah,
                'schedule' => CarbonImmutable::parse($r->depart_date)->locale('id')->translatedFormat('j F Y'),
                'carrier' => $r->carrier_contact,
            ]);

        // Belanja restok & kelebihan yang belum dicentang (tanpa menunggu jadwal bagasi).
        $arrivals = DB::table('purchase_arrivals as a')->join('products as p', 'p.id', '=', 'a.product_id')
            ->leftJoin('baggage_schedules as s', 's.id', '=', 'a.baggage_schedule_id')
            ->whereNull('a.received_at')->orderBy('a.id')
            ->get(['a.id', 'a.qty', 'a.source', 'p.id as product_id', 'p.title_latin', 'p.title_ar', 'p.photo_path', 's.depart_date'])
            ->map(fn ($r) => [
                'id' => $r->id,
                'qty' => $r->qty,
                'product_id' => $r->product_id,
                'title_latin' => $r->title_latin,
                'title_ar' => $r->title_ar,
                'has_photo' => (bool) $r->photo_path,
                'source' => $r->source === 'restok' ? 'Restok gudang' : 'Kelebihan belanja',
                'schedule' => $r->depart_date ? CarbonImmutable::parse($r->depart_date)->locale('id')->translatedFormat('j F Y') : null,
            ]);

        $orders = DB::table('orders as o')->join('customers as c', 'c.id', '=', 'o.customer_id')
            ->where('o.status', OrderStatus::SiapPacking->value)->whereNull('o.deleted_at')
            ->orderBy('c.name')->orderBy('o.status_changed_at')
            ->get(['o.id', 'o.number', 'o.channel', 'o.payment_status', 'o.courier_company', 'o.courier_type', 'o.courier_label', 'c.id as customer_id', 'c.name as customer', 'c.city', 'o.status_changed_at']);
        $ship = app(ShippingService::class);
        $shipments = Shipment::whereIn('order_id', $orders->pluck('id'))->whereNotIn('status', ShippingService::CANCELED)->latest('id')->get()->unique('order_id')->keyBy('order_id');

        $items = DB::table('order_items as i')->join('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('packing_checks as k', 'k.order_item_id', '=', 'i.id')
            ->whereIn('i.order_id', $orders->pluck('id'))
            ->get(['i.id', 'i.order_id', 'i.qty', 'p.id as product_id', 'p.title_latin', 'p.title_ar', 'p.photo_path', 'k.id as checked'])
            ->groupBy('order_id');
        $labels = DB::table('shipping_labels')->whereIn('order_id', $orders->pluck('id'))->pluck('order_id')->flip();

        $groups = $orders->groupBy('customer_id')->map(fn ($os) => [
            'customer' => $os->first()->customer,
            'city' => $os->first()->city,
            'orders' => $os->map(fn ($o) => [
                'id' => $o->id,
                'number' => $o->number,
                'channel' => $o->channel,
                'has_label' => isset($labels[$o->id]),
                'paid' => $o->payment_status === 'paid',
                'courier' => $o->courier_label,
                'has_courier' => (bool) ($o->courier_company && $o->courier_type),
                'shipment' => isset($shipments[$o->id]) ? [
                    'courier' => strtoupper($shipments[$o->id]->courier_company),
                    'service' => $shipments[$o->id]->service_name,
                    'waybill_id' => $shipments[$o->id]->waybill_id,
                    'type' => $shipments[$o->id]->shipment_type,
                    'pickup_at' => $shipments[$o->id]->pickup_at?->locale('id')->translatedFormat('j M Y, H.i'),
                    'is_test' => $shipments[$o->id]->is_test,
                    'can_refresh' => $ship->driver($shipments[$o->id]->provider)->key() === 'everpro',
                ] : null,
                'items' => ($items[$o->id] ?? collect())->map(fn ($i) => [
                    'id' => $i->id,
                    'qty' => $i->qty,
                    'product_id' => $i->product_id,
                    'title_latin' => $i->title_latin,
                    'title_ar' => $i->title_ar,
                    'has_photo' => (bool) $i->photo_path,
                    'checked' => (bool) $i->checked,
                ])->values(),
            ])->values(),
        ])->values();

        return Inertia::render('warehouse/index', [
            'inbound' => $inbound,
            'arrivals' => $arrivals->values(),
            'groups' => $groups,
            'packCount' => $orders->count(),
        ]);
    }

    public function receive(Request $request, int $line, WarehouseService $svc): RedirectResponse
    {
        $ready = $svc->receive($line, $request->user());

        return back()->with('success', 'Barang dikonfirmasi diterima.'.($ready ? ' Siap dipacking: '.implode(', ', $ready).'. Silakan booking kurirnya di tab Siap packing.' : ''));
    }

    public function receiveArrival(Request $request, int $arrival, WarehouseService $svc): RedirectResponse
    {
        $svc->receiveArrival($arrival, $request->user());

        return back()->with('success', 'Dicentang. Stok bertambah.');
    }

    public function receiveArrivalsAll(Request $request, WarehouseService $svc): RedirectResponse
    {
        $n = $svc->receiveAllArrivals($request->user());

        return back()->with('success', $n ? "{$n} barang dicentang, stok bertambah." : 'Tidak ada barang yang menunggu.');
    }

    /** Tandai semua kitab di satu jadwal bagasi sebagai diterima (checklist "centang semua"). */
    public function receiveAll(Request $request, int $schedule, WarehouseService $svc): RedirectResponse
    {
        $n = $svc->receiveSchedule($schedule, $request->user());

        return back()->with('success', $n ? "{$n} judul ditandai diterima." : 'Semua kitab di jadwal ini sudah dikonfirmasi.');
    }

    public function check(Request $request, int $item, WarehouseService $svc): RedirectResponse
    {
        $svc->toggleCheck($item, $request->boolean('checked'), $request->user());

        return back();
    }

    /**
     * Booking kurir oleh Tim Gudang: ekspedisi dari order, serah Drop atau Pickup. Resi masuk otomatis ke order.
     * Saldo prabayar Everpro dipotong oleh Everpro saat order dibuat; saldo yang kurang ditolak dengan pesan jelas.
     */
    public function book(Request $request, Order $order, ShippingService $shipping): RedirectResponse
    {
        $data = $request->validate([
            'mode' => ['required', Rule::in(['drop', 'pickup'])],
            'pickup_date' => ['required_if:mode,pickup', 'nullable', 'date_format:Y-m-d', 'after_or_equal:today', 'before_or_equal:'.now()->addDays(7)->toDateString()],
            'pickup_time' => ['required_if:mode,pickup', 'nullable', 'date_format:H:i'],
            'courier_company' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9_.:\-]+$/', 'required_with:courier_type'],
            'courier_type' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9_.:\-]+$/', 'required_with:courier_company'],
        ], ['pickup_date.required_if' => 'Pilih tanggal jemput.', 'pickup_time.required_if' => 'Pilih jam jemput.', 'pickup_date.after_or_equal' => 'Tanggal jemput tidak boleh kemarin.', 'pickup_date.before_or_equal' => 'Jadwal jemput maksimal 7 hari ke depan.']);

        $pickupAt = $data['mode'] === 'pickup' ? CarbonImmutable::createFromFormat('Y-m-d H:i', $data['pickup_date'].' '.$data['pickup_time']) : null;
        if ($pickupAt && $pickupAt->isPast()) {
            return back()->withErrors(['shipping' => 'Jam jemput sudah lewat. Pilih jam yang masih ke depan.']);
        }
        $courier = ! empty($data['courier_company']) ? ['company' => $data['courier_company'], 'type' => $data['courier_type']] : null;

        try {
            $s = $shipping->bookForWarehouse($order, $data['mode'], $pickupAt, $courier, $request->user());
        } catch (BiteshipException $e) {
            return back()->withErrors(['shipping' => $e->getMessage()]);
        }
        // Pilihan baru dari Gudang menjadi pilihan order supaya booking ulang memakai ekspedisi yang sama.
        if ($courier && ! $order->courier_type) {
            $order->update(['courier_company' => $courier['company'], 'courier_type' => $courier['type'], 'courier_label' => $s->service_name]);
        }

        return back()->with('success', 'Kurir dibooking.'
            .($s->waybill_id ? " Nomor resi: {$s->waybill_id}; resi otomatis masuk ke order." : ' Nomor resi belum tersedia'.($shipping->notice ? " ({$shipping->notice})" : '').'; tekan "Ambil resi" beberapa saat lagi.')
            .($s->is_test ? ' (mode uji coba)' : ''));
    }

    public function finish(Request $request, int $order, WarehouseService $svc): RedirectResponse
    {
        $svc->finish($order, $request->user());

        return back()->with('success', 'Pesanan selesai dipacking.');
    }
}
