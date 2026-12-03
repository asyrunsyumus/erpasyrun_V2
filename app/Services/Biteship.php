<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use App\Support\Settings;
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

    /** Mode sebuah kunci dari awalannya: biteship_live. = produksi, selain itu uji coba. */
    public static function envOfKey(string $plain): string
    {
        return str_starts_with($plain, 'biteship_live.') ? 'live' : 'test';
    }

    /** Kunci uji coba dan produksi disimpan terpisah (terenkripsi), jadi pindah mode tidak menghilangkan salah satunya. */
    public static function saveKey(string $plain): string
    {
        $env = self::envOfKey($plain);
        Settings::putSecret('biteship_api_key_'.$env, $plain);
        if (! in_array(Settings::get('biteship_env'), ['test', 'live'], true)) {
            // Mode awal: mode kunci tunggal lama bila ada (agar menambah kunci produksi tidak memindahkan mode
            // sendiri), selain itu mode kunci pertama.
            $legacy = Settings::secret('biteship_api_key');
            Settings::put('biteship_env', $legacy ? self::envOfKey($legacy) : $env);
        }

        return $env;
    }

    /** Kunci untuk satu mode. Kunci tunggal dari versi lama dibaca sesuai awalannya. */
    public function keyFor(string $env): ?string
    {
        $k = Settings::secret('biteship_api_key_'.$env);
        if ($k) {
            return $k;
        }
        $legacy = Settings::secret('biteship_api_key');

        return $legacy && self::envOfKey($legacy) === $env ? $legacy : null;
    }

    public function hasKey(string $env): bool
    {
        return $this->keyFor($env) !== null;
    }

    /** Mode yang dipakai sekarang: 'test' atau 'live'. */
    public function env(): string
    {
        $e = Settings::get('biteship_env');
        if (in_array($e, ['test', 'live'], true)) {
            return $e;
        }
        $legacy = Settings::secret('biteship_api_key');

        return $legacy ? self::envOfKey($legacy) : 'test';
    }

    public function key(): ?string
    {
        return $this->keyFor($this->env());
    }

    public function configured(): bool
    {
        return $this->key() !== null;
    }

    public function isTest(): bool
    {
        return $this->env() === 'test';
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
