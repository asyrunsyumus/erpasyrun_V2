<?php

namespace App\Services\Shipping;

use App\Services\BiteshipException;
use App\Support\Settings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Klien tipis untuk API Everpro (prepaid). Client Key/Secret disimpan terenkripsi di settings.
 * Token Bearer diminta dari /auth/v1/token dan disimpan sementara di cache sampai hampir kedaluwarsa.
 */
class EverproClient
{
    public function configured(): bool
    {
        return Settings::secret('everpro_client_key') !== null && Settings::secret('everpro_client_secret') !== null;
    }

    /** Sandbox kecuali Owner memilih produksi. */
    public function isTest(): bool
    {
        return Settings::get('everpro_env', 'sandbox') !== 'production';
    }

    public function baseUrl(): string
    {
        if (! $this->isTest()) {
            $url = Settings::get('everpro_production_url');
            if (! $url) {
                throw new BiteshipException('Alamat API produksi Everpro belum diisi. Isi di Toko & Invoice, atau kembali ke mode sandbox.');
            }

            return rtrim($url, '/');
        }

        return rtrim((string) config('erp.everpro_sandbox_url'), '/');
    }

    private function http(?string $token = null): \Illuminate\Http\Client\PendingRequest
    {
        $h = Http::baseUrl($this->baseUrl())->acceptJson()->asJson()->timeout(25);

        return $token ? $h->withToken($token) : $h;
    }

    private function token(bool $fresh = false): string
    {
        $key = Settings::secret('everpro_client_key');
        $secret = Settings::secret('everpro_client_secret');
        if (! $key || ! $secret) {
            throw new BiteshipException('Everpro belum diaktifkan. Owner perlu mengisi Client Key dan Client Secret di Toko & Invoice.');
        }

        $cacheKey = 'everpro_token_'.md5($this->baseUrl().'|'.$key);
        if (! $fresh && ($cached = Cache::get($cacheKey))) {
            return $cached;
        }

        try {
            $res = $this->http()->post('/auth/v1/token', ['client_key' => $key, 'client_secret' => $secret]);
        } catch (ConnectionException) {
            throw new BiteshipException('Tidak bisa terhubung ke Everpro. Coba lagi sebentar lagi.');
        }
        $body = $this->check($res, 'Client Key atau Client Secret Everpro ditolak. Periksa kembali di Toko & Invoice.', 'POST /auth/v1/token');
        $token = $body['data']['token'] ?? null;
        if (! $token) {
            throw new BiteshipException('Everpro tidak mengembalikan token.');
        }
        Cache::put($cacheKey, $token, max(60, (int) ($body['data']['expires'] ?? 3600) - 300));

        return $token;
    }

    /** @return array<string, mixed> */
    private function check(Response $r, ?string $authMessage = null, string $where = ''): array
    {
        $body = $r->json() ?? [];
        $errors = is_array($body['errors'] ?? null) ? $body['errors'] : [];
        $statusText = strtolower((string) ($body['status'] ?? 'success'));
        if ($r->successful() && ! $errors && in_array($statusText, ['success', 'ok'], true)) {
            return $body;
        }
        $msg = $errors[0]['message'] ?? $body['message'] ?? null;
        $where = '[HTTP '.$r->status().($where !== '' ? ' · '.$where : '').']';

        if (in_array($r->status(), [401, 403], true)) {
            // Sertakan pesan asli Everpro dan endpoint-nya supaya penyebabnya (akses belum aktif, kunci salah, dll.) terlihat.
            throw new BiteshipException(trim(($authMessage ?? 'Akses ke Everpro ditolak.').($msg ? ' Pesan Everpro: '.$msg.'.' : '').' '.$where));
        }
        throw new BiteshipException(trim(($msg ? (string) $msg : 'Everpro tidak merespons dengan benar.').' '.$where));
    }

    /** @return array<string, mixed> */
    public function request(string $method, string $path, array $data = [], bool $fresh = false): array
    {
        try {
            $h = $this->http($this->token($fresh));
            $res = $method === 'GET' ? $h->get($path, $data) : $h->post($path, $data);
        } catch (ConnectionException) {
            throw new BiteshipException('Tidak bisa terhubung ke Everpro. Coba lagi sebentar lagi.');
        }
        if ($res->status() === 401 && ! $fresh) {
            return $this->request($method, $path, $data, true); // token kedaluwarsa: minta token baru sekali
        }

        return $this->check($res, null, $method.' '.$path);
    }

    private static function seg(string $v): string
    {
        return rawurlencode($v);
    }

    /** Tes koneksi: saldo akun. */
    public function balance(): array
    {
        return $this->request('GET', '/balance/v1/detail')['data'] ?? [];
    }

    /** Daftar kurir/logistik yang tersedia di akun. Bentuk respons tidak dijamin, jadi dibaca longgar. */
    public function logistics(): array
    {
        $data = $this->request('GET', '/shipment/v1/logistics')['data'] ?? [];
        // Dokumentasi: data = { logistics: [...] }. Daftar polos juga diterima.
        $list = is_array($data) && array_key_exists('logistics', $data) ? $data['logistics'] : $data;

        return is_array($list) ? array_values($list) : [];
    }

    public function rates(array $payload): array
    {
        return $this->request('POST', '/shipment/v2/rates', $payload)['data'] ?? [];
    }

    /**
     * Buat order untuk akun PRABAYAR: POST /shipment/v2/orders (dokumentasi developer.everpro.id/prepaid).
     * Endpoint v1 (dokumentasi halaman utama) khusus pascabayar dan ditolak untuk akun prabayar (HTTP 403).
     */
    public function createOrder(array $payload): array
    {
        return $this->request('POST', '/shipment/v2/orders', $payload);
    }

    public function generateAwb(string $clientOrderNo): array
    {
        return $this->request('POST', '/shipment/v1/orders/'.self::seg($clientOrderNo).'/generate');
    }

    public function awb(string $clientOrderNo): array
    {
        return $this->request('GET', '/shipment/v1/orders/'.self::seg($clientOrderNo).'/awb')['data'] ?? [];
    }

    /** Rincian order (dicoba sebagai cadangan bila endpoint AWB tidak memuat nomor resi). */
    public function detail(string $identifier): array
    {
        return $this->request('GET', '/shipment/v1/orders/'.self::seg($identifier))['data'] ?? [];
    }

    public function labelUrl(string $awb): ?string
    {
        $u = $this->request('GET', '/shipment/v1/orders/'.self::seg($awb).'/label')['data']['url_label_pdf'] ?? null;

        return is_string($u) && $u !== '' ? $u : null;
    }

    public function track(string $awb): array
    {
        return $this->request('GET', '/shipment/v1/orders/'.self::seg($awb).'/track')['data'] ?? [];
    }

    public function cancel(string $identifier, string $reason): void
    {
        $this->request('POST', '/shipment/v1/orders/'.self::seg($identifier).'/cancel', ['cancel_reason' => $reason]);
    }
}
