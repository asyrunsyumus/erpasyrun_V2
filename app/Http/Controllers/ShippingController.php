<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Order;
use App\Services\BiteshipException;
use App\Services\ShippingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Cek ongkir, booking, resi, dan pembatalan pengiriman dari halaman order (Owner & Admin). */
class ShippingController extends Controller
{
    public function rates(Order $order, ShippingService $shipping): JsonResponse
    {
        try {
            return response()->json(['rates' => $shipping->rates($order)]);
        } catch (BiteshipException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** Cek ongkir dari form Order baru: order belum ada, jadi pembeli dan kitab dikirim langsung. */
    public function quote(Request $request, ShippingService $shipping): JsonResponse
    {
        $data = $request->validate([
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')->whereNull('deleted_at')],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:10000'],
            'items.*.weight_grams' => ['nullable', 'integer', 'min:1', 'max:50000'],
        ]);

        try {
            return response()->json(['rates' => $shipping->quote(Customer::findOrFail($data['customer_id']), $data['items'])]);
        } catch (BiteshipException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function book(Request $request, Order $order, ShippingService $shipping): RedirectResponse
    {
        $data = $request->validate([
            'courier_company' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9_.:\-]+$/'],
            'courier_type' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9_.:\-]+$/'],
        ]);

        try {
            $s = $shipping->book($order, $data['courier_company'], $data['courier_type'], $request->user());
        } catch (BiteshipException $e) {
            return back()->withErrors(['shipping' => $e->getMessage()]);
        }

        return back()->with('success', 'Pengiriman dibooking.'
            .($s->waybill_id ? " Nomor resi: {$s->waybill_id}." : ' Nomor resi belum tersedia'.($shipping->notice ? " ({$shipping->notice})" : '').'; klik "Ambil resi" beberapa saat lagi.')
            .($s->is_test ? ' (mode uji coba)' : ''));
    }

    /** Tombol "Ambil resi / Perbarui status". */
    public function refresh(Request $request, Order $order, ShippingService $shipping): RedirectResponse
    {
        try {
            $s = $shipping->refresh($order, $request->user());
        } catch (BiteshipException $e) {
            return back()->withErrors(['shipping' => $e->getMessage()]);
        }

        return back()->with('success', $s->waybill_id ? "Diperbarui. Nomor resi: {$s->waybill_id}." : ($shipping->notice ?: 'Nomor resi belum tersedia dari kurir. Coba lagi sebentar lagi.'));
    }

    /** Isi nomor resi manual (dari web penyedia) bila pengambilan otomatis belum berhasil. */
    public function waybill(Request $request, Order $order, ShippingService $shipping): RedirectResponse
    {
        $data = $request->validate(['waybill' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9\-]{5,40}$/']], ['waybill.required' => 'Isi nomor resi.', 'waybill.regex' => 'Nomor resi hanya huruf, angka, dan tanda minus (5-40 karakter).']);
        try {
            $s = $shipping->setWaybill($order, trim($data['waybill']), $request->user());
        } catch (BiteshipException $e) {
            return back()->withErrors(['waybill' => $e->getMessage()]);
        }

        return back()->with('success', 'Nomor resi disimpan: '.$s->waybill_id.'.'.(DB::table('shipping_labels')->where('order_id', $order->id)->exists() ? ' Resi PDF sudah masuk ke order.' : ' Resi PDF belum bisa diambil; tekan "Perbarui status" nanti atau unggah manual.'));
    }

    /** Everpro dibatalkan di webnya; di sini hanya dicatat supaya order bisa dibooking ulang. */
    public function markCancelled(Request $request, Order $order, ShippingService $shipping): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']], ['reason.required' => 'Tulis alasan pembatalan pengiriman.']);

        try {
            $shipping->markCancelledExternally($order, $data['reason'], $request->user());
        } catch (BiteshipException $e) {
            return back()->withErrors(['shipping' => $e->getMessage()]);
        }

        return back()->with('success', 'Pengiriman ditandai dibatalkan. Tim Gudang bisa membooking kurir lagi.');
    }

    public function cancel(Request $request, Order $order, ShippingService $shipping): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']], ['reason.required' => 'Tulis alasan pembatalan pengiriman.']);

        try {
            $shipping->cancel($order, $data['reason'], $request->user());
        } catch (BiteshipException $e) {
            return back()->withErrors(['shipping' => $e->getMessage()]);
        }

        return back()->with('success', 'Pengiriman dibatalkan. Anda bisa membooking ulang dengan kurir lain.');
    }
}
