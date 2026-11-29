<?php

namespace App\Http\Controllers;

use App\Services\Biteship;
use App\Services\BiteshipException;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Pengaturan Biteship (hanya Owner). API key tidak pernah dikirim balik ke browser. */
class ShippingSettingsController extends Controller
{
    private const KEYS = ['biteship_origin_name', 'biteship_origin_phone', 'biteship_origin_address', 'biteship_origin_postal_code', 'biteship_couriers'];

    /** @return array<string, mixed> data untuk halaman pengaturan */
    public static function values(Biteship $api): array
    {
        return [
            'has_key' => $api->configured(),
            'mode' => $api->configured() ? ($api->isTest() ? 'uji coba' : 'produksi') : null,
            'origin_name' => Biteship::setting('biteship_origin_name') ?? '',
            'origin_phone' => Biteship::setting('biteship_origin_phone') ?? '',
            'origin_address' => Biteship::setting('biteship_origin_address') ?? '',
            'origin_postal_code' => Biteship::setting('biteship_origin_postal_code') ?? '',
            'couriers' => Biteship::setting('biteship_couriers') ?: \App\Services\ShippingService::DEFAULT_COURIERS,
            'webhook_secret' => Biteship::setting('biteship_webhook_secret') ?? '',
            'webhook_url' => url('/webhooks/biteship'),
        ];
    }

    public function update(Request $request): RedirectResponse
    {
        // Kode kurir: huruf kecil, tanpa spasi ("SiCepat, JNE" → "sicepat,jne").
        if ($request->has('couriers')) {
            $request->merge(['couriers' => collect(explode(',', (string) $request->input('couriers')))
                ->map(fn ($c) => strtolower(preg_replace('/\s+/', '', $c)))->filter()->unique()->implode(',')]);
        }

        $d = $request->validate([
            'api_key' => ['nullable', 'string', 'max:400', 'regex:/^biteship_(test|live)\./'],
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

        foreach (self::KEYS as $k) {
            $field = Str::after($k, 'biteship_');
            DB::table('settings')->updateOrInsert(['key' => $k], ['value' => $d[$field] ?? null, 'updated_at' => now(), 'created_at' => now()]);
        }
        // Key kosong = pertahankan yang tersimpan.
        if (! empty($d['api_key'])) {
            Biteship::saveKey($d['api_key']);
        }
        // Rahasia webhook dibuat sekali, otomatis.
        if (! Biteship::setting('biteship_webhook_secret')) {
            DB::table('settings')->updateOrInsert(['key' => 'biteship_webhook_secret'], ['value' => Str::random(40), 'updated_at' => now(), 'created_at' => now()]);
        }
        Audit::log('settings.biteship', null, null, ['key_changed' => ! empty($d['api_key'])] + collect($d)->except('api_key')->all());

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

        return back()->with('success', "Terhubung ke Biteship (mode {$this->mode($api)}). {$n} kurir tersedia di akun."
            .($codes->isNotEmpty() ? ' Kode kurir: '.$codes->implode(', ').'.' : ''));
    }

    private function mode(Biteship $api): string
    {
        return $api->isTest() ? 'uji coba' : 'produksi';
    }
}
