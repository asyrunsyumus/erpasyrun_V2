<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Daftar resi untuk diunduh sekaligus (satu PDF, halaman 15 × 10 cm). Owner, Admin, dan Tim Gudang. */
class LabelController extends Controller
{
    public function index(Request $request): Response
    {
        $canSend = $request->user()->isOwner() || $request->user()->hasRole(\App\Enums\Role::Admin);
        $allowed = $canSend ? ['siap', 'hari', 'minggu', 'kirim'] : ['siap', 'hari', 'minggu'];
        $scope = in_array($request->query('scope'), $allowed, true) ? $request->query('scope') : 'siap';

        $rows = DB::table('shipping_labels as l')
            ->join('orders as o', 'o.id', '=', 'l.order_id')
            ->join('customers as c', 'c.id', '=', 'o.customer_id')
            ->leftJoin('shipments as s', fn ($j) => $j->on('s.order_id', '=', 'o.id')->whereRaw('s.id = (select max(id) from shipments where order_id = o.id)'))
            ->whereNull('o.deleted_at')
            ->whereNotIn('o.status', [OrderStatus::Dibatalkan->value])
            ->when($scope === 'siap', fn ($q) => $q->where('o.status', OrderStatus::SiapPacking->value))
            ->when($scope === 'hari', fn ($q) => $q->where('l.updated_at', '>=', now()->startOfDay()))
            ->when($scope === 'minggu', fn ($q) => $q->where('l.updated_at', '>=', now()->subDays(7)->startOfDay()))
            ->when($scope === 'kirim', fn ($q) => $q->whereNull('l.sent_at')->whereNotNull('s.waybill_id')->where('l.updated_at', '>=', now()->subDays(14)))
            ->orderByDesc('l.updated_at')->limit(300)
            ->get(['o.id', 'o.number', 'c.name as customer', 'c.phone', 'o.status', 'l.file_path', 'l.updated_at', 'l.downloaded_at', 'l.sent_at', 's.courier_company', 's.service_name', 's.waybill_id']);

        return Inertia::render('labels/index', [
            'scope' => $scope,
            'canSend' => $canSend,
            'waiting' => app(\App\Services\ShippingService::class)->waitingForWaybill()->count(),
            'labels' => $rows->map(fn ($r) => [
                'id' => $r->id,
                'number' => $r->number,
                'customer' => $r->customer,
                'status' => OrderStatus::from($r->status)->label(),
                'courier' => $r->courier_company ? strtoupper($r->courier_company) : null,
                'waybill_id' => $r->waybill_id,
                'service' => $r->service_name,
                // Nomor WhatsApp hanya untuk Owner/Admin (yang menghubungi customer).
                'phone' => $canSend ? $r->phone : null,
                'sent' => $r->sent_at ? \Carbon\Carbon::parse($r->sent_at, config('app.timezone'))->setTimezone('Asia/Jakarta')->locale('id')->translatedFormat('j M, H.i') : null,
                'is_pdf' => str_ends_with(strtolower($r->file_path), '.pdf'),
                'at' => \Carbon\Carbon::parse($r->updated_at)->locale('id')->translatedFormat('j M, H.i'),
                'downloaded' => $r->downloaded_at ? \Carbon\Carbon::parse($r->downloaded_at, config('app.timezone'))->setTimezone('Asia/Jakarta')->locale('id')->translatedFormat('j M, H.i') : null,
            ])->values(),
        ]);
    }

    /**
     * Cek otomatis resi Everpro yang sudah dibayar (dipanggil berkala oleh halaman yang terbuka).
     * Mengembalikan berapa yang baru mendapat resi dan berapa yang masih menunggu.
     */
    public function sync(Request $request, \App\Services\ShippingService $shipping): \Illuminate\Http\JsonResponse
    {
        $got = $shipping->syncWaybills($request->user());

        return response()->json(['got' => $got, 'waiting' => $shipping->waitingForWaybill()->count()]);
    }

    /** Tandai resi yang sudah dikirim ke customer (Owner/Admin). */
    public function sent(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isOwner() || $request->user()->hasRole(\App\Enums\Role::Admin), 403);
        $data = $request->validate(['order_ids' => ['required', 'array', 'min:1', 'max:300'], 'order_ids.*' => ['integer']]);
        DB::table('shipping_labels')->whereIn('order_id', $data['order_ids'])->update(['sent_at' => now(), 'sent_by' => $request->user()->id]);
        Audit::log('label.sent', null, null, ['orders' => count($data['order_ids'])]);

        return back();
    }

    /** Tandai resi yang sudah diunduh/dicetak (agar tidak dicetak dua kali). */
    public function downloaded(Request $request): RedirectResponse
    {
        $data = $request->validate(['order_ids' => ['required', 'array', 'min:1', 'max:300'], 'order_ids.*' => ['integer']]);
        DB::table('shipping_labels')->whereIn('order_id', $data['order_ids'])->update(['downloaded_at' => now(), 'downloaded_by' => $request->user()->id]);
        Audit::log('label.downloaded', null, null, ['orders' => count($data['order_ids'])]);

        return back();
    }
}
