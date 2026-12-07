<?php

namespace App\Http\Controllers;

use App\Models\Maktabah;
use App\Services\IndoService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Belanja ke supplier Indonesia (maktabah berawalan "(Indo)"): Owner & Admin memesan, Tim Gudang mengonfirmasi barang sampai. */
class IndoController extends Controller
{
    public function index(): Response
    {
        $rows = DB::table('indo_purchases as ip')->join('orders as o', 'o.id', '=', 'ip.order_id')->join('customers as c', 'c.id', '=', 'o.customer_id')
            ->whereIn('ip.status', ['to_order', 'ordered'])->whereNull('o.deleted_at')
            ->orderBy('ip.created_at')->orderBy('ip.id')
            ->get(['ip.order_id', 'ip.status', 'ip.note', 'ip.created_at', 'ip.ordered_at', 'o.number', 'c.name as customer']);

        $items = DB::table('order_items as i')->join('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('maktabahs as m', 'm.id', '=', 'p.primary_maktabah_id')
            ->whereIn('i.order_id', $rows->pluck('order_id'))->where('i.qty_indo', '>', 0)
            ->orderBy('m.name')->orderBy('p.title_latin')
            ->get(['i.order_id', 'i.qty_indo as qty', 'p.title_latin', 'p.title_ar', 'm.name as supplier'])
            ->groupBy('order_id');

        $orders = $rows->map(fn ($r) => [
            'id' => $r->order_id,
            'number' => $r->number,
            'customer' => $r->customer,
            'status' => $r->status,
            'note' => $r->note,
            'since' => CarbonImmutable::parse($r->status === 'ordered' ? $r->ordered_at : $r->created_at)->setTimezone('Asia/Jakarta')->locale('id')->translatedFormat('j M Y'),
            'items' => ($items[$r->order_id] ?? collect())->map(fn ($i) => ['title' => $i->title_latin, 'title_ar' => $i->title_ar, 'qty' => (int) $i->qty, 'supplier' => $i->supplier])->values(),
        ])->values();

        // Rekap per supplier dari yang belum dipesan, supaya Admin cukup memesan satu kali per supplier.
        $recap = [];
        foreach ($orders->where('status', 'to_order') as $o) {
            foreach ($o['items'] as $i) {
                $recap[$i['supplier'] ?? '— tanpa supplier —'][$i['title']] = ($recap[$i['supplier'] ?? '— tanpa supplier —'][$i['title']] ?? 0) + $i['qty'];
            }
        }
        $recapList = collect($recap)->map(fn ($titles, $supplier) => ['supplier' => $supplier, 'items' => collect($titles)->map(fn ($qty, $title) => ['title' => $title, 'qty' => $qty])->values(), 'total' => array_sum($titles)])->values();

        return Inertia::render('indo/index', [
            'toOrder' => $orders->where('status', 'to_order')->values(),
            'ordered' => $orders->where('status', 'ordered')->values(),
            'recap' => $recapList,
        ]);
    }

    /** Tandai satu pesanan (atau semua yang belum dipesan) sudah dipesan ke supplier. */
    public function ordered(Request $request, IndoService $svc): RedirectResponse
    {
        $data = $request->validate([
            'order_ids' => ['nullable', 'array', 'max:200'],
            'order_ids.*' => ['integer'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        $ids = $data['order_ids'] ?? DB::table('indo_purchases')->where('status', 'to_order')->pluck('order_id')->all();
        $done = $svc->markOrdered($ids, $data['note'] ?? null, $request->user());

        return back()->with('success', $done ? count($done).' pesanan ditandai sudah dipesan ke supplier: '.implode(', ', $done).'. Tim Gudang akan mengonfirmasi saat barang sampai.' : 'Tidak ada pesanan yang perlu ditandai.');
    }
}
