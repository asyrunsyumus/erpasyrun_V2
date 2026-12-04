<?php

namespace App\Services\Shipping;

use App\Models\Shipment;

/**
 * Satu penyedia pengiriman (Biteship, Everpro). ShippingService memilih driver aktif dari pengaturan,
 * jadi ERP bisa pindah penyedia tanpa mengubah form order.
 *
 * Konteks ($ctx) yang diberikan ke driver:
 *  - reference: nomor order ERP (unik)
 *  - note: catatan untuk kurir
 *  - destination: name, phone, address, kelurahan, kecamatan, city, postal_code
 *  - items: daftar [name, value (Rp per buah), quantity, weight_grams (per buah)]
 */
interface ShippingDriver
{
    public function key(): string;

    public function label(): string;

    public function configured(): bool;

    /** true bila memakai kunci uji coba / sandbox. */
    public function isTest(): bool;

    /**
     * @param  array<string, mixed>  $ctx
     * @return list<array{company:string, courier_name:string, type:string, service_name:string, duration:string, price:int}>
     */
    public function rates(array $ctx): array;

    /**
     * @param  array<string, mixed>  $ctx
     * @param  array{mode?:'drop'|'pickup', pickup_at?:mixed}  $opts  drop = diantar ke agen kurir, pickup = dijemput pada pickup_at
     * @return array{service_name:string, price:int, provider_order_id:?string, tracking_id:?string, waybill_id:?string, status:string}
     */
    public function book(array $ctx, string $company, string $type, array $opts = []): array;

    public function supportsCancel(): bool;

    public function cancel(Shipment $shipment, string $reason): void;

    /** Isi file resi (PDF) bila penyedia menyediakannya lewat API; null bila belum ada atau tidak didukung. */
    public function fetchLabel(Shipment $shipment): ?string;

    /**
     * Minta nomor resi dan status terbaru dari penyedia (tombol "Ambil resi"/"Perbarui").
     *
     * @return array{waybill_id?:string, status?:string}
     */
    public function refresh(Shipment $shipment): array;
}
