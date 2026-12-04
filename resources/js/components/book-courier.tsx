import { Btn, Field, inputCls, Modal } from '@/components/erp';
import { rupiah } from '@/lib/format';
import { router, usePage } from '@inertiajs/react';
import { Truck } from 'lucide-react';
import { useState } from 'react';

interface Rate {
    company: string;
    courier_name: string;
    type: string;
    service_name: string;
    duration: string;
    price: number;
}

function xsrf(): string {
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}
const pad = (n: number) => String(n).padStart(2, '0');
const ymd = (d: Date) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;

/**
 * Booking kurir oleh Tim Gudang. Ekspedisi sudah dipilih saat order dibuat; Gudang hanya memilih
 * Drop (diantar ke agen kurir) atau Pickup (dijemput, dengan jadwal). Bila order belum punya ekspedisi,
 * Gudang memilihnya dari cek ongkir.
 */
export function BookCourier({ orderId, orderNumber, courier, hasCourier }: { orderId: number; orderNumber: string; courier: string | null; hasCourier: boolean }) {
    const { errors } = usePage().props as unknown as { errors: Record<string, string> };
    const [open, setOpen] = useState(false);
    const [mode, setMode] = useState<'drop' | 'pickup'>('drop');
    const now = new Date();
    const [date, setDate] = useState(ymd(now));
    const [time, setTime] = useState('15:00');
    const [rates, setRates] = useState<Rate[] | null>(null);
    const [pick, setPick] = useState('');
    const [loading, setLoading] = useState(false);
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState('');

    const loadRates = async () => {
        setLoading(true);
        setErr('');
        try {
            const res = await fetch(`/warehouse/orders/${orderId}/rates`, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf(), 'X-Requested-With': 'XMLHttpRequest' } });
            const json = await res.json().catch(() => ({}));
            if (!res.ok) setErr(json.message ?? 'Gagal mengambil ongkir. Coba lagi.');
            else setRates(json.rates ?? []);
        } catch {
            setErr('Tidak bisa menghubungi server. Coba lagi.');
        } finally {
            setLoading(false);
        }
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        const i = pick.indexOf('|');
        const data: Record<string, string> = { mode };
        if (mode === 'pickup') {
            data.pickup_date = date;
            data.pickup_time = time;
        }
        if (!hasCourier && i > 0) {
            data.courier_company = pick.slice(0, i);
            data.courier_type = pick.slice(i + 1);
        }
        setBusy(true);
        router.post(`/warehouse/orders/${orderId}/book`, data, { preserveScroll: true, onFinish: () => setBusy(false), onSuccess: () => setOpen(false) });
    };

    const needPick = !hasCourier && !pick;

    return (
        <>
            <Btn variant="primary" className="!h-11" onClick={() => setOpen(true)}>
                <Truck className="size-[18px]" /> Booking kurir
            </Btn>
            <Modal open={open} onClose={() => setOpen(false)} title={`Booking kurir ${orderNumber}`} description="Resi otomatis masuk ke order dan bisa dikirim ke pembeli lewat WhatsApp.">
                <form onSubmit={submit} className="grid gap-4">
                    {hasCourier ? (
                        <p className="bg-soft rounded-xl px-3 py-2.5 text-sm">
                            Ekspedisi pilihan order: <b className="font-medium">{courier}</b>
                        </p>
                    ) : (
                        <div className="grid gap-2">
                            <p className="text-warn text-sm">Order ini belum punya ekspedisi pilihan. Pilih dari cek ongkir.</p>
                            {rates === null && (
                                <Btn type="button" onClick={loadRates} disabled={loading}>
                                    {loading ? 'Mengecek…' : 'Cek ongkir'}
                                </Btn>
                            )}
                            {rates !== null && rates.length === 0 && <p className="text-ink-3 text-sm">Tidak ada layanan kurir yang tersedia untuk tujuan ini.</p>}
                            {rates?.map((r) => {
                                const k = `${r.company}|${r.type}`;
                                return (
                                    <label key={k} className={'flex cursor-pointer items-center gap-3 rounded-xl border p-2.5 ' + (pick === k ? 'border-brand bg-brand-soft' : 'border-line hover:border-ink-3')}>
                                        <input type="radio" name="rate" className="accent-[var(--brand)]" checked={pick === k} onChange={() => setPick(k)} />
                                        <span className="min-w-0 flex-1">
                                            <b className="block text-sm font-medium">
                                                {r.courier_name} {r.service_name}
                                            </b>
                                            <small className="text-ink-3 text-[12.5px]">{r.duration}</small>
                                        </span>
                                        <b className="num font-semibold">{rupiah(r.price)}</b>
                                    </label>
                                );
                            })}
                            {err && <p className="text-bad text-[13px]">{err}</p>}
                        </div>
                    )}

                    <Field label="Cara serah ke kurir">
                        <div className="grid grid-cols-2 gap-2">
                            {(
                                [
                                    ['drop', 'Drop', 'Diantar ke agen kurir'],
                                    ['pickup', 'Pickup', 'Dijemput kurir (tidak semua kurir)'],
                                ] as const
                            ).map(([v, t, d]) => (
                                <label key={v} className={'cursor-pointer rounded-xl border p-3 ' + (mode === v ? 'border-brand bg-brand-soft' : 'border-line hover:border-ink-3')}>
                                    <input type="radio" name="mode" className="sr-only" checked={mode === v} onChange={() => setMode(v)} />
                                    <b className="block text-sm font-medium">{t}</b>
                                    <small className="text-ink-3 text-[12.5px]">{d}</small>
                                </label>
                            ))}
                        </div>
                    </Field>

                    {mode === 'pickup' && (
                        <div className="grid grid-cols-2 gap-3">
                            <Field label="Tanggal jemput" error={errors.pickup_date}>
                                <input type="date" className={inputCls} value={date} min={ymd(now)} max={ymd(new Date(now.getTime() + 7 * 86400000))} onChange={(e) => setDate(e.target.value)} required />
                            </Field>
                            <Field label="Jam jemput" error={errors.pickup_time}>
                                <input type="time" className={inputCls} value={time} onChange={(e) => setTime(e.target.value)} required />
                            </Field>
                        </div>
                    )}

                    {errors.shipping && <p className="text-bad text-[13px]">{errors.shipping}</p>}
                    <div className="flex justify-end gap-2">
                        <Btn type="button" onClick={() => setOpen(false)}>
                            Batal
                        </Btn>
                        <Btn variant="primary" disabled={busy || needPick}>
                            {busy ? 'Memproses…' : 'Booking sekarang'}
                        </Btn>
                    </div>
                </form>
            </Modal>
        </>
    );
}
