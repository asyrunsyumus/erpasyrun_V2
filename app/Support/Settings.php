<?php

namespace App\Support;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Akses tipis ke tabel settings. Nilai rahasia disimpan terenkripsi dan tidak pernah dikirim ke browser. */
class Settings
{
    public static function get(string $key, ?string $default = null): ?string
    {
        $v = DB::table('settings')->where('key', $key)->value('value');

        return ($v === null || $v === '') ? $default : (string) $v;
    }

    public static function put(string $key, ?string $value): void
    {
        DB::table('settings')->updateOrInsert(['key' => $key], ['value' => $value, 'updated_at' => now(), 'created_at' => now()]);
    }

    public static function putSecret(string $key, string $plain): void
    {
        self::put($key, Crypt::encryptString($plain));
    }

    public static function secret(string $key): ?string
    {
        $raw = self::get($key);
        if ($raw === null) {
            return null;
        }
        try {
            return Crypt::decryptString($raw);
        } catch (\Throwable) {
            return null;
        }
    }
}
