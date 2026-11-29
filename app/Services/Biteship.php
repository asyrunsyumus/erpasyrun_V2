<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Klien tipis untuk API Biteship. API key disimpan terenkripsi di settings (diisi Owner)
 * dan tidak pernah dikirim ke browser. Awalan key menentukan mode: biteship_test. = uji coba.
 */
class Biteship
{
    public static function setting(string $key): ?string
    {
        return DB::table('settings')->where('key', $key)->value('value');
    }

    public static function saveKey(string $plain): void
    {
        DB::table('settings')->updateOrInsert(
            ['key' => 'biteship_api_key'],
            ['value' => Crypt::encryptString($plain), 'updated_at' => now(), 'created_at' => now()],
        );
    }

    public function key(): ?string
    {
        $raw = self::setting('biteship_api_key');
        if (! $raw) {
            return null;
        }
        try {
            return Crypt::decryptString($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    public function configured(): bool
    {
        return $this->key() !== null;
    }

    public function isTest(): bool
    {
        return str_starts_with((string) $this->key(), 'biteship_test.');
    }

    private function http(): PendingRequest
    {
        $key = $this->key();
        if (! $key) {
            throw new BiteshipException('Biteship belum diaktifkan. Owner perlu mengisi API key di Toko & Invoice.');
        }

        return Http::baseUrl(rtrim((string) config('erp.biteship_url'), '/'))
            ->withHeaders(['authorization' => $key])
            ->acceptJson()
            ->asJson()
            ->timeout(20);
    }

    /** @return array<string, mixed> */
    private function check(Response $r): array
    {
        $body = $r->json() ?? [];
        if ($r->successful() && ($body['success'] ?? true) !== false) {
            return $body;
        }
        $msg = $body['error'] ?? $body['message'] ?? null;
        if ($r->status() === 401 || $r->status() === 403) {
            $msg = 'API key Biteship ditolak. Periksa kembali key di Toko & Invoice.';
        }
        throw new BiteshipException($msg ?: 'Biteship tidak merespons dengan benar (HTTP '.$r->status().').');
    }

    private function send(callable $call): array
    {
        try {
            return $this->check($call($this->http()));
        } catch (\Illuminate\Http\Client\ConnectionException) {
            throw new BiteshipException('Tidak bisa terhubung ke Biteship. Coba lagi sebentar lagi.');
        }
    }

    /** Daftar kurir yang tersedia di akun. Dipakai untuk tes koneksi. */
    public function couriers(): array
    {
        return $this->send(fn (PendingRequest $h) => $h->get('/v1/couriers'))['couriers'] ?? [];
    }

    /** @return list<array<string, mixed>> */
    public function rates(array $payload): array
    {
        return $this->send(fn (PendingRequest $h) => $h->post('/v1/rates/couriers', $payload))['pricing'] ?? [];
    }

    public function createOrder(array $payload): array
    {
        return $this->send(fn (PendingRequest $h) => $h->post('/v1/orders', $payload));
    }
}
