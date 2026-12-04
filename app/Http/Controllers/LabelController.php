<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Daftar resi untuk diunduh sekaligus (satu PDF, halaman 15 × 10 cm). Owner, Admin, dan Tim Gudang. */
class LabelController extends Controller
{
    public function index(Request $request): Response
    {
        $scope = in_array($request->query('scope'), ['siap', 'hari', 'minggu'], true) ? $request->query('scope') : 'siap';

        $rows = DB::table('shipping_labels as l')
            ->join('orders as o', 'o.id', '=', 'l.order_id')
            ->join('customers as c', 'c.id', '=', 'o.customer_id')
            ->leftJoin('shipments as s', fn ($j) => $j->on('s.order_id', '=', 'o.id')->whereRaw('s.id = (select max(id) from shipments where order_id = o.id)'))
            ->whereNull('o.deleted_at')
            ->whereNotIn('o.status', [OrderStatus::Dibatalkan->value])
            ->when($scope === 'siap', fn ($q) => $q->where('o.status', OrderStatus::SiapPacking->value))
            ->when($scope === 'hari', fn ($q) => $q->where('l.updated_at', '>=', now()->startOfDay()))
            ->when($scope === 'minggu', fn ($q) => $q->where('l.updated_at', '>=', now()->subDays(7)->startOfDay()))
            ->orderByDesc('l.updated_at')->limit(300)
            ->get(['o.id', 'o.number', 'c.name as customer', 'o.status', 'l.file_path', 'l.updated_at', 's.courier_company', 's.waybill_id']);

        return Inertia::render('labels/index', [
            'scope' => $scope,
            'labels' => $rows->map(fn ($r) => [
                'id' => $r->id,
                'number' => $r->number,
                'customer' => $r->customer,
                'status' => OrderStatus::from($r->status)->label(),
                'courier' => $r->courier_company ? strtoupper($r->courier_company) : null,
                'waybill_id' => $r->waybill_id,
                'is_pdf' => str_ends_with(strtolower($r->file_path), '.pdf'),
                'at' => \Carbon\Carbon::parse($r->updated_at)->locale('id')->translatedFormat('j M, H.i'),
            ])->values(),
        ]);
    }
}
