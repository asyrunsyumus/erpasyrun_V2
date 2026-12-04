<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Shipment extends Model
{
    protected $fillable = [
        'order_id', 'provider', 'courier_company', 'courier_type', 'shipment_type', 'pickup_at', 'service_name', 'price',
        'biteship_order_id', 'tracking_id', 'waybill_id', 'label_url', 'status', 'is_test', 'created_by',
    ];

    protected function casts(): array
    {
        return ['is_test' => 'boolean', 'pickup_at' => 'datetime'];
    }

    /** Jadwal jemput untuk ditampilkan, dalam WIB (disimpan sebagai waktu aplikasi/UTC). */
    protected function pickupLabel(): Attribute
    {
        return Attribute::get(fn () => $this->pickup_at?->copy()->setTimezone('Asia/Jakarta')->locale('id')->translatedFormat('j M Y, H.i').' WIB');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
