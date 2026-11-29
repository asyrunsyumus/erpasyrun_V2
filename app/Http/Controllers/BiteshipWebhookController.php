<?php

namespace App\Http\Controllers;

use App\Models\Shipment;
use App\Services\Biteship;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Penerima webhook Biteship (status, harga, nomor resi).
 *
 * Aman karena:
 *  - Hanya aktif bila rahasia webhook sudah dibuat di Pengaturan; selain itu 404.
 *  - Header X-Erp-Signature dibandingkan dengan hash_equals.
 *  - Permintaan uji saat webhook didaftarkan (tanpa isi) dijawab 200 setelah rahasia cocok.
 *  - Hanya mengubah data pengiriman yang sudah ada; tidak membuat atau menghapus apa pun.
 */
class BiteshipWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $secret = Biteship::setting('biteship_webhook_secret');
        abort_if(! $secret, 404);
        abort_unless(hash_equals($secret, (string) $request->header('X-Erp-Signature')), 401);

        $p = $request->json()->all();
        if (! is_array($p) || empty($p['order_id'])) {
            return response()->json(['ok' => true]);
        }

        $shipment = Shipment::where('biteship_order_id', (string) $p['order_id'])->first();
        if (! $shipment) {
            return response()->json(['ok' => true]);
        }

        match ($p['event'] ?? null) {
            'order.status' => $shipment->forceFill(array_filter([
                'status' => $p['status'] ?? null,
                'waybill_id' => $p['courier_waybill_id'] ?? null,
                'tracking_id' => $p['courier_tracking_id'] ?? null,
            ]))->save(),
            'order.price' => $shipment->forceFill(array_filter(['price' => isset($p['price']) ? (int) $p['price'] : null, 'status' => $p['status'] ?? null]))->save(),
            'order.waybill_id' => $shipment->forceFill(array_filter(['waybill_id' => $p['courier_waybill_id'] ?? null, 'status' => $p['status'] ?? null]))->save(),
            default => null,
        };

        return response()->json(['ok' => true]);
    }
}
