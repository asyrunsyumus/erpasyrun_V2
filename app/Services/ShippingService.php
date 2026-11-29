<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\User;
use App\Support\Audit;

/** Cek ongkir dan booking pengiriman Biteship untuk satu pesanan. */
class ShippingService
{
    public const DEFAULT_COURIERS = 'jne,sicepat,anteraja,jnt';

    public function __construct(private Biteship $api) {}

    /** Bisa cek ongkir selama pesanan masih aktif. */
    public function canQuote(Order $order): bool
    {
        return ! in_array($order->status, [OrderStatus::Dibatalkan, OrderStatus::MenungguPembatalan, OrderStatus::Selesai], true)
            && ! Shipment::where('order_id', $order->id)->exists();
    }

    /** Booking hanya saat barang siap dipacking dan sudah lunas, agar kurir tidak datang terlalu cepat. */
    public function canBook(Order $order): bool
    {
        return $this->canQuote($order) && $order->status === OrderStatus::SiapPacking && $order->payment_status === 'paid';
    }

    /** @return list<array{name:string, value:int, quantity:int, weight:int}> */
    private function items(Order $order): array
    {
        $order->loadMissing('items.product');
        $items = [];
        foreach ($order->items as $i) {
            $weight = (int) $i->product->weight_grams;
            if ($weight < 1) {
                throw new BiteshipException("Berat kitab \"{$i->product->title_latin}\" belum diisi. Lengkapi dulu di menu Produk.");
            }
            $items[] = ['name' => $i->product->title_latin, 'value' => (int) $i->unit_price, 'quantity' => (int) $i->qty, 'weight' => $weight];
        }

        return $items;
    }

    private function originPostal(): int
    {
        $postal = preg_replace('/\D/', '', (string) Biteship::setting('biteship_origin_postal_code'));
        if ($postal === '') {
            throw new BiteshipException('Alamat asal pengiriman belum diisi. Owner mengisinya di Toko & Invoice.');
        }

        return (int) $postal;
    }

    private function destinationPostal(Customer $customer): int
    {
        $postal = preg_replace('/\D/', '', (string) $customer->kode_pos);
        if ($postal === '') {
            throw new BiteshipException("Kode pos {$customer->name} belum diisi. Lengkapi dulu di menu Customer.");
        }

        return (int) $postal;
    }

    /** @return list<array<string, mixed>> opsi kurir yang sudah dirapikan, termurah dulu */
    private function fetchRates(int $destinationPostal, array $items): array
    {
        $pricing = $this->api->rates([
            'origin_postal_code' => $this->originPostal(),
            'destination_postal_code' => $destinationPostal,
            'couriers' => Biteship::setting('biteship_couriers') ?: self::DEFAULT_COURIERS,
            'items' => $items,
        ]);

        $out = array_map(fn ($p) => [
            'company' => $p['courier_code'] ?? $p['company'] ?? '',
            'courier_name' => $p['courier_name'] ?? '',
            'type' => $p['courier_service_code'] ?? $p['type'] ?? '',
            'service_name' => $p['courier_service_name'] ?? '',
            'duration' => $p['duration'] ?? '',
            'price' => (int) ($p['price'] ?? 0),
        ], $pricing);
        usort($out, fn ($a, $b) => $a['price'] <=> $b['price']);

        return $out;
    }

    /**
     * Cek ongkir untuk order yang BELUM dibuat (dari form Order baru).
     *
     * @param  list<array{product_id:int, qty:int, weight_grams?:int|null}>  $lines
     * @return list<array<string, mixed>>
     */
    public function quote(Customer $customer, array $lines): array
    {
        $this->ensureConfigured();
        $postal = $this->destinationPostal($customer);

        $products = Product::whereIn('id', array_column($lines, 'product_id'))->get()->keyBy('id');
        $items = [];
        foreach ($lines as $l) {
            $p = $products[$l['product_id']] ?? null;
            if (! $p) {
                throw new BiteshipException('Ada kitab yang tidak ditemukan. Muat ulang halaman lalu coba lagi.');
            }
            // Berat dari master; bila belum ada, pakai berat yang diisi di form order.
            $weight = (int) ($p->weight_grams ?: ($l['weight_grams'] ?? 0));
            if ($weight < 1) {
                throw new BiteshipException("Berat kitab \"{$p->title_latin}\" belum diisi.");
            }
            $price = $customer->type === 'reseller' ? $p->price_reseller : $p->price_regular;
            $items[] = ['name' => $p->title_latin, 'value' => (int) $price, 'quantity' => (int) $l['qty'], 'weight' => $weight];
        }

        return $this->fetchRates($postal, $items);
    }

    private function ensureConfigured(): void
    {
        if (! $this->api->configured()) {
            throw new BiteshipException('Biteship belum diaktifkan. Owner perlu mengisi API key di Toko & Invoice.');
        }
    }

    /** @return list<array<string, mixed>> opsi kurir, termurah dulu */
    public function rates(Order $order): array
    {
        abort_unless($this->canQuote($order), 409);
        $this->ensureConfigured();
        $order->loadMissing('customer');

        return $this->fetchRates($this->destinationPostal($order->customer), $this->items($order));
    }

    public function book(Order $order, string $company, string $type, User $user): Shipment
    {
        abort_unless($this->canBook($order), 409);
        $this->ensureConfigured();
        $order->loadMissing('customer');
        $c = $order->customer;

        if (! $c->phone) {
            throw new BiteshipException("Nomor telepon {$c->name} belum diisi. Kurir butuh nomor penerima.");
        }
        $address = trim(implode(', ', array_filter([$c->address, $c->kelurahan, $c->kecamatan, $c->city, $c->kode_pos])));
        if ($address === '') {
            throw new BiteshipException("Alamat {$c->name} belum diisi.");
        }
        $originName = Biteship::setting('biteship_origin_name');
        $originPhone = Biteship::setting('biteship_origin_phone');
        $originAddress = Biteship::setting('biteship_origin_address');
        if (! $originName || ! $originPhone || ! $originAddress) {
            throw new BiteshipException('Data asal pengiriman belum lengkap. Owner mengisinya di Toko & Invoice.');
        }

        $res = $this->api->createOrder([
            'origin_contact_name' => $originName,
            'origin_contact_phone' => $originPhone,
            'origin_address' => $originAddress,
            'origin_postal_code' => $this->originPostal(),
            'destination_contact_name' => $c->name,
            'destination_contact_phone' => $c->phone,
            'destination_address' => $address,
            'destination_postal_code' => $this->destinationPostal($c),
            'courier_company' => $company,
            'courier_type' => $type,
            'delivery_type' => 'now',
            'reference_id' => $order->number,
            'order_note' => "Pesanan {$order->number}",
            'items' => $this->items($order),
        ]);

        $shipment = Shipment::create([
            'order_id' => $order->id,
            'courier_company' => $company,
            'courier_type' => $type,
            'service_name' => ($res['courier']['company'] ?? $company).' '.($res['courier']['type'] ?? $type),
            'price' => (int) ($res['price'] ?? 0),
            'biteship_order_id' => $res['id'] ?? null,
            'tracking_id' => $res['courier']['tracking_id'] ?? null,
            'waybill_id' => $res['courier']['waybill_id'] ?? null,
            'status' => $res['status'] ?? 'confirmed',
            'is_test' => $this->api->isTest(),
            'created_by' => $user->id,
        ]);
        Audit::log('shipping.book', $order, null, ['courier' => $company, 'type' => $type, 'waybill' => $shipment->waybill_id, 'price' => $shipment->price]);

        return $shipment;
    }
}
