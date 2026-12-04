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

/** Jadwal awal yang masuk akal: hari ini pukul 15.00 bila masih sempat, selain itu besok. */
function defaultSchedule() {
    const n = new Date();
    return { date: ymd(n.getHours() < 14 ? n : new Date(n.getTime() + 86400000)), time: '15:00' };
}

/** Pilihan Drop/Pickup + jadwal jemput, dipakai booking satuan dan "booking semua". */
function ScheduleFields({ mode, setMode, date, setDate, time, setTime, errors }: { mode: 'drop' | 'pickup'; setMode: (m: 'drop' | 'pickup') => void; date: string; setDate: (v: string) => void; time: string; setTime: (v: string) => void; errors: Record<string, string> }) {
    const now = new Date();
    return (
        <>
            <Field label="Cara serah ke kurir">
                <div className="grid grid-cols-2 gap-2">
                    {(
                        [
                            ['drop', 'Drop', 'Diantar ke agen kurir'],
                            ['pickup', 'Pickup', 'Dijemput kurir (tidak semua kurir)'],
                        ] as const
                    ).map(([v, t, d]) => (
                        <label key={v} className={'cursor-pointer rounded-xl border p-3 ' + (mode === v ? 'border-brand bg-brand-soft' : 'border-line hover:border-ink-3')}>
                            <input type="radio" name={'mode-' + v} className="sr-only" checked={mode === v} onChange={() => setMode(v)} />
                            <b className="block text-sm font-medium">{t}</b>
                            <small className="text-ink-3 text-[12.5px]">{d}</small>
                        </label>
                    ))}
                </div>
            </Field>
            {mode === 'pickup' && (
                <div className="grid grid-cols-2 gap-3">
                    <Field label="Hari jemput" error={errors.pickup_date}>
                        <input type="date" className={inputCls} value={date} min={ymd(now)} max={ymd(new Date(now.getTime() + 7 * 86400000))} onChange={(e) => setDate(e.target.value)} required />
                    </Field>
                    <Field label="Jam jemput (WIB)" error={errors.pickup_time}>
                        <input type="time" className={inputCls} value={time} onChange={(e) => setTime(e.target.value)} required />
                    </Field>
                </div>
            )}
        </>
    );
}

/**
 * Setelah Gudang mencentang barang dari Mesir: pilih Drop atau hari + jam jemput satu kali, lalu semua pesanan
 * yang siap dibooking dengan ekspedisi pilihannya masing-masing, resinya dibuat berurutan otomatis.
 */
export function BulkBook({ targets, skipped }: { targets: { id: number; number: string }[]; skipped: { number: string; why: string }[] }) {
    const [mode, setMode] = useState<'drop' | 'pickup'>('drop');
    const [date, setDate] = useState(defaultSchedule().date);
    const [time, setTime] = useState(defaultSchedule().time);
    const [running, setRunning] = useState(false);
    const [progress, setProgress] = useState('');
    const [results, setResults] = useState<{ number: string; ok: boolean; message: string }[]>([]);

    const run = async () => {
        setRunning(true);
        setResults([]);
        const out: { number: string; ok: boolean; message: string }[] = [];
        for (let i = 0; i < targets.length; i++) {
            const t = targets[i];
            setProgress(`Membooking ${i + 1} dari ${targets.length}: ${t.number}…`);
            const body: Record<string, string> = { mode };
            if (mode === 'pickup') {
                body.pickup_date = date;
                body.pickup_time = time;
            }
            try {
                const res = await fetch(`/warehouse/orders/${t.id}/book`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf(), 'X-Requested-With': 'XMLHttpRequest' },
                    body: JSON.stringify(body),
                });
                const json = await res.json().catch(() => ({}));
                const first = json.errors ? (Object.values(json.errors) as string[][])[0]?.[0] : null;
                out.push({ number: t.number, ok: res.ok && json.ok !== false, message: res.ok ? (json.waybill_id ? `resi ${json.waybill_id}` : 'dibooking, resi menyusul') : (first ?? json.message ?? `Gagal (HTTP ${res.status})`) });
            } catch {
                out.push({ number: t.number, ok: false, message: 'Tidak bisa menghubungi server.' });
            }
            setResults([...out]);
            // Jadwal yang salah (mis. jam lewat) akan gagal untuk semua pesanan: berhenti di sini.
            if (!out[out.length - 1].ok && /jam jemput|tanggal jemput|jadwal jemput/i.test(out[out.length - 1].message)) break;
        }
        setProgress('');
        setRunning(false);
        router.reload({ only: ['groups', 'inbound', 'packCount'] });
    };

    if (targets.length === 0 && skipped.length === 0 && results.length === 0) return null;

    return (
        <section className="card mb-4">
            <div className="mb-3 flex items-center gap-2.5">
                <span className="bg-brand-soft text-brand grid size-9 place-items-center rounded-full">
                    <Truck className="size-[18px]" />
                </span>
                <div className="min-w-0 flex-1">
                    <h2 className="font-display text-lg leading-tight font-semibold">Booking kurir semua pesanan siap ({targets.length})</h2>
                    <p className="text-ink-3 text-[13px]">Pilih Drop atau hari dan jam jemput sekali saja. Resi semua pesanan dibuat otomatis, memakai ekspedisi yang dipilih saat order dibuat.</p>
                </div>
            </div>
            {targets.length > 0 && (
                <div className="grid gap-3">
                    <ScheduleFields mode={mode} setMode={setMode} date={date} setDate={setDate} time={time} setTime={setTime} errors={{}} />
                    <Btn variant="primary" onClick={run} disabled={running}>
                        <Truck className="size-4" /> {running ? progress : `Booking ${targets.length} resi sekaligus`}
                    </Btn>
                </div>
            )}
            {results.length > 0 && (
                <ul className="mt-3 grid gap-1 text-sm">
                    {results.map((r) => (
                        <li key={r.number} className={r.ok ? 'text-ok' : 'text-bad'}>
                            {r.ok ? '✓' : '✗'} <b className="num font-medium">{r.number}</b> — {r.message}
                        </li>
                    ))}
                </ul>
            )}
            {skipped.length > 0 && (
                <ul className="text-ink-3 mt-3 grid gap-0.5 text-[12.5px]">
                    {skipped.map((s) => (
                        <li key={s.number}>
                            <b className="num font-medium">{s.number}</b> tidak ikut: {s.why}
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

/**
 * Booking kurir oleh Tim Gudang. Ekspedisi sudah dipilih saat order dibuat; Gudang hanya memilih
 * Drop (diantar ke agen kurir) atau Pickup (dijemput, dengan jadwal). Bila order belum punya ekspedisi,
 * Gudang memilihnya dari cek ongkir.
 */
export function BookCourier({ orderId, orderNumber, courier, hasCourier }: { orderId: number; orderNumber: string; courier: string | null; hasCourier: boolean }) {
    const { errors } = usePage().props as unknown as { errors: Record<string, string> };
    const [open, setOpen] = useState(false);
    const [mode, setMode] = useState<'drop' | 'pickup'>('drop');
    const [date, setDate] = useState(defaultSchedule().date);
    const [time, setTime] = useState(defaultSchedule().time);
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

                    <ScheduleFields mode={mode} setMode={setMode} date={date} setDate={setDate} time={time} setTime={setTime} errors={errors} />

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
