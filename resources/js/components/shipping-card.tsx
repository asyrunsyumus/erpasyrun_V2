import { Btn } from '@/components/erp';
import { rupiah } from '@/lib/format';
import { router, usePage } from '@inertiajs/react';
import { Truck } from 'lucide-react';
import { useState } from 'react';

export interface ShipmentInfo {
    courier: string;
    service: string | null;
    price: number;
    waybill_id: string | null;
    status: string;
    is_test: boolean;
}
export interface ShippingCan {
    enabled: boolean;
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

/** Status pengiriman dari Biteship dalam bahasa sehari-hari. */
const STATUS: Record<string, string> = {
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
};

function xsrf(): string {
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}

export function ShippingCard({ orderId, shipment, can }: { orderId: number; shipment: ShipmentInfo | null; can: ShippingCan }) {
    const { errors } = usePage().props as unknown as { errors: Record<string, string> };
    const [rates, setRates] = useState<Rate[] | null>(null);
    const [pick, setPick] = useState('');
    const [loading, setLoading] = useState(false);
    const [booking, setBooking] = useState(false);
    const [err, setErr] = useState('');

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
        const [company, type] = pick.split('|');
        setBooking(true);
        router.post(`/orders/${orderId}/shipping`, { courier_company: company, courier_type: type }, { preserveScroll: true, onFinish: () => setBooking(false) });
    };

    return (
        <section className="card">
            <div className="mb-3 flex items-center gap-2">
                <h3 className="flex-1 text-base font-semibold">Pengiriman (Biteship)</h3>
                {shipment?.is_test && <span className="bg-warn-soft text-warn rounded-full px-2.5 py-0.5 text-[12px] font-medium">Mode uji coba</span>}
            </div>

            {shipment ? (
                <div className="grid gap-1.5 text-sm">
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
                </div>
            ) : !can.enabled ? (
                <p className="text-ink-3 text-sm">Biteship belum diaktifkan. Owner mengaktifkannya di menu Toko & Invoice.</p>
            ) : !can.quote ? (
                <p className="text-ink-3 text-sm">Pesanan ini sudah tidak bisa dikirim lewat Biteship.</p>
            ) : (
                <div className="grid gap-3">
                    {rates === null && (
                        <Btn onClick={loadRates} disabled={loading}>
                            {loading ? 'Mengecek…' : 'Cek ongkir'}
                        </Btn>
                    )}
                    {(err || errors.shipping) && <p className="text-bad text-[13px]">{err || errors.shipping}</p>}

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
            )}
        </section>
    );
}
