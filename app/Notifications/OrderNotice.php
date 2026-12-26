<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/** Pemberitahuan untuk Owner/Admin: kitab kosong atau batal di Mesir. */
class OrderNotice extends Notification
{
    public function __construct(public string $kind, public string $message, public ?int $orderId = null, public string $href = '/purchases') {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'kind' => $this->kind,
            'message' => $this->message,
            'order_id' => $this->orderId, // dipakai untuk membersihkan notifikasi saat order dihapus permanen
            'href' => $this->orderId ? "/orders/{$this->orderId}" : $this->href,
        ];
    }
}
