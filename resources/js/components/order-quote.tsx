import { Btn } from '@/components/erp';
import { rupiah } from '@/lib/format';
import { Truck } from 'lucide-react';
import { useEffect, useState } from 'react';

export interface Rate {
    company: string;
    courier_name: string;
    type: string;
    service_name: string;
    duration: string;
    price: number;
}
export interface QuoteLine {
    product_id: number;
    qty: number;
    weight_grams: number | null;
}

function xsrf(): string {
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}

/**
 * Cek ongkir dari form Order baru (sebelum order disimpan), lewat penyedia pengiriman yang aktif.
 * Layanan yang dipilih mengisi kolom Ongkir dan menjadi ekspedisi pesanan; Tim Gudang yang membooking kurirnya saat barang siap.
 */
export function OrderQuote({ customerId, lines, onPick, onReset, provider }: { customerId: number | null; lines: QuoteLine[]; onPick: (rate: Rate) => void; onReset?: () => void; provider: string }) {
    const [rates, setRates] = useState<Rate[] | null>(null);
    const [pick, setPick] = useState('');
    const [loading, setLoading] = useState(false);
    const [err, setErr] = useState('');

    // Hasil lama tidak berlaku lagi bila pembeli atau isi keranjang berubah.
    const sig = JSON.stringify([customerId, lines]);
    useEffect(() => {
        setRates(null);
        setPick('');
        setErr('');
        onReset?.();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [sig]);

    const load = async () => {
        if (!customerId || lines.length === 0) return;
        setLoading(true);
        setErr('');
        try {
            const res = await fetch('/orders/shipping/quote', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf(), 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ customer_id: customerId, items: lines }),
            });
            const json = await res.json().catch(() => ({}));
            if (!res.ok) {
                const first = json.errors ? (Object.values(json.errors) as string[][])[0]?.[0] : null;
                setErr(json.message && !json.errors ? json.message : (first ?? 'Gagal mengambil ongkir. Coba lagi.'));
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

    const choose = (r: Rate) => {
        setPick(`${r.company}|${r.type}`);
        onPick(r);
    };

    return (
        <section className={'card ' + (customerId && lines.length ? '' : 'pointer-events-none opacity-50')}>
            <div className="mb-3 flex items-center gap-2">
                <h3 className="flex-1 text-base font-semibold">4. Ongkir ({provider})</h3>
                <Btn type="button" size="sm" onClick={load} disabled={loading || !customerId || lines.length === 0}>
                    <Truck className="size-4" /> {loading ? 'Mengecek…' : rates ? 'Cek ulang' : 'Cek ongkir'}
                </Btn>
            </div>
            {rates === null && !err && <p className="text-ink-3 text-sm">Pilih pembeli dan kitab, lalu klik Cek ongkir. Layanan yang dipilih mengisi kolom Ongkir di ringkasan.</p>}
            {err && <p className="text-bad text-[13px]">{err}</p>}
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
                                        <input type="radio" name="quote" className="accent-[var(--brand)]" checked={pick === k} onChange={() => choose(r)} />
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
        </section>
    );
}
