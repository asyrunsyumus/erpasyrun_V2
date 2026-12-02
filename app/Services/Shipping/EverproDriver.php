<?php

namespace App\Services\Shipping;

use App\Models\Shipment;
use App\Services\BiteshipException;
use App\Support\Settings;
use Illuminate\Support\Facades\Http;

/**
 * Driver Everpro. Tahap awal: pengiriman tipe DROP (Anda mengantar ke agen kurir), tanpa kurir instan.
 *
 * Catatan: nama beberapa field di respons cek ongkir (nama kurir/layanan) belum bisa dipastikan dari
 * dokumentasi, jadi dibaca dengan beberapa kemungkinan nama dan harus diverifikasi di sandbox.
 */
class EverproDriver implements ShippingDriver
{
    /** Kategori hasil cek ongkir yang dipakai. Instan dan same-day butuh koordinat, belum didukung. */
    private const CATEGORIES = ['regular', 'express', 'cargo'];

    public function __construct(private EverproClient $api) {}

    public function key(): string
    {
        return 'everpro';
    }

    public function label(): string
    {
        return 'Everpro';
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
        return true;
    }

    // ---------------------------------------------------------------- bantu

    private function origin(): array
    {
        $o = [
            'name' => Settings::get('everpro_origin_name'),
            'phone' => Settings::get('everpro_origin_phone'),
            'address' => Settings::get('everpro_origin_address'),
            'postal_code' => preg_replace('/\D/', '', (string) Settings::get('everpro_origin_postal_code')),
            'sub_district' => Settings::get('everpro_origin_sub_district'),
        ];
        if (! $o['postal_code'] || ! $o['sub_district']) {
            throw new BiteshipException('Kode pos dan kelurahan asal pengiriman Everpro belum diisi. Owner mengisinya di Toko & Invoice.');
        }

        return $o;
    }

    private function dims(): array
    {
        return [
            'length' => max(1, (int) Settings::get('everpro_pkg_length', '25')),
            'width' => max(1, (int) Settings::get('everpro_pkg_width', '18')),
            'height' => max(1, (int) Settings::get('everpro_pkg_height', '5')),
        ];
    }

    /** @return array{grams:int, value:int, desc:string} */
    private function totals(array $ctx): array
    {
        $grams = 0;
        $value = 0;
        $names = [];
        foreach ($ctx['items'] as $i) {
            $grams += (int) $i['weight_grams'] * (int) $i['quantity'];
            $value += (int) $i['value'] * (int) $i['quantity'];
            $names[] = $i['name'];
        }

        return ['grams' => $grams, 'value' => $value, 'desc' => mb_substr(implode(', ', $names), 0, 100)];
    }

    /** Permintaan cek ongkir; juga dipakai ulang saat booking untuk mendapatkan signed_key segar. */
    private function ratesPayload(array $ctx, array $o): array
    {
        $d = $ctx['destination'];
        $postal = preg_replace('/\D/', '', (string) ($d['postal_code'] ?? ''));
        if ($postal === '') {
            throw new BiteshipException("Kode pos {$d['name']} belum diisi. Lengkapi dulu di menu Customer.");
        }
        if (empty($d['kelurahan'])) {
            throw new BiteshipException("Kelurahan {$d['name']} belum diisi. Everpro mewajibkannya; lengkapi dulu di menu Customer.");
        }
        $t = $this->totals($ctx);

        $payload = [
            'origin_postal_code' => $o['postal_code'],
            'origin_sub_district_name' => $o['sub_district'],
            'destination_postal_code' => $postal,
            'destination_sub_district_name' => $d['kelurahan'],
            'weight' => max(0.1, round($t['grams'] / 1000, 2)),
            ...$this->dims(),
            'package_type_id' => (int) Settings::get('everpro_package_type_id', '1'),
            'shipment_type' => 'DROP',
            'is_cod' => false,
            'cod_price' => 0,
            'is_use_insurance' => false,
            'item_price' => $t['value'],
        ];
        $codes = array_values(array_filter(array_map('trim', explode(',', (string) Settings::get('everpro_couriers')))));
        if ($codes) {
            $payload['logistic_codes'] = $codes;
        }

        return $payload;
    }

    /** @return list<array<string, mixed>> semua opsi mentah dari Everpro, dengan kategorinya */
    private function rawRates(array $ctx, array $o): array
    {
        $data = $this->api->rates($this->ratesPayload($ctx, $o));
        $out = [];
        foreach (self::CATEGORIES as $cat) {
            foreach ((array) ($data[$cat] ?? []) as $item) {
                if (is_array($item) && ! empty($item['rate_code'])) {
                    $out[] = $item + ['_category' => $cat];
                }
            }
        }

        return $out;
    }

    private static function pick(array $a, array $keys): string
    {
        foreach ($keys as $k) {
            $v = str_contains($k, '.') ? data_get($a, $k) : ($a[$k] ?? null);
            if (is_string($v) && trim($v) !== '') {
                return trim($v);
            }
        }

        return '';
    }

    /** @return array{courier_name:string, service_name:string, company:string} */
    private function names(array $item): array
    {
        $code = (string) $item['rate_code'];
        $company = self::pick($item, ['logistic_code', 'logistic.code', 'courier_code']) ?: strtolower(explode('_', $code)[0]);
        $courier = self::pick($item, ['logistic_name', 'logistic.name', 'courier_name', 'name']) ?: strtoupper($company);
        $service = self::pick($item, ['service_name', 'rate_name', 'service', 'rate_type_name']) ?: ucfirst((string) $item['_category']);

        return ['courier_name' => $courier, 'service_name' => $service, 'company' => $company];
    }

    private static function duration(array $item): string
    {
        $min = $item['min_duration'] ?? null;
        $max = $item['max_duration'] ?? null;
        if (is_numeric($min) && is_numeric($max)) {
            return $min == $max ? "{$min} hari" : "{$min} - {$max} hari";
        }

        return '';
    }

    // ---------------------------------------------------------------- antarmuka

    public function rates(array $ctx): array
    {
        $out = [];
        foreach ($this->rawRates($ctx, $this->origin()) as $item) {
            $n = $this->names($item);
            $out[] = [
                'company' => $n['company'],
                'courier_name' => $n['courier_name'],
                'type' => (string) $item['rate_code'],
                'service_name' => $n['service_name'],
                'duration' => self::duration($item),
                'price' => (int) ($item['price'] ?? 0),
            ];
        }

        return $out;
    }

    public function book(array $ctx, string $company, string $type): array
    {
        $o = $this->origin();
        if (! $o['name'] || ! $o['phone'] || ! $o['address']) {
            throw new BiteshipException('Data pengirim Everpro belum lengkap (nama, telepon, alamat). Owner mengisinya di Toko & Invoice.');
        }
        $d = $ctx['destination'];

        // signed_key dari cek ongkir lama kemungkinan sudah kedaluwarsa: cek ulang dan pilih layanan yang sama.
        $item = null;
        foreach ($this->rawRates($ctx, $o) as $candidate) {
            if ((string) $candidate['rate_code'] === $type) {
                $item = $candidate;
                break;
            }
        }
        if (! $item || empty($item['signed_key'])) {
            throw new BiteshipException('Layanan yang dipilih sudah tidak tersedia untuk tujuan ini. Cek ongkir ulang lalu pilih lagi.');
        }
        $t = $this->totals($ctx);
        $n = $this->names($item);

        $res = $this->api->createOrder([
            'rate_code' => $type,
            'signed_key' => $item['signed_key'],
            'shipment_price' => (int) ($item['shipment_price'] ?? $item['price'] ?? 0),
            'insurance_price' => (int) ($item['insurance_price'] ?? 0),
            'cashback' => (int) ($item['cashback'] ?? 0),
            'surcharge' => (int) ($item['surcharge'] ?? 0),
            'min_duration' => $item['min_duration'] ?? null,
            'max_duration' => $item['max_duration'] ?? null,
            'is_flat_rate' => (bool) ($item['is_flat_rate'] ?? false),
            'weight' => max(0.1, round($t['grams'] / 1000, 2)),
            ...$this->dims(),
            'package_desc' => $t['desc'],
            'package_price' => $t['value'],
            'package_type_id' => (int) Settings::get('everpro_package_type_id', '1'),
            'shipment_type' => 'DROP',
            'client_order_no' => $ctx['reference'],
            'is_cod' => false,
            'cod_price' => 0,
            'is_use_woodpacking' => false,
            'shipper_name' => $o['name'],
            'shipper_phone' => $o['phone'],
            'shipper_address' => $o['address'],
            'shipper_postal_code' => $o['postal_code'],
            'shipper_sub_district_name' => $o['sub_district'],
            'receiver_name' => $d['name'],
            'receiver_phone' => $d['phone'],
            'receiver_address' => $d['address'],
            'receiver_postal_code' => preg_replace('/\D/', '', (string) $d['postal_code']),
            'receiver_sub_district_name' => $d['kelurahan'],
        ]);

        // Order sudah terbentuk di Everpro. Nomor resi diminta setelahnya; bila belum siap, menyusul
        // lewat callback atau tombol "Ambil resi" (pengiriman tetap kita simpan supaya tidak hilang).
        $waybill = null;
        try {
            $this->api->generateAwb($ctx['reference']);
            $waybill = ($this->api->awb($ctx['reference'])['awb_number'] ?? null) ?: null;
        } catch (BiteshipException) {
            // dibiarkan: ditangani lewat refresh()/callback
        }

        return [
            'service_name' => trim($n['courier_name'].' '.$n['service_name']),
            'price' => (int) ($item['price'] ?? 0),
            'provider_order_id' => null,
            'tracking_id' => null,
            'waybill_id' => $waybill,
            'status' => 'WAITING',
            'company' => $n['company'],
        ];
    }

    public function cancel(Shipment $shipment, string $reason): void
    {
        $shipment->loadMissing('order');
        $this->api->cancel($shipment->order->number, $reason);
    }

    public function refresh(Shipment $shipment): array
    {
        $shipment->loadMissing('order');
        $out = [];
        if (! $shipment->waybill_id) {
            try {
                $this->api->generateAwb($shipment->order->number);
            } catch (BiteshipException) {
                // mungkin sudah pernah dibuat; lanjut ambil AWB-nya
            }
            $awb = $this->api->awb($shipment->order->number)['awb_number'] ?? null;
            if ($awb) {
                $out['waybill_id'] = (string) $awb;
            }
        }
        $awb = $out['waybill_id'] ?? $shipment->waybill_id;
        if ($awb) {
            $code = $this->api->track($awb)['tracking_code'] ?? null;
            if (is_string($code) && $code !== '') {
                $out['status'] = $code;
            }
        }

        return $out;
    }

    public function fetchLabel(Shipment $shipment): ?string
    {
        if (! $shipment->waybill_id) {
            return null;
        }
        $url = $this->api->labelUrl($shipment->waybill_id);
        if (! $url || ! str_starts_with($url, 'https://')) {
            return null;
        }
        $res = Http::timeout(25)->get($url);
        $body = $res->successful() ? $res->body() : '';

        // Hanya terima PDF yang wajar (maks 5 MB), sama seperti unggah resi manual.
        return ($body !== '' && strlen($body) <= 5 * 1024 * 1024 && str_starts_with($body, '%PDF')) ? $body : null;
    }
}
