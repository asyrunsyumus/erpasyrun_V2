<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Maktabah extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = ['name', 'area', 'phone', 'whatsapp', 'notes', 'gmaps_url'];

    public function products(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Product::class, 'primary_maktabah_id');
    }

    /** Awalan nama untuk supplier Indonesia, mis. "(Indo) Al Wadi". Kitab dari supplier ini tidak masuk daftar belanja Mesir. */
    public const INDO_PREFIX = '(indo)';

    public static function isIndoName(?string $name): bool
    {
        return $name !== null && str_starts_with(mb_strtolower(trim($name)), self::INDO_PREFIX);
    }

    public function isIndo(): bool
    {
        return self::isIndoName($this->name);
    }

    /** Alasan tidak boleh dihapus, atau null bila aman. */
    public function deletionBlocker(): ?string
    {
        if (Product::where('primary_maktabah_id', $this->id)->exists()) {
            return 'Maktabah ini masih menjadi toko utama beberapa kitab. Pindahkan dulu kitabnya ke maktabah lain.';
        }
        if (\DB::table('purchases')->where('maktabah_id', $this->id)->exists()) {
            return 'Maktabah ini sudah punya riwayat belanja, jadi tidak boleh dihapus.';
        }

        return null;
    }
}
