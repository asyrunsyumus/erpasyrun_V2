<?php

namespace App\Http\Controllers;

use App\Services\Biteship;
use App\Services\BiteshipException;
use App\Services\Shipping\EverproClient;
use App\Services\ShippingService;
use App\Support\Audit;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Pengaturan pengiriman (hanya Owner): saklar penyedia, Biteship, dan Everpro. Kunci tidak pernah dikirim balik ke browser. */
class ShippingSettingsController extends Controller
{
    private const BITESHIP_KEYS = ['biteship_origin_name', 'biteship_origin_phone', 'biteship_origin_address', 'biteship_origin_postal_code', 'biteship_couriers'];

    /** @return array<string, mixed> data untuk halaman pengaturan */
    public static function values(Biteship $api, EverproClient $ev): array
    {
        $bs = fn (string $k) => Settings::get('biteship_'.$k, '') ?? '';
        // Everpro memakai data asal yang sama dengan Biteship sampai Owner mengisinya sendiri.
        $evOr = fn (string $k) => Settings::get('everpro_'.$k) ?? ($bs($k) ?: '');

        return [
            'provider' => Settings::get('shipping_provider', 'biteship') === 'everpro' ? 'everpro' : 'biteship',
            'has_key' => $api->configured(),
            'has_key_test' => $api->hasKey('test'),
            'has_key_live' => $api->hasKey('live'),
            'env' => $api->env(),
            'mode' => $api->configured() ? ($api->isTest() ? 'uji coba' : 'produksi') : null,
            'origin_name' => $bs('origin_name'),
            'origin_phone' => $bs('origin_phone'),
            'origin_address' => $bs('origin_address'),
            'origin_postal_code' => $bs('origin_postal_code'),
            'couriers' => Settings::get('biteship_couriers') ?: ShippingService::DEFAULT_COURIERS,
            'webhook_secret' => Settings::get('biteship_webhook_secret', '') ?? '',
            'webhook_url' => url('/webhooks/biteship'),
            'everpro' => [
                'configured' => $ev->configured(),
                'has_callback_key' => Settings::secret('everpro_callback_key') !== null,
                'env' => Settings::get('everpro_env', 'sandbox'),
                'mode' => $ev->configured() ? ($ev->isTest() ? 'sandbox' : 'produksi') : null,
                'production_url' => Settings::get('everpro_production_url', '') ?? '',
                'origin_name' => $evOr('origin_name'),
                'origin_phone' => $evOr('origin_phone'),
                'origin_address' => $evOr('origin_address'),
                'origin_postal_code' => $evOr('origin_postal_code'),
                'origin_sub_district' => Settings::get('everpro_origin_sub_district', '') ?? '',
                'pkg_length' => (int) Settings::get('everpro_pkg_length', '25'),
                'pkg_width' => (int) Settings::get('everpro_pkg_width', '18'),
                'pkg_height' => (int) Settings::get('everpro_pkg_height', '5'),
                'package_type_id' => (int) Settings::get('everpro_package_type_id', '1'),
                'couriers' => Settings::get('everpro_couriers', '') ?? '',
                'callback_url' => url('/webhooks/everpro'),
            ],
        ];
    }

    /** Saklar penyedia aktif. Kembali ke Biteship selalu boleh selama Biteship masih terisi. */
    public function provider(Request $request, ShippingService $shipping): RedirectResponse
    {
        $d = $request->validate(['provider' => ['required', 'in:biteship,everpro']]);
        if (! $shipping->driver($d['provider'])->configured()) {
            return back()->withErrors(['provider' => $shipping->driver($d['provider'])->label().' belum diisi kuncinya, jadi belum bisa dijadikan penyedia aktif.']);
        }
        Settings::put('shipping_provider', $d['provider']);
        Audit::log('settings.shipping_provider', null, null, ['provider' => $d['provider']]);

        return back()->with('success', 'Penyedia pengiriman aktif: '.$shipping->driver($d['provider'])->label().'. Pengiriman yang sudah dibooking tetap lewat penyedianya masing-masing.');
    }

    // ------------------------------------------------------------ Biteship

    public function update(Request $request, Biteship $api): RedirectResponse
    {
        // Kode kurir: huruf kecil, tanpa spasi ("SiCepat, JNE" → "sicepat,jne").
        if ($request->has('couriers')) {
            $request->merge(['couriers' => $this->normaliseCodes((string) $request->input('couriers'))]);
        }

        $d = $request->validate([
            'api_key' => ['nullable', 'string', 'max:400', 'regex:/^biteship_(test|live)\./'],
            'env' => ['nullable', 'in:test,live'],
            'origin_name' => ['nullable', 'string', 'max:120'],
            'origin_phone' => ['nullable', 'string', 'max:40'],
            'origin_address' => ['nullable', 'string', 'max:500'],
            'origin_postal_code' => ['nullable', 'digits:5'],
            'couriers' => ['nullable', 'string', 'max:200', 'regex:/^[a-z0-9_,\-]*$/'],
        ], [
            'api_key.regex' => 'API key harus diawali biteship_test. atau biteship_live.',
            'origin_postal_code.digits' => 'Kode pos harus 5 angka.',
            'couriers.regex' => 'Isi dengan kode kurir yang dipisah koma, mis. jne,sicepat. Klik Tes koneksi untuk melihat kode yang tersedia.',
        ]);

        foreach (self::BITESHIP_KEYS as $k) {
            Settings::put($k, $d[Str::after($k, 'biteship_')] ?? null);
        }
        // Key kosong = pertahankan yang tersimpan. Kunci uji coba dan produksi disimpan terpisah.
        if (! empty($d['api_key'])) {
            Biteship::saveKey(trim($d['api_key']));
        }
        // Pindah mode hanya ke mode yang kuncinya sudah ada.
        if (! empty($d['env']) && $d['env'] !== $api->env()) {
            if (! $api->hasKey($d['env'])) {
                return back()->withErrors(['env' => 'Kunci '.($d['env'] === 'live' ? 'produksi' : 'uji coba').' belum diisi, jadi belum bisa dipakai.']);
            }
            Settings::put('biteship_env', $d['env']);
        }
        // Rahasia webhook dibuat sekali, otomatis.
        if (! Settings::get('biteship_webhook_secret')) {
            Settings::put('biteship_webhook_secret', Str::random(40));
        }
        Audit::log('settings.biteship', null, null, ['key_changed' => ! empty($d['api_key']), 'env' => $api->env()] + collect($d)->except('api_key')->all());

        return back()->with('success', 'Pengaturan pengiriman disimpan.');
    }

    public function test(Biteship $api): RedirectResponse
    {
        try {
            $couriers = $api->couriers();
        } catch (BiteshipException $e) {
            return back()->withErrors(['biteship' => $e->getMessage()]);
        }
        $codes = collect($couriers)->pluck('courier_code')->filter()->unique()->values();
        $n = count($couriers);

        return back()->with('success', "Terhubung ke Biteship (mode ".($api->isTest() ? 'uji coba' : 'produksi')."). {$n} kurir tersedia di akun."
            .($codes->isNotEmpty() ? ' Kode kurir: '.$codes->implode(', ').'.' : ''));
    }

    // ------------------------------------------------------------ Everpro

    public function updateEverpro(Request $request): RedirectResponse
    {
        if ($request->has('couriers')) {
            $request->merge(['couriers' => $this->normaliseCodes((string) $request->input('couriers'))]);
        }

        $d = $request->validate([
            'client_key' => ['nullable', 'string', 'max:400'],
            'client_secret' => ['nullable', 'string', 'max:400'],
            'callback_key' => ['nullable', 'string', 'max:400'],
            'env' => ['required', 'in:sandbox,production'],
            'production_url' => ['nullable', 'required_if:env,production', 'url', 'max:200', 'regex:#^https://#i'],
            'origin_name' => ['nullable', 'string', 'max:120'],
            'origin_phone' => ['nullable', 'string', 'max:40'],
            'origin_address' => ['nullable', 'string', 'max:500'],
            'origin_postal_code' => ['nullable', 'digits:5'],
            'origin_sub_district' => ['nullable', 'string', 'max:120'],
            'pkg_length' => ['required', 'integer', 'min:1', 'max:200'],
            'pkg_width' => ['required', 'integer', 'min:1', 'max:200'],
            'pkg_height' => ['required', 'integer', 'min:1', 'max:200'],
            'package_type_id' => ['required', 'integer', 'min:1', 'max:7'],
            'couriers' => ['nullable', 'string', 'max:200', 'regex:/^[a-z0-9_,\-]*$/'],
        ], [
            'origin_postal_code.digits' => 'Kode pos harus 5 angka.',
            'production_url.required_if' => 'Isi alamat API produksi dari email Everpro, atau pilih mode sandbox.',
            'production_url.regex' => 'Alamat API produksi harus diawali https://',
            'couriers.regex' => 'Isi dengan kode logistik yang dipisah koma, atau kosongkan untuk semua kurir.',
        ]);

        foreach (['env', 'production_url', 'origin_name', 'origin_phone', 'origin_address', 'origin_postal_code', 'origin_sub_district', 'pkg_length', 'pkg_width', 'pkg_height', 'package_type_id', 'couriers'] as $k) {
            Settings::put('everpro_'.$k, isset($d[$k]) ? (string) $d[$k] : null);
        }
        // Rahasia kosong = pertahankan yang tersimpan.
        foreach (['client_key', 'client_secret', 'callback_key'] as $k) {
            if (! empty($d[$k])) {
                Settings::putSecret('everpro_'.$k, trim($d[$k]));
            }
        }
        Audit::log('settings.everpro', null, null, ['secrets_changed' => array_values(array_filter(['client_key', 'client_secret', 'callback_key'], fn ($k) => ! empty($d[$k])))] + collect($d)->except(['client_key', 'client_secret', 'callback_key'])->all());

        return back()->with('success', 'Pengaturan Everpro disimpan.');
    }

    /** Tes koneksi Everpro: meminta token lalu membaca saldo. */
    public function testEverpro(EverproClient $api): RedirectResponse
    {
        try {
            $b = $api->balance();
        } catch (BiteshipException $e) {
            return back()->withErrors(['everpro' => $e->getMessage()]);
        }
        $cash = isset($b['cash']) ? ' Saldo: Rp '.number_format((float) $b['cash'], 0, ',', '.').'.' : '';

        // Daftar kurir dari Everpro. Gagal di sini tidak membatalkan tes koneksi yang sudah berhasil.
        $names = '';
        try {
            $list = collect($api->logistics())->map(function ($l) {
                if (! is_array($l)) {
                    return is_string($l) ? $l : null;
                }
                $code = $l['logistic_code'] ?? $l['code'] ?? null;
                $name = $l['logistic_name'] ?? $l['name'] ?? null;

                return $code && $name && strcasecmp((string) $code, (string) $name) !== 0 ? "{$name} ({$code})" : ($name ?: $code);
            })->filter()->unique()->values();
            $names = $list->isNotEmpty() ? ' Kurir tersedia ('.$list->count().'): '.$list->implode(', ').'.' : '';
        } catch (BiteshipException) {
            // dibiarkan
        }

        return back()->with('success', 'Terhubung ke Everpro (mode '.($api->isTest() ? 'sandbox' : 'produksi').').'.$cash.$names);
    }

    private function normaliseCodes(string $raw): string
    {
        return collect(explode(',', $raw))->map(fn ($c) => strtolower(preg_replace('/\s+/', '', $c)))->filter()->unique()->implode(',');
    }
}
