<?php

namespace App\Services\Shipping;

use App\Models\Shipment;
use App\Services\Biteship;
use App\Services\BiteshipException;

/** Driver Biteship: memakai klien Biteship yang sudah ada. */
class BiteshipDriver implements ShippingDriver
{
    public const DEFAULT_COURIERS = 'jne,sicepat,anteraja,jnt';

    public function __construct(private Biteship $api) {}

    public function key(): string
    {
        return 'biteship';
    }

    public function label(): string
    {
        return 'Biteship';
    }

    public function configured(): bool
    {
        return $this->api->configured();
    }

    public function isTest(): bool
    {
        return $this->api->isTest();
    }

    public function supportsCancel(): bool
    {
        return false;
    }

    public function cancel(Shipment $shipment, string $reason): void
    {
        throw new BiteshipException('Pengiriman Biteship dibatalkan lewat dashboard Biteship.');
    }

    public function fetchLabel(Shipment $shipment): ?string
    {
        return null;
    }

    public function refresh(Shipment $shipment): array
    {
        return []; // Status Biteship datang lewat webhook.
    }

    private function originPostal(): int
    {
        $postal = preg_replace('/\D/', '', (string) Biteship::setting('biteship_origin_postal_code'));
        if ($postal === '') {
            throw new BiteshipException('Alamat asal pengiriman belum diisi. Owner mengisinya di Toko & Invoice.');
        }

        return (int) $postal;
    }

    private function destinationPostal(array $ctx): int
    {
        $postal = preg_replace('/\D/', '', (string) ($ctx['destination']['postal_code'] ?? ''));
        if ($postal === '') {
            throw new BiteshipException("Kode pos {$ctx['destination']['name']} belum diisi. Lengkapi dulu di menu Customer.");
        }

        return (int) $postal;
    }

    /** @return list<array{name:string, value:int, quantity:int, weight:int}> */
    private function items(array $ctx): array
    {
        return array_map(fn ($i) => ['name' => $i['name'], 'value' => (int) $i['value'], 'quantity' => (int) $i['quantity'], 'weight' => (int) $i['weight_grams']], $ctx['items']);
    }

    public function rates(array $ctx): array
    {
        $pricing = $this->api->rates([
            'origin_postal_code' => $this->originPostal(),
            'destination_postal_code' => $this->destinationPostal($ctx),
            'couriers' => Biteship::setting('biteship_couriers') ?: self::DEFAULT_COURIERS,
            'items' => $this->items($ctx),
        ]);

        return array_map(fn ($p) => [
            'company' => (string) ($p['courier_code'] ?? $p['company'] ?? ''),
            'courier_name' => (string) ($p['courier_name'] ?? ''),
            'type' => (string) ($p['courier_service_code'] ?? $p['type'] ?? ''),
            'service_name' => (string) ($p['courier_service_name'] ?? ''),
            'duration' => (string) ($p['duration'] ?? ''),
            'price' => (int) ($p['price'] ?? 0),
        ], $pricing);
    }

    public function book(array $ctx, string $company, string $type, array $opts = []): array
    {
        // Biteship selalu dijemput kurir; jadwal jemput dikirim sebagai "scheduled" bila dipilih.
        $schedule = ['delivery_type' => 'now'];
        if (($opts['mode'] ?? 'drop') === 'pickup' && ! empty($opts['pickup_at'])) {
            $at = \Illuminate\Support\Carbon::parse($opts['pickup_at']);
            $schedule = ['delivery_type' => 'scheduled', 'delivery_date' => $at->format('Y-m-d'), 'delivery_time' => $at->format('H:i')];
        }
        $d = $ctx['destination'];
        $originName = Biteship::setting('biteship_origin_name');
        $originPhone = Biteship::setting('biteship_origin_phone');
        $originAddress = Biteship::setting('biteship_origin_address');
        if (! $originName || ! $originPhone || ! $originAddress) {
            throw new BiteshipException('Data asal pengiriman belum lengkap. Owner mengisinya di Toko & Invoice.');
        }

        $res = $this->api->createOrder($schedule + [
            'origin_contact_name' => $originName,
            'origin_contact_phone' => $originPhone,
            'origin_address' => $originAddress,
            'origin_postal_code' => $this->originPostal(),
            'destination_contact_name' => $d['name'],
            'destination_contact_phone' => $d['phone'],
            'destination_address' => $d['address'],
            'destination_postal_code' => $this->destinationPostal($ctx),
            'courier_company' => $company,
            'courier_type' => $type,
            'reference_id' => $ctx['reference'],
            'order_note' => $ctx['note'],
            'items' => $this->items($ctx),
        ]);

        return [
            'service_name' => ($res['courier']['company'] ?? $company).' '.($res['courier']['type'] ?? $type),
            'price' => (int) ($res['price'] ?? 0),
            'provider_order_id' => $res['id'] ?? null,
            'tracking_id' => $res['courier']['tracking_id'] ?? null,
            'waybill_id' => $res['courier']['waybill_id'] ?? null,
            'status' => $res['status'] ?? 'confirmed',
        ];
    }
}
