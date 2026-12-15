<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Shipment;
use App\Services\ShippingService;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Penerima callback Everpro (nomor resi terbit dan perubahan status).
 *
 * Aman karena:
 *  - Hanya aktif bila Callback Key sudah diisi Owner di pengaturan; selain itu 404.
 *  - Header x-everpro-key dibandingkan dengan hash_equals.
 *  - Hanya mengubah pengiriman Everpro yang sudah ada; tidak membuat atau menghapus apa pun.
 *  - Cocok lewat client_order_no (unik per booking) lalu nomor resi; format sesuai dokumentasi Everpro.
 *  - Selalu menjawab 200 bila valid (Everpro mengulang sampai 7 kali bila tidak).
 */
class EverproCallbackController extends Controller
{
    public function __invoke(Request $request, ShippingService $shipping): JsonResponse
    {
        $key = Settings::secret('everpro_callback_key');
        abort_if(! $key, 404);
        abort_unless(hash_equals($key, (string) $request->header('x-everpro-key')), 401);

        $p = $request->json()->all();
        $awb = (string) ($p['awb_number'] ?? '');
        $ref = (string) ($p['client_order_no'] ?? '');
        if (! is_array($p) || ($awb === '' && $ref === '')) {
            return response()->json(['ok' => true]); // permintaan uji tanpa isi
        }

        // client_order_no unik per booking, disimpan di kolom tracking_id. Callback status CANCELED juga
        // harus bisa dicocokkan, jadi pengiriman yang sudah dibatalkan ikut dicari.
        $query = Shipment::where('provider', 'everpro');
        $shipment = null;
        if ($ref !== '') {
            $shipment = (clone $query)->where('tracking_id', $ref)->latest('id')->first();
            // Data lama: referensi = nomor order itu sendiri.
            if (! $shipment && ($orderId = Order::where('number', $ref)->value('id'))) {
                $shipment = (clone $query)->where('order_id', $orderId)->latest('id')->first();
            }
        }
        $shipment ??= $awb !== '' ? (clone $query)->where('waybill_id', $awb)->latest('id')->first() : null;
        if (! $shipment) {
            return response()->json(['ok' => true]);
        }

        $changes = [];
        if ($awb !== '' && $shipment->waybill_id !== $awb) {
            $changes['waybill_id'] = $awb;
        }
        $code = (string) ($p['tracking_code'] ?? '');
        if ($code !== '') {
            $changes['status'] = mb_substr($code, 0, 40);
        }
        if ($changes) {
            $shipment->forceFill($changes)->save();
        }
        // Pengiriman yang dibatalkan: resi PDF-nya tidak berlaku lagi, jangan diambil/dipakai.
        if ($shipping->voidLabelIfCancelled($shipment)) {
            return response()->json(['ok' => true]);
        }
        // Begitu nomor resi ada, resi PDF diambil otomatis supaya Tim Gudang bisa mencetaknya.
        if ($shipment->waybill_id && ! \Illuminate\Support\Facades\DB::table('shipping_labels')->where('order_id', $shipment->order_id)->exists()) {
            $shipping->attachLabel($shipment);
        }

        return response()->json(['ok' => true]);
    }
}
