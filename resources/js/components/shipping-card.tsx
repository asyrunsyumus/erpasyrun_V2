import { Btn } from '@/components/erp';
import { rupiah } from '@/lib/format';
import { waLink } from '@/lib/phone';
import { router, usePage } from '@inertiajs/react';
import { RefreshCw, Send, Truck } from 'lucide-react';
import { useState } from 'react';

export interface ShipmentInfo {
    provider: string;
    courier: string;
    service: string | null;
    price: number;
    waybill_id: string | null;
    status: string;
    is_test: boolean;
    active: boolean;
    can_cancel: boolean;
    can_refresh: boolean;
}
export interface ShippingCan {
    enabled: boolean;
    provider: string;
    quote: boolean;
    book: boolean;
}
interface Rate {
    company: string;
    courier_name: string;
    type: string;
    service_name: string;
    duration: string;
    price: number;
}

/** Status pengiriman dari Biteship dan Everpro dalam bahasa sehari-hari. */
const STATUS: Record<string, string> = {
    // Biteship
    confirmed: 'Terkonfirmasi',
    allocated: 'Kurir dialokasikan',
    pickingUp: 'Kurir menuju pickup',
    picked: 'Sudah diambil kurir',
    inTransit: 'Dalam perjalanan',
    droppingOff: 'Menuju penerima',
    delivered: 'Terkirim ke penerima',
    returnInTransit: 'Retur dalam perjalanan',
    onHold: 'Tertahan',
    rejected: 'Ditolak',
    courierNotFound: 'Kurir tidak ditemukan',
    returned: 'Dikembalikan',
    cancelled: 'Dibatalkan',
    disposed: 'Dimusnahkan',
    // Everpro
    WAITING: 'Menunggu diantar/dijemput',
    'FAILED PICKUP': 'Gagal dijemput',
    PICKEDUP: 'Sudah diambil kurir',
    'IN PROCESS RETURN': 'Dalam proses retur',
    DELIVERED: 'Terkirim ke penerima',
    REJECTED: 'Ditolak',
    'IN TROUBLE': 'Bermasalah',
    CANCELED: 'Dibatalkan',
    RETURN: 'Diretur',
    'LOST/BROKEN': 'Hilang atau rusak',
    'FORCE MAJEURE': 'Force majeure',
};

function xsrf(): string {
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}

/** Kirim info resi ke pembeli lewat WhatsApp; file resi (PDF/gambar) ikut terlampir bila perangkat mendukung. */
async function sendResi(s: ShipmentInfo, b: { name: string; phone: string | null; orderNumber: string; hasLabel: boolean }, orderId: number) {
    const text = `Assalamu'alaikum ${b.name}, pesanan ${b.orderNumber} sudah dikirim via ${s.courier}${s.service ? ' ' + s.service : ''}. Nomor resi: ${s.waybill_id}. Jazakumullahu khairan.`;
    const wa = waLink(b.phone);
    if (b.hasLabel) {
        try {
            const res = await fetch(`/orders/${orderId}/label`, { credentials: 'same-origin' });
            const blob = await res.blob();
            const ext = blob.type.includes('pdf') ? 'pdf' : blob.type.includes('png') ? 'png' : 'jpg';
            const file = new File([blob], `resi-${b.orderNumber}.${ext}`, { type: blob.type });
            if (navigator.canShare?.({ files: [file] })) {
                await navigator.share({ files: [file], text });
                return;
            }
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = file.name;
            document.body.appendChild(a);
            a.click();
            a.remove();
            setTimeout(() => URL.revokeObjectURL(url), 5000);
        } catch (e) {
            if ((e as Error).name === 'AbortError') return;
        }
    }
    if (wa) window.open(`${wa}?text=${encodeURIComponent(text)}`, '_blank', 'noopener');
}
export function ShippingCard({ orderId, shipment, can, buyer }: { orderId: number; shipment: ShipmentInfo | null; can: ShippingCan; buyer?: { name: string; phone: string | null; orderNumber: string; hasLabel: boolean } }) {
    const { errors } = usePage().props as unknown as { errors: Record<string, string> };
    const [rates, setRates] = useState<Rate[] | null>(null);
    const [pick, setPick] = useState('');
    const [loading, setLoading] = useState(false);
    const [booking, setBooking] = useState(false);
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState('');
    const [cancelling, setCancelling] = useState(false);
    const [reason, setReason] = useState('');

    const loadRates = async () => {
        setLoading(true);
        setErr('');
        try {
            const res = await fetch(`/orders/${orderId}/shipping/rates`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf(), 'X-Requested-With': 'XMLHttpRequest' },
            });
            const json = await res.json().catch(() => ({}));
            if (!res.ok) {
                setErr(json.message ?? 'Gagal mengambil ongkir. Coba lagi.');
                setRates(null);
            } else {
                setRates(json.rates ?? []);
                setPick('');
            }
        } catch {
            setErr('Tidak bisa menghubungi server. Coba lagi.');
        } finally {
            setLoading(false);
        }
    };

    const book = () => {
        const i = pick.indexOf('|');
        setBooking(true);
        router.post(`/orders/${orderId}/shipping`, { courier_company: pick.slice(0, i), courier_type: pick.slice(i + 1) }, { preserveScroll: true, onFinish: () => setBooking(false) });
    };
    const refresh = () => {
        setBusy(true);
        router.post(`/orders/${orderId}/shipping/refresh`, {}, { preserveScroll: true, onFinish: () => setBusy(false) });
    };
    const cancel = () => {
        setBusy(true);
        router.post(`/orders/${orderId}/shipping/cancel`, { reason }, { preserveScroll: true, onFinish: () => setBusy(false), onSuccess: () => { setCancelling(false); setReason(''); } });
    };

    return (
        <section className="card">
            <div className="mb-3 flex items-center gap-2">
                <h3 className="flex-1 text-base font-semibold">Pengiriman ({shipment?.provider ?? can.provider})</h3>
                {shipment?.is_test && <span className="bg-warn-soft text-warn rounded-full px-2.5 py-0.5 text-[12px] font-medium">Mode uji coba</span>}
            </div>

            {shipment && (
                <div className={'grid gap-1.5 text-sm ' + (shipment.active ? '' : 'opacity-60')}>
                    <div className="flex items-center gap-2.5">
                        <span className="bg-brand-soft text-brand grid size-9 place-items-center rounded-lg">
                            <Truck className="size-[18px]" />
                        </span>
                        <div className="min-w-0 flex-1">
                            <p className="font-medium">
                                {shipment.courier} {shipment.service}
                            </p>
                            <p className="text-ink-3 text-[12.5px]">{STATUS[shipment.status] ?? shipment.status}</p>
                        </div>
                        <b className="num font-semibold">{rupiah(shipment.price)}</b>
                    </div>
                    <p className="text-ink-2 mt-1">
                        Nomor resi: <b className="num text-ink select-all font-medium">{shipment.waybill_id ?? 'menyusul dari kurir'}</b>
                    </p>
                    {shipment.active && shipment.waybill_id && buyer && (
                        <div className="mt-2">
                            <Btn size="sm" onClick={() => sendResi(shipment, buyer, orderId)} disabled={busy}>
                                <Send className="size-4" /> Kirim resi ke pembeli
                            </Btn>
                            <p className="text-ink-3 mt-1 text-[12.5px]">{buyer.hasLabel ? 'Di HP: resi ikut terlampir. Di komputer: resi diunduh, lalu lampirkan ke chat WhatsApp.' : 'Mengirim pesan berisi kurir dan nomor resi.'}</p>
                        </div>
                    )}
                    {shipment.active && (shipment.can_refresh || shipment.can_cancel) && (
                        <div className="mt-2 flex flex-wrap gap-2">
                            {shipment.can_refresh && (
                                <Btn size="sm" onClick={refresh} disabled={busy}>
                                    <RefreshCw className="size-4" /> {shipment.waybill_id ? 'Perbarui status' : 'Ambil resi'}
                                </Btn>
                            )}
                            {shipment.can_cancel && !cancelling && (
                                <Btn size="sm" variant="ghost" onClick={() => setCancelling(true)} disabled={busy}>
                                    Batalkan pengiriman
                                </Btn>
                            )}
                        </div>
                    )}
                    {cancelling && (
                        <div className="border-line mt-2 grid gap-2 rounded-xl border p-3">
                            <label className="text-[13px] font-medium">Alasan pembatalan</label>
                            <input className="border-input h-10 rounded-[10px] border px-3" value={reason} onChange={(e) => setReason(e.target.value)} placeholder="mis. pembeli membatalkan" autoFocus />
                            <p className="text-ink-3 text-[12.5px]">Hanya bisa sebelum paket dijemput atau diserahkan ke kurir.</p>
                            <div className="flex justify-end gap-2">
                                <Btn size="sm" onClick={() => setCancelling(false)}>
                                    Tidak jadi
                                </Btn>
                                <Btn size="sm" variant="primary" onClick={cancel} disabled={busy || !reason.trim()}>
                                    Batalkan
                                </Btn>
                            </div>
                        </div>
                    )}
                    {(errors.shipping || err) && <p className="text-bad text-[13px]">{errors.shipping || err}</p>}
                </div>
            )}

            {can.quote ? (
                !can.enabled ? (
                    <p className="text-ink-3 text-sm">{can.provider} belum diaktifkan. Owner mengaktifkannya di menu Toko & Invoice.</p>
                ) : (
                    <div className={'grid gap-3 ' + (shipment ? 'border-line mt-3 border-t pt-3' : '')}>
                        {shipment && !shipment.active && <p className="text-ink-3 text-[12.5px]">Pengiriman sebelumnya dibatalkan. Anda bisa membooking ulang.</p>}
                        {rates === null && (
                            <Btn onClick={loadRates} disabled={loading}>
                                {loading ? 'Mengecek…' : 'Cek ongkir'}
                            </Btn>
                        )}
                        {!shipment && (err || errors.shipping) && <p className="text-bad text-[13px]">{err || errors.shipping}</p>}
                        {shipment && !shipment.active && (err || errors.shipping) && <p className="text-bad text-[13px]">{err || errors.shipping}</p>}

                        {rates !== null &&
                            (rates.length === 0 ? (
                                <p className="text-ink-3 text-sm">Tidak ada layanan kurir yang tersedia untuk tujuan ini.</p>
                            ) : (
                                <ul className="grid gap-1.5">
                                    {rates.map((r) => {
                                        const k = `${r.company}|${r.type}`;
                                        return (
                                            <li key={k}>
                                                <label className={'flex cursor-pointer items-center gap-3 rounded-xl border p-2.5 ' + (pick === k ? 'border-brand bg-brand-soft' : 'border-line hover:border-ink-3')}>
                                                    <input type="radio" name="rate" className="accent-[var(--brand)]" checked={pick === k} onChange={() => setPick(k)} />
                                                    <span className="min-w-0 flex-1">
                                                        <b className="block text-sm font-medium">
                                                            {r.courier_name} {r.service_name}
                                                        </b>
                                                        <small className="text-ink-3 text-[12.5px]">{r.duration}</small>
                                                    </span>
                                                    <b className="num font-semibold">{rupiah(r.price)}</b>
                                                </label>
                                            </li>
                                        );
                                    })}
                                </ul>
                            ))}

                        {rates !== null && (
                            <div className="flex flex-wrap items-center gap-2">
                                <Btn onClick={loadRates} disabled={loading}>
                                    Cek ulang
                                </Btn>
                                <Btn variant="primary" className="ml-auto" disabled={!pick || !can.book || booking} onClick={book} title={can.book ? '' : 'Booking bisa dilakukan saat pesanan lunas dan siap packing'}>
                                    {booking ? 'Memproses…' : 'Booking pengiriman'}
                                </Btn>
                                {!can.book && <p className="text-ink-3 w-full text-[12.5px]">Booking bisa dilakukan saat pesanan sudah lunas dan berstatus siap packing.</p>}
                            </div>
                        )}
                    </div>
                )
            ) : !shipment ? (
                <p className="text-ink-3 text-sm">Pesanan ini sudah tidak bisa dikirim lewat {can.provider}.</p>
            ) : null}
        </section>
    );
}
