<?php

return [
    // Owner wajib memakai verifikasi dua langkah (aplikasi authenticator). Sementara dinonaktifkan;
    // ubah ke true (atau set ERP_REQUIRE_OWNER_2FA=true di server) untuk mengaktifkan kembali.
    'require_owner_2fa' => (bool) env('ERP_REQUIRE_OWNER_2FA', false),

    // Alamat resmi ERP. Di produksi, alamat lain (www., domain sementara Hostinger) dialihkan ke sini.
    'canonical_host' => env('ERP_CANONICAL_HOST', 'asyrunsyumus.com'),

    // Alamat API Biteship. API key disimpan terenkripsi di tabel settings (diisi Owner), bukan di sini.
    'biteship_url' => env('BITESHIP_URL', 'https://api.biteship.com'),

    // Alamat API Everpro. Sandbox sudah diketahui; alamat produksi diisi Owner di pengaturan (dari email Everpro).
    'everpro_sandbox_url' => env('EVERPRO_SANDBOX_URL', 'https://client-api-sandbox.everpro.id'),
];
