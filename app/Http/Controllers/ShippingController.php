<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\BiteshipException;
use App\Services\ShippingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Cek ongkir dan booking pengiriman Biteship dari halaman order (Owner & Admin). */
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

    public function book(Request $request, Order $order, ShippingService $shipping): RedirectResponse
    {
        $data = $request->validate([
            'courier_company' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9_\-]+$/i'],
            'courier_type' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9_\-]+$/i'],
        ]);

        try {
            $s = $shipping->book($order, $data['courier_company'], $data['courier_type'], $request->user());
        } catch (BiteshipException $e) {
            return back()->withErrors(['shipping' => $e->getMessage()]);
        }

        return back()->with('success', 'Pengiriman dibooking.'.($s->waybill_id ? " Nomor resi: {$s->waybill_id}." : ' Nomor resi menyusul dari kurir.').($s->is_test ? ' (mode uji coba)' : ''));
    }
}
