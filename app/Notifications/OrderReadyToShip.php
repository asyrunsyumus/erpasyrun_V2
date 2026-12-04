<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/** Pesanan yang semua kitabnya dari gudang sudah lunas: Tim Gudang bisa langsung packing dan booking kurir. */
class OrderReadyToShip extends Notification
{
    public function __construct(public string $number, public int $orderId) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'order_ready_to_ship',
            'message' => "Order {$this->number} lunas dan semua kitabnya ada di gudang. Silakan packing dan booking kurir.",
            'href' => '/warehouse',
        ];
    }
}
