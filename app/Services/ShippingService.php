<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Shipping\BiteshipDriver;
use App\Services\Shipping\EverproDriver;
use App\Services\Shipping\ShippingDriver;
use App\Support\Audit;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Cek ongkir, booking, pembatalan, dan resi untuk satu pesanan. Penyedia aktif (Biteship atau Everpro)
 * dipilih Owner di pengaturan; pengiriman lama tetap dilayani penyedianya masing-masing.
 */
class ShippingService
{
    public const DEFAULT_COURIERS = BiteshipDriver::DEFAULT_COURIERS;

    /** Catatan untuk kurir di setiap resi. */
    public const COURIER_NOTE = 'Mohon Tidak Dibanting';

    /** Status "dibatalkan" dari berbagai penyedia; pengiriman seperti ini tidak lagi dianggap aktif. */
    public const CANCELED = ['CANCELED', 'CANCELLED', 'canceled', 'cancelled'];

    /** Catatan dari booking terakhir (mis. nomor resi belum tersedia dan alasannya), untuk ditampilkan ke pengguna. */
    public ?string $notice = null;

    public function __construct(private BiteshipDriver $biteship, private EverproDriver $everpro) {}

    // ---------------------------------------------------------------- penyedia

    public function activeKey(): string
    {
        return Settings::get('shipping_provider', 'biteship') === 'everpro' ? 'everpro' : 'biteship';
    }

    public function driver(?string $key = null): ShippingDriver
    {
        return ($key ?? $this->activeKey()) === 'everpro' ? $this->everpro : $this->biteship;
    }

    public function enabled(): bool
    {
        return $this->driver()->configured();
    }

    // ---------------------------------------------------------------- aturan

    public function activeShipment(Order $order): ?Shipment
    {
        return Shipment::where('order_id', $order->id)->whereNotIn('status', self::CANCELED)->latest('id')->first();
    }

    /** Pengiriman terakhir (termasuk yang dibatalkan), untuk ditampilkan di halaman order. */
    public function latestShipment(Order $order): ?Shipment
    {
        return Shipment::where('order_id', $order->id)->latest('id')->first();
    }

    /** Bisa cek ongkir selama pesanan masih aktif dan belum punya pengiriman aktif. */
    public function canQuote(Order $order): bool
    {
        return ! in_array($order->status, [OrderStatus::Dibatalkan, OrderStatus::MenungguPembatalan, OrderStatus::Selesai], true)
            && $this->activeShipment($order) === null;
    }

    /** Booking hanya saat barang siap dipacking dan sudah lunas, agar kurir tidak datang terlalu cepat. */
    public function canBook(Order $order): bool
    {
        return $this->canQuote($order) && $order->status === OrderStatus::SiapPacking && $order->payment_status === 'paid';
    }

    private function ensureConfigured(): ShippingDriver
    {
        $d = $this->driver();
        if (! $d->configured()) {
            throw new BiteshipException("{$d->label()} belum diaktifkan. Owner perlu mengisi kuncinya di Toko & Invoice.");
        }

        return $d;
    }

    // ---------------------------------------------------------------- konteks

    /** @return array<string, mixed> */
    private function destination(Customer $c): array
    {
        return [
            'name' => $c->name,
            'phone' => (string) $c->phone,
            'address' => trim(implode(', ', array_filter([$c->address, $c->kelurahan, $c->kecamatan, $c->city, $c->kode_pos]))),
            'kelurahan' => $c->kelurahan,
            'kecamatan' => $c->kecamatan,
            'city' => $c->city,
            'postal_code' => $c->kode_pos,
        ];
    }

    /** @return array<string, mixed> */
    private function contextForOrder(Order $order): array
    {
        $order->loadMissing('customer', 'items.product');
        $items = [];
        foreach ($order->items as $i) {
            $weight = (int) $i->product->weight_grams;
            if ($weight < 1) {
                throw new BiteshipException("Berat kitab \"{$i->product->title_latin}\" belum diisi. Lengkapi dulu di menu Produk.");
            }
            $items[] = ['name' => $i->product->title_latin, 'value' => (int) $i->unit_price, 'quantity' => (int) $i->qty, 'weight_grams' => $weight];
        }

        // Nama produk di resi dibuat driver dari daftar kitab + jumlahnya; catatan untuk kurir selalu sama.
        return ['reference' => $order->number, 'note' => self::COURIER_NOTE, 'destination' => $this->destination($order->customer), 'items' => $items];
    }

    // ---------------------------------------------------------------- cek ongkir

    /** @return list<array<string, mixed>> opsi kurir untuk order yang sudah ada, termurah dulu */
    public function rates(Order $order): array
    {
        abort_unless($this->canQuote($order), 409);

        return $this->sorted($this->ensureConfigured()->rates($this->contextForOrder($order)));
    }

    /**
     * Cek ongkir untuk order yang BELUM dibuat (dari form Order baru).
     *
     * @param  list<array{product_id:int, qty:int, weight_grams?:int|null}>  $lines
     * @return list<array<string, mixed>>
     */
    public function quote(Customer $customer, array $lines): array
    {
        $driver = $this->ensureConfigured();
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
            $price = $p->priceFor($customer->type);
            $items[] = ['name' => $p->title_latin, 'value' => (int) $price, 'quantity' => (int) $l['qty'], 'weight_grams' => $weight];
        }

        return $this->sorted($driver->rates(['reference' => '', 'note' => '', 'destination' => $this->destination($customer), 'items' => $items]));
    }

    /** @param list<array<string, mixed>> $rates */
    private function sorted(array $rates): array
    {
        usort($rates, fn ($a, $b) => $a['price'] <=> $b['price']);

        return $rates;
    }

    // ---------------------------------------------------------------- booking

    /**
     * Booking oleh Tim Gudang: ekspedisi sama dengan yang dipilih saat order dibuat (kecuali Gudang memilih ulang
     * karena order belum punya pilihan), serah Drop atau Pickup (dengan jadwal jemput).
     */
    public function bookForWarehouse(Order $order, string $mode, ?\DateTimeInterface $pickupAt, ?array $courier, User $user): Shipment
    {
        $company = $courier['company'] ?? $order->courier_company;
        $type = $courier['type'] ?? $order->courier_type;
        if (! $company || ! $type) {
            throw new BiteshipException('Order ini belum punya pilihan ekspedisi. Pilih kurir dari daftar ongkir.');
        }

        return $this->book($order, $company, $type, $user, $mode === 'pickup' ? 'pickup' : 'drop', $mode === 'pickup' ? $pickupAt : null);
    }

    public function book(Order $order, string $company, string $type, User $user, string $mode = 'drop', ?\DateTimeInterface $pickupAt = null): Shipment
    {
        abort_unless($this->canBook($order), 409);
        $driver = $this->ensureConfigured();
        $ctx = $this->contextForOrder($order);

        $d = $ctx['destination'];
        if (trim($d['phone']) === '') {
            throw new BiteshipException("Nomor telepon {$d['name']} belum diisi. Kurir butuh nomor penerima.");
        }
        if (trim($d['address']) === '') {
            throw new BiteshipException("Alamat {$d['name']} belum diisi.");
        }

        // Referensi unik per booking: Everpro tidak mengizinkan nomor yang pernah dibatalkan dipakai lagi.
        $attempt = Shipment::where('order_id', $order->id)->where('provider', $driver->key())->count();
        $ctx['order_number'] = $order->number;
        $ctx['reference'] = $attempt === 0 ? $order->number : $order->number.'-R'.($attempt + 1);

        $r = $driver->book($ctx, $company, $type, ['mode' => $mode, 'pickup_at' => $pickupAt]);
        $this->notice = $r['notice'] ?? null;
        if ($this->notice) {
            \Illuminate\Support\Facades\Log::warning('shipping.awb_pending', ['provider' => $driver->key(), 'order' => $order->number, 'reference' => $ctx['reference'], 'alasan' => $this->notice]);
        }

        $shipment = Shipment::create([
            'order_id' => $order->id,
            'provider' => $driver->key(),
            'courier_company' => $r['company'] ?? $company,
            'courier_type' => $type,
            'shipment_type' => $mode,
            // Disimpan dalam zona waktu aplikasi; ditampilkan kembali dalam WIB.
            'pickup_at' => $mode === 'pickup' && $pickupAt ? \Illuminate\Support\Carbon::instance($pickupAt)->setTimezone(config('app.timezone')) : null,
            'service_name' => $r['service_name'],
            'price' => $r['price'],
            'biteship_order_id' => $r['provider_order_id'],
            'tracking_id' => $r['tracking_id'],
            'waybill_id' => $r['waybill_id'],
            'status' => $r['status'],
            'is_test' => $driver->isTest(),
            'created_by' => $user->id,
        ]);
        Audit::log('shipping.book', $order, null, ['provider' => $driver->key(), 'courier' => $shipment->courier_company, 'type' => $type, 'waybill' => $shipment->waybill_id, 'price' => $shipment->price]);

        $this->attachLabel($shipment, $user);

        return $shipment;
    }

    // ---------------------------------------------------------------- resi, status, pembatalan

    /**
     * Ambil resi PDF dari penyedia (bila didukung) dan simpan seperti resi yang diunggah manual,
     * sehingga Tim Gudang langsung bisa mencetaknya. Tidak melempar error: gagal berarti belum tersedia.
     */
    public function attachLabel(Shipment $shipment, ?User $by = null): bool
    {
        try {
            $pdf = $this->driver($shipment->provider)->fetchLabel($shipment);
        } catch (BiteshipException) {
            return false;
        }
        if (! $pdf) {
            return false;
        }

        $path = 'shipping-labels/'.Str::uuid().'.pdf';
        Storage::disk('local')->put($path, $pdf);
        $existing = DB::table('shipping_labels')->where('order_id', $shipment->order_id)->first();
        // Resi baru belum pernah diunduh (penanda "sudah diunduh" ikut dihapus).
        $row = ['file_path' => $path, 'original_name' => 'resi-'.$shipment->waybill_id.'.pdf', 'uploaded_by' => $by?->id ?? $shipment->created_by, 'updated_at' => now(), 'downloaded_at' => null, 'downloaded_by' => null, 'sent_at' => null, 'sent_by' => null];
        if ($existing) {
            Storage::disk('local')->delete($existing->file_path);
            DB::table('shipping_labels')->where('id', $existing->id)->update($row);
        } else {
            DB::table('shipping_labels')->insert($row + ['order_id' => $shipment->order_id, 'created_at' => now()]);
        }

        return true;
    }

    /** Pengiriman Everpro yang menunggu resi (biasanya belum dibayar di web Everpro). */
    public function waitingForWaybill(): \Illuminate\Support\Collection
    {
        return Shipment::with('order')->where('provider', 'everpro')->whereNull('waybill_id')
            ->whereNotIn('status', self::CANCELED)->where('created_at', '>=', now()->subDays(5))
            ->whereHas('order', fn ($q) => $q->whereNotIn('status', [OrderStatus::Dibatalkan->value, OrderStatus::MenungguPembatalan->value, OrderStatus::Selesai->value]))
            ->oldest('id')->limit(12)->get();
    }

    /**
     * Cek otomatis (dipanggil berkala dari halaman yang terbuka): pengiriman yang sudah dibayar di Everpro
     * langsung mendapat nomor resi + PDF tanpa menekan "Ambil resi". Mengembalikan jumlah yang baru dapat resi.
     */
    public function syncWaybills(User $user): int
    {
        $lock = \Illuminate\Support\Facades\Cache::lock('everpro-sync-waybills', 40);
        if (! $lock->get()) {
            return 0; // pengecekan lain sedang berjalan
        }
        $got = 0;
        try {
            foreach ($this->waitingForWaybill() as $s) {
                try {
                    if ($this->refresh($s->order, $user)->waybill_id) {
                        $got++;
                    }
                } catch (\Throwable) {
                    // belum dibayar / belum terbit: dicoba lagi pada putaran berikutnya
                }
            }
        } finally {
            $lock->release();
        }

        return $got;
    }

    /** Tombol "Ambil resi / Perbarui status". */
    public function refresh(Order $order, User $user): Shipment
    {
        $shipment = $this->activeShipment($order) ?? throw new BiteshipException('Pesanan ini belum punya pengiriman aktif (mungkin sudah dibatalkan). Booking kurir dulu.');
        $driver = $this->driver($shipment->provider);
        $upd = $driver->refresh($shipment);
        $this->notice = $driver instanceof EverproDriver ? $driver->notice : null;
        if ($upd) {
            $shipment->forceFill($upd)->save();
        }
        if ($this->voidLabelIfCancelled($shipment)) {
            $this->notice = 'Pengiriman ini sudah dibatalkan di Everpro. Resi lamanya dibuang; Tim Gudang bisa membooking ulang.';

            return $shipment->refresh();
        }
        if ($shipment->waybill_id && ! DB::table('shipping_labels')->where('order_id', $order->id)->exists()) {
            $this->attachLabel($shipment, $user);
        }

        return $shipment->refresh();
    }

    /**
     * Nomor resi diisi manual (dari web penyedia) bila pengambilan otomatis belum berhasil.
     * Resi PDF lalu diambil dari penyedia dengan nomor itu.
     */
    public function setWaybill(Order $order, string $waybill, User $user): Shipment
    {
        $shipment = $this->activeShipment($order) ?? throw new BiteshipException('Pesanan ini belum punya pengiriman aktif (mungkin sudah dibatalkan). Booking kurir dulu.');
        $old = $shipment->waybill_id;

        // Nomor yang ditempel harus dikenali Everpro, supaya resi asal-asalan tidak tersimpan.
        if ($shipment->provider === 'everpro' && $this->everpro->configured() && ! $this->everpro->verifyWaybill($waybill)) {
            throw new BiteshipException("Nomor resi {$waybill} tidak ditemukan di Everpro. Periksa lagi nomornya di web Everpro (pastikan order sudah dibayar).");
        }

        $shipment->forceFill(['waybill_id' => $waybill])->save();
        if ($old !== null && $old !== $waybill) {
            // Resi diganti: PDF lama milik nomor yang salah tidak boleh dipakai lagi.
            $this->dropAutoLabel($order->id, $old);
        }
        Audit::log('shipping.waybill_manual', $order, null, ['waybill' => $waybill, 'previous' => $old]);
        $this->attachLabel($shipment, $user);

        return $shipment->refresh();
    }

    /** Bila statusnya sudah batal (mis. dari callback/pelacakan Everpro), resi PDF yang diambil otomatis dibuang. */
    public function voidLabelIfCancelled(Shipment $shipment): bool
    {
        if (! in_array($shipment->status, self::CANCELED, true)) {
            return false;
        }
        if ($shipment->waybill_id) {
            $this->dropAutoLabel($shipment->order_id, $shipment->waybill_id);
        }

        return true;
    }

    /** Pengiriman Everpro yang masih aktif padahal pesanannya sudah dibatalkan: harus dibatalkan manual di web Everpro. */
    public function awaitingCourierCancel(): \Illuminate\Support\Collection
    {
        return Shipment::with('order.customer')->whereNotIn('status', self::CANCELED)
            ->whereHas('order', fn ($q) => $q->where('status', OrderStatus::Dibatalkan->value)->whereNull('deleted_at'))
            ->where('provider', 'everpro')
            ->latest('id')->get()->unique('order_id')->values();
    }

    /** Hapus resi PDF yang diambil otomatis untuk nomor tertentu (resi yang diunggah manual tidak disentuh). */
    private function dropAutoLabel(int $orderId, string $waybill): void
    {
        $label = DB::table('shipping_labels')->where('order_id', $orderId)->where('original_name', 'resi-'.$waybill.'.pdf')->first();
        if ($label) {
            Storage::disk('local')->delete($label->file_path);
            DB::table('shipping_labels')->where('id', $label->id)->delete();
        }
    }

    /**
     * Penyedia yang tidak bisa dibatalkan dari ERP (Everpro): setelah dibatalkan di dashboard-nya, pengiriman
     * ditandai batal di sini supaya Gudang bisa membooking ulang. Resi PDF-nya ikut dibuang karena sudah tidak berlaku.
     */
    public function markCancelledExternally(Order $order, string $reason, User $user): Shipment
    {
        $shipment = $this->activeShipment($order) ?? throw new BiteshipException('Pesanan ini tidak punya pengiriman aktif untuk dibatalkan.');
        $driver = $this->driver($shipment->provider);
        if ($driver->supportsCancel()) {
            throw new BiteshipException('Pengiriman ini dibatalkan lewat tombol Batalkan pengiriman.');
        }
        $shipment->update(['status' => 'CANCELED']);
        if ($shipment->waybill_id) {
            $this->dropAutoLabel($order->id, $shipment->waybill_id);
        }
        Audit::log('shipping.cancel_external', $order, null, ['provider' => $shipment->provider, 'waybill' => $shipment->waybill_id, 'reason' => $reason]);

        return $shipment;
    }

    public function cancel(Order $order, string $reason, User $user): Shipment
    {
        $shipment = $this->activeShipment($order) ?? throw new BiteshipException('Pesanan ini tidak punya pengiriman aktif untuk dibatalkan.');
        $driver = $this->driver($shipment->provider);
        if (! $driver->supportsCancel()) {
            throw new BiteshipException("Pengiriman {$driver->label()} tidak bisa dibatalkan dari ERP. Batalkan di web {$driver->label()}, lalu tekan \"Pengiriman dibatalkan?\" di kartu Pengiriman pesanan ini");
        }
        $driver->cancel($shipment, $reason);
        $shipment->update(['status' => 'CANCELED']);
        Audit::log('shipping.cancel', $order, null, ['provider' => $shipment->provider, 'waybill' => $shipment->waybill_id, 'reason' => $reason]);

        return $shipment;
    }
}
