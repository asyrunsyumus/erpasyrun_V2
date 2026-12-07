<?php

namespace App\Enums;

enum OrderStatus: string
{
    case MenungguBayar = 'menunggu_bayar';
    case BelanjaMesir = 'belanja_mesir';
    case BelanjaIndo = 'belanja_indo';
    case PerjalananIndo = 'perjalanan_indo';
    case MenungguBagasi = 'menunggu_bagasi';
    case DalamBagasi = 'dalam_bagasi';
    case SiapPacking = 'siap_packing';
    case Selesai = 'selesai';
    case MenungguPembatalan = 'menunggu_pembatalan';
    case Dibatalkan = 'dibatalkan';

    public function label(): string
    {
        return match ($this) {
            self::MenungguBayar => 'Menunggu bayar',
            self::BelanjaMesir => 'Belanja di Mesir',
            self::BelanjaIndo => 'Belanja di Indo',
            self::PerjalananIndo => 'Dalam perjalanan (Indo)',
            self::MenungguBagasi => 'Menunggu bagasi',
            self::DalamBagasi => 'Dalam perjalanan',
            self::SiapPacking => 'Siap packing',
            self::Selesai => 'Selesai',
            self::MenungguPembatalan => 'Menunggu persetujuan batal',
            self::Dibatalkan => 'Dibatalkan',
        };
    }

    /** Penjelasan singkat untuk kotak info di halaman detail: apa yang ditunggu & oleh siapa. */
    public function waitingFor(): string
    {
        return match ($this) {
            self::MenungguBayar => 'Menunggu pembeli membayar. Setelah uang masuk, tekan Tandai lunas — kitab yang perlu dibeli langsung masuk daftar belanja Tim Mesir.',
            self::BelanjaMesir => 'Tim Mesir sedang membelikan kitab. Tidak ada yang perlu dilakukan Admin.',
            self::BelanjaIndo => 'Kitab dari supplier Indonesia. Admin atau Owner memesannya di menu Belanja Indo, lalu menandai sudah dipesan.',
            self::PerjalananIndo => 'Pesanan ke supplier Indonesia sudah dipesan. Menunggu Tim Gudang mengonfirmasi barang sampai.',
            self::MenungguBagasi => 'Semua kitab sudah terbeli. Menunggu Owner membuat jadwal bagasi.',
            self::DalamBagasi => 'Kitab sedang dalam perjalanan dari Mesir. Menunggu Tim Gudang mengonfirmasi barang diterima.',
            self::SiapPacking => 'Semua kitab sudah di gudang. Menunggu Tim Gudang packing. Pastikan resi sudah diunggah.',
            self::Selesai => 'Pesanan sudah dipacking dan diserahkan ke ekspedisi.',
            self::MenungguPembatalan => 'Pengajuan pembatalan sedang menunggu keputusan.',
            self::Dibatalkan => 'Pesanan dibatalkan.',
        };
    }

    /** Urutan langkah untuk indikator di halaman detail. */
    public static function steps(bool $egypt = true, bool $indo = false): array
    {
        return array_values(array_filter([
            self::MenungguBayar,
            $egypt ? self::BelanjaMesir : null,
            $egypt ? self::MenungguBagasi : null,
            $egypt ? self::DalamBagasi : null,
            $indo ? self::BelanjaIndo : null,
            $indo ? self::PerjalananIndo : null,
            self::SiapPacking,
            self::Selesai,
        ]));
    }
}
