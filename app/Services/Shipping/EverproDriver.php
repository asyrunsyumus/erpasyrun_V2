<?php

namespace App\Services\Shipping;

use App\Models\Shipment;
use App\Services\BiteshipException;
use App\Support\Settings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Driver Everpro (Open API 1.0.0, https://developer.everpro.id). Tahap awal: pengiriman tipe DROP
 * (Anda mengantar ke agen kurir), tanpa kurir instan.
 *
 * Alur sesuai dokumentasi PRABAYAR (developer.everpro.id/prepaid): Get Rates (/shipment/v2/rates) →
 * Create Order V2 (/shipment/v2/orders, memakai rate_code + signed_key + harga dan durasi dari rates) →
 * Generate AWB → Get AWB → label PDF. Endpoint v1 di halaman utama dokumentasi itu untuk akun pascabayar
 * dan ditolak (403) untuk akun prabayar. Nomor referensi (client_order_no) diisi supaya callback bisa
 * dicocokkan; yang berstatus CANCELED tidak bisa dipakai lagi, jadi ShippingService memberi referensi baru
 * pada setiap booking dan disimpan di kolom tracking_id.
 *
 * Catatan: contoh respons cek ongkir di dokumentasi kosong, jadi nama field nama kurir/layanan dibaca
 * dengan beberapa kemungkinan nama dan harus diverifikasi di sandbox.
 */
class EverproDriver implements ShippingDriver
{
    /** Kategori hasil cek ongkir yang dipakai. Instan dan same-day butuh koordinat, belum didukung. */
    private const CATEGORIES = ['regular', 'express', 'cargo'];

    /** Batas huruf nama produk di resi; lebih dari ini ditulis "Buku". */
    private const DESC_MAX = 100;

    /** Penjelasan dari Everpro bila nomor resi belum bisa diambil (mis. order belum dibayar), untuk ditampilkan ke pengguna. */
    public ?string $notice = null;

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

    /**
     * Pembatalan lewat API Everpro mengembalikan HTTP 500 dan, menurut Owner, pembatalan memang hanya dilakukan
     * di web Everpro. ERP hanya mencatat pengiriman itu sebagai dibatalkan setelah Owner/Admin membatalkannya di sana.
     */
    public function supportsCancel(): bool
    {
        return false;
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
            $names[] = $i['name'].' ('.(int) $i['quantity'].' pcs)';
        }

        // "Nama produk" di resi: nama kitab dan jumlahnya saja. Bila melebihi batas huruf, cukup "Buku".
        $full = self::safeText(implode(', ', $names), 1000, 'Buku');

        return ['grams' => $grams, 'value' => $value, 'desc' => mb_strlen($full) <= self::DESC_MAX ? $full : 'Buku'];
    }

    /**
     * Everpro hanya menerima huruf, angka, spasi, dan simbol - , . / ( ) ' pada deskripsi paket.
     * Judul kitab sering memuat titik dua, tanda kutip melengkung, atau huruf berdiakritik, jadi
     * dibersihkan dulu (diubah ke ASCII, simbol lain dibuang, spasi dirapikan).
     */
    private static function safeText(string $raw, int $max, string $fallback): string
    {
        $t = Str::ascii($raw);
        $t = preg_replace('/[^A-Za-z0-9 \-,.\/()\']+/', ' ', $t);
        $t = trim(preg_replace('/\s+/', ' ', (string) $t));
        $t = trim(mb_substr($t, 0, $max));

        return $t !== '' ? $t : $fallback;
    }

    /** Everpro menerima nomor Indonesia saja: +62…, 62…, atau 08…, 10–15 karakter. */
    private static function phone(?string $raw, string $who): string
    {
        $digits = preg_replace('/\D/', '', (string) $raw);
        if (str_starts_with($digits, '8')) {
            $digits = '0'.$digits;
        }
        if (! preg_match('/^(0|62)8\d+$/', $digits) || strlen($digits) < 10 || strlen($digits) > 15) {
            throw new BiteshipException("Nomor telepon {$who} tidak bisa dipakai Everpro. Gunakan nomor Indonesia (08… atau 62…), 10–15 digit.");
        }

        // Everpro mewajibkan awalan 62 ("receiver phone must starts with 62"): 08… → 628…
        return str_starts_with($digits, '0') ? '62'.substr($digits, 1) : $digits;
    }

    private static function name(?string $raw, string $who): string
    {
        $n = trim((string) $raw);
        if (mb_strlen($n) < 3) {
            throw new BiteshipException("Nama {$who} minimal 3 karakter untuk Everpro. Lengkapi dulu namanya.");
        }

        return mb_substr($n, 0, 100);
    }

    /** Permintaan cek ongkir; saat booking dibatasi ke satu rate_code untuk mendapatkan harga terbaru. */
    private function ratesPayload(array $ctx, array $o, ?array $rateCodes = null, string $mode = 'drop'): array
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
            'shipment_type' => strtoupper($mode),
            'is_cod' => false,
            'is_use_insurance' => false,
            'item_price' => max(1, $t['value']),
        ];
        $codes = array_values(array_filter(array_map('trim', explode(',', (string) Settings::get('everpro_couriers')))));
        if ($codes) {
            $payload['logistic_codes'] = $codes;
        }
        if ($rateCodes) {
            $payload['rate_codes'] = $rateCodes;
        }

        return $payload;
    }

    /** @return list<array<string, mixed>> semua opsi mentah dari Everpro, dengan kategorinya */
    private function rawRates(array $ctx, array $o, ?array $rateCodes = null, string $mode = 'drop'): array
    {
        $data = $this->api->rates($this->ratesPayload($ctx, $o, $rateCodes, $mode));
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

    private static function ref(Shipment $shipment): string
    {
        $shipment->loadMissing('order');

        return (string) ($shipment->tracking_id ?: $shipment->order->number);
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

    public function book(array $ctx, string $company, string $type, array $opts = []): array
    {
        $o = $this->origin();
        $d = $ctx['destination'];
        $mode = ($opts['mode'] ?? 'drop') === 'pickup' ? 'pickup' : 'drop';
        $shipperName = self::name($o['name'], 'pengirim (Owner mengisinya di Toko & Invoice)');
        $shipperPhone = self::phone($o['phone'], 'pengirim (Owner mengisinya di Toko & Invoice)');
        if (! $o['address']) {
            throw new BiteshipException('Alamat gudang pengirim Everpro belum diisi. Owner mengisinya di Toko & Invoice.');
        }
        $receiverName = self::name($d['name'], 'penerima');
        $receiverPhone = self::phone($d['phone'], "penerima {$d['name']}");

        // Harga dan lama kirim diambil ulang dari cek ongkir terbaru, dibatasi ke layanan yang dipilih.
        $item = null;
        foreach ($this->rawRates($ctx, $o, [$type], $mode) as $candidate) {
            if ((string) $candidate['rate_code'] === $type) {
                $item = $candidate;
                break;
            }
        }
        if (! $item) {
            throw new BiteshipException('Layanan yang dipilih sudah tidak tersedia untuk tujuan ini. Cek ongkir ulang lalu pilih lagi.');
        }
        $t = $this->totals($ctx);
        $n = $this->names($item);
        $ref = (string) $ctx['reference'];
        $price = (int) ($item['price'] ?? $item['shipment_price'] ?? 0);

        // Akun prabayar (POST /shipment/v2/orders): nilai harga, durasi, cashback, surcharge, flat rate,
        // dan signed_key diambil dari hasil cek ongkir terbaru (signed_key dipakai Everpro untuk memvalidasi order).
        $body = [
            'client_order_no' => $ref,
            'rate_code' => $type,
            'shipment_price' => $price,
            'insurance_price' => (int) ($item['insurance_price'] ?? 0),
            'cashback' => (int) ($item['cashback'] ?? 0),
            'surcharge' => (int) ($item['surcharge'] ?? 0),
            'is_flat_rate' => (bool) ($item['is_flat_rate'] ?? false),
            'is_use_woodpacking' => (bool) ($item['is_use_wood_packing'] ?? false),
            'min_duration' => max(1, (int) ($item['min_duration'] ?? 1)),
            'max_duration' => max(1, (int) ($item['max_duration'] ?? 1)),
            'is_use_insurance' => false,
            'is_cod' => false,
            'cod_price' => 0,
            'weight' => max(0.1, round($t['grams'] / 1000, 2)),
            ...$this->dims(),
            'package_desc' => $t['desc'],
            'package_price' => max(1, $t['value']),
            'package_type_id' => (int) Settings::get('everpro_package_type_id', '1'),
            'shipment_type' => strtoupper($mode),
            'shipping_note' => self::safeText((string) ($ctx['note'] ?? ''), 200, '-'),
            'shipper_name' => $shipperName,
            'shipper_phone' => $shipperPhone,
            'shipper_address' => mb_substr((string) $o['address'], 0, 250),
            'shipper_postal_code' => $o['postal_code'],
            'shipper_sub_district_name' => $o['sub_district'],
            'receiver_name' => $receiverName,
            'receiver_phone' => $receiverPhone,
            'receiver_address' => mb_substr((string) $d['address'], 0, 250),
            'receiver_postal_code' => preg_replace('/\D/', '', (string) $d['postal_code']),
            'receiver_sub_district_name' => $d['kelurahan'],
        ];
        if (! empty($item['signed_key'])) {
            $body['signed_key'] = (string) $item['signed_key'];
        }
        // Jemput: Everpro menolak format biasa ("time format is not recognized, please use RFC3339
        // YYYY-MM-DDTHH:mm:ss+07:00"), jadi jadwal dikirim sebagai RFC3339 zona WIB. Nama field jadwal belum
        // terverifikasi penuh, maka nilai yang sama dikirim ke kedua nama yang mungkin.
        if ($mode === 'pickup' && ! empty($opts['pickup_at'])) {
            $at = \Illuminate\Support\Carbon::parse($opts['pickup_at'])->setTimezone('Asia/Jakarta')->format('Y-m-d\TH:i:sP');
            $body['pickup_time'] = $at;
            $body['pickup_date'] = $at;
        }

        // Akun prabayar: pastikan saldo cukup supaya kegagalan bayar tidak membuat order menggantung.
        $this->assertBalance($price);
        $created = $this->api->createOrder($body);
        $everproNo = self::orderNoFrom($created, $ref);
        // Bentuk respons Everpro belum terverifikasi penuh; catat strukturnya (tanpa data pribadi) untuk penyesuaian bila perlu.
        \Illuminate\Support\Facades\Log::info('everpro.order_created', ['reference' => $ref, 'order_no' => $everproNo, 'fields' => self::shape($created)]);

        // Order sudah terbentuk di Everpro. Nomor resi diminta setelahnya; bila belum siap, menyusul
        // lewat callback atau tombol "Ambil resi" (pengiriman tetap kita simpan supaya tidak hilang).
        $waybill = null;
        $notice = null;
        try {
            $this->api->generateAwb($ref);
            $waybill = self::awbFrom($this->api->awb($ref));
            if (! $waybill) {
                $notice = 'Everpro belum mengeluarkan nomor resi untuk order ini.';
            }
        } catch (BiteshipException $e) {
            // Order sudah terbentuk; resi bisa menyusul lewat callback atau tombol "Ambil resi".
            $notice = $e->getMessage();
        }

        return [
            'service_name' => trim($n['courier_name'].' '.$n['service_name']),
            'price' => $price,
            'provider_order_id' => $everproNo !== '' ? mb_substr($everproNo, 0, 100) : null,
            'tracking_id' => $ref, // client_order_no di Everpro (unik per booking)
            'waybill_id' => $waybill,
            'status' => 'WAITING',
            'company' => $n['company'],
            'notice' => $notice,
        ];
    }

    /** Saldo kurang → pesan jelas (top up dulu). Gagal membaca saldo tidak menghalangi booking. */
    private function assertBalance(int $price): void
    {
        try {
            $cash = $this->api->balance()['cash'] ?? null;
        } catch (BiteshipException) {
            return;
        }
        if (is_numeric($cash) && (float) $cash < $price) {
            throw new BiteshipException('Saldo Everpro kurang: Rp '.number_format((float) $cash, 0, ',', '.').' sedangkan ongkir Rp '.number_format($price, 0, ',', '.').'. Minta Owner top up saldo Everpro, lalu booking lagi.');
        }
    }

    public function cancel(Shipment $shipment, string $reason): void
    {
        $this->api->cancel(self::ref($shipment), $reason);
    }

    /**
     * Nomor order milik Everpro (mis. TRD2026120814129), dipakai untuk mencari resi setelah order dibayar.
     * Dicari lewat nama field yang umum; bila tidak ada, dicari nilai mana pun yang berbentuk nomor order Everpro.
     */
    private static function orderNoFrom(array $response, string $ref): string
    {
        $data = (array) ($response['data'] ?? $response);
        $no = self::pick($data, ['order_no', 'order_number', 'order_id', 'order.order_no', 'order.order_number']);
        if ($no !== '' && $no !== $ref) {
            return mb_substr($no, 0, 100);
        }
        $found = '';
        array_walk_recursive($response, function ($v) use (&$found, $ref) {
            if ($found === '' && is_string($v) && $v !== $ref && preg_match('/^[A-Z]{2,5}\d{8,}$/', $v)) {
                $found = $v;
            }
        });

        return mb_substr($found, 0, 100);
    }

    /** Peta nama field respons (tanpa nilai yang berisi nama, telepon, atau alamat). @return list<string> */
    private static function shape(array $data, string $prefix = ''): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            $path = $prefix === '' ? (string) $k : $prefix.'.'.$k;
            if (is_array($v)) {
                $out = array_merge($out, self::shape($v, $path));
            } elseif (preg_match('/name|phone|address|email|postal|note|desc/i', (string) $k)) {
                $out[] = $path;
            } else {
                $out[] = $path.'='.mb_substr((string) (is_bool($v) ? ($v ? 'true' : 'false') : $v), 0, 40);
            }
        }

        return array_slice($out, 0, 60);
    }

    /**
     * Cek nomor resi yang ditempel manual: Everpro harus mengenalinya (punya resi PDF). Mencegah resi asal-asalan tersimpan.
     *
     * @return bool true bila Everpro mengenali nomor itu, false bila tidak ditemukan
     */
    public function verifyWaybill(string $awb): bool
    {
        try {
            return $this->api->labelUrl($awb) !== null;
        } catch (BiteshipException $e) {
            if (str_contains($e->getMessage(), 'HTTP 404') || stripos($e->getMessage(), 'not found') !== false || str_contains($e->getMessage(), 'HTTP 400') || str_contains($e->getMessage(), 'HTTP 422')) {
                return false;
            }
            throw $e; // masalah sambungan atau kunci: bukan berarti nomornya salah
        }
    }

    /** Nomor resi dari respons Everpro; namanya dibaca dengan beberapa kemungkinan karena respons belum terverifikasi penuh. */
    private static function awbFrom(array $d): ?string
    {
        foreach (['awb_number', 'awb', 'airwaybill', 'airway_bill', 'waybill', 'waybill_id', 'resi', 'tracking_number', 'awb.awb_number'] as $k) {
            $v = str_contains($k, '.') ? data_get($d, $k) : ($d[$k] ?? null);
            if ((is_string($v) || is_int($v)) && trim((string) $v) !== '') {
                return trim((string) $v);
            }
        }
        // Respons bisa berupa daftar (satu elemen per paket).
        if (isset($d[0]) && is_array($d[0])) {
            return self::awbFrom($d[0]);
        }

        return null;
    }

    public function refresh(Shipment $shipment): array
    {
        $this->notice = null;
        $out = [];
        if (! $shipment->waybill_id) {
            // Referensi kita (client_order_no) dulu, lalu nomor order milik Everpro (TRD...) bila ada.
            $ref = self::ref($shipment);
            $theirs = (string) $shipment->biteship_order_id;
            if ($theirs === '') {
                // Nomor order Everpro belum tercatat (booking lama): cari dari rincian order.
                try {
                    $theirs = self::orderNoFrom($this->api->detail($ref), $ref);
                } catch (BiteshipException) {
                    // rincian tidak tersedia; lanjut dengan referensi kita saja
                }
                if ($theirs !== '') {
                    $out['biteship_order_id'] = $theirs;
                }
            }
            $ids = array_values(array_unique(array_filter([$ref, $theirs])));
            $why = null;
            foreach ($ids as $id) {
                try {
                    $this->api->generateAwb($id);
                } catch (BiteshipException $e) {
                    $why = $e->getMessage(); // mis. order belum dibayar; tetap coba ambil AWB-nya
                }
                try {
                    $awb = self::awbFrom($this->api->awb($id));
                } catch (BiteshipException $e) {
                    $awb = null;
                    $why = $e->getMessage();
                }
                if (! $awb) {
                    try {
                        $awb = self::awbFrom($this->api->detail($id));
                    } catch (BiteshipException) {
                        // endpoint rincian tidak tersedia; abaikan
                    }
                }
                if ($awb) {
                    $out['waybill_id'] = $awb;
                    $why = null;
                    break;
                }
            }
            if (empty($out['waybill_id'])) {
                $this->notice = 'Everpro belum mengeluarkan nomor resi. Pastikan order sudah dibayar di web Everpro (tombol Bayar), lalu coba lagi.'.($why ? ' Pesan Everpro: '.$why : '');
            }
        }
        $awb = $out['waybill_id'] ?? $shipment->waybill_id;
        if ($awb) {
            try {
                $code = $this->api->track($awb)['tracking_code'] ?? null;
            } catch (BiteshipException) {
                $code = null;
            }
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
