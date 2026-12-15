import { Btn } from '@/components/erp';
import { type Arrival, type Inbound, Box, IconTitle, Photo } from '@/components/warehouse/bits';
import { router } from '@inertiajs/react';
import { Check, Plane, Printer } from 'lucide-react';
import { useMemo, useState } from 'react';

/** Tab "Dari Mesir": restok dan kiriman bagasi yang menunggu dicentang. */
export function TabTerima({ inbound, arrivals }: { inbound: Inbound[]; arrivals: Arrival[] }) {
    const [busy, setBusy] = useState<string | null>(null);
    const receiveArrival = (id: number) => router.post(`/warehouse/arrivals/${id}/receive`, {}, { preserveScroll: true });
    const receiveArrivalsAll = () => router.post('/warehouse/arrivals/receive-all', {}, { preserveScroll: true });

    // Kiriman dikelompokkan per jadwal bagasi (satu jadwal = satu rombongan).
    const bySchedule = useMemo(() => {
        const m = new Map<number, { title: string; carrier: string; lines: Inbound[] }>();
        for (const l of inbound) {
            const cur = m.get(l.schedule_id) ?? { title: l.schedule, carrier: l.carrier, lines: [] };
            cur.lines.push(l);
            m.set(l.schedule_id, cur);
        }
        return [...m.entries()];
    }, [inbound]);

    const receive = (id: number) => {
        setBusy('l' + id);
        router.post(`/warehouse/inbound/${id}/receive`, {}, { preserveScroll: true, onFinish: () => setBusy(null) });
    };
    const receiveAll = (scheduleId: number) => {
        setBusy('s' + scheduleId);
        router.post(`/warehouse/schedules/${scheduleId}/receive-all`, {}, { preserveScroll: true, onFinish: () => setBusy(null) });
    };

    return (
        <>
            {arrivals.length > 0 && (
                <section className="card mb-4">
                    <div className="mb-3 flex flex-wrap items-center gap-2.5">
                        <div className="min-w-0 flex-1">
                            <h2 className="font-display text-lg leading-tight font-semibold">Restok & kelebihan belanja</h2>
                            <p className="text-ink-3 text-[13px]">Stok di data produk bertambah setelah dicentang di sini.</p>
                        </div>
                        <Btn variant="primary" size="sm" onClick={receiveArrivalsAll}>
                            <Check className="size-4" /> Centang semua
                        </Btn>
                    </div>
                    <ul className="grid gap-2 md:grid-cols-2">
                        {arrivals.map((a) => (
                            <li key={a.id} className="border-line flex items-center gap-3 rounded-xl border p-2.5">
                                <Box label={`Terima ${a.title_latin}`} onClick={() => receiveArrival(a.id)} checked={false} />
                                <Photo id={a.product_id} has={a.has_photo} cls="h-12 w-9" />
                                <div className="min-w-0 flex-1">
                                    {a.title_ar && <span className="ar block text-left text-[16px]">{a.title_ar}</span>}
                                    <span className="text-ink-2 text-[14px]">{a.title_latin}</span>
                                    <span className="text-ink-3 block text-[12px]">
                                        {a.source}
                                        {a.schedule ? ` · bagasi ${a.schedule}` : ' · belum ada jadwal bagasi'}
                                    </span>
                                </div>
                                <span className="font-display num text-lg font-semibold">×{a.qty}</span>
                            </li>
                        ))}
                    </ul>
                </section>
            )}

            {
                (bySchedule.length === 0 ? (
                    <div className="card py-14 text-center">
                        <p className="font-medium">Tidak ada kiriman yang menunggu dicentang.</p>
                        <p className="text-ink-3 mt-1 text-sm">Kiriman muncul di sini begitu jadwal bagasinya berisi kitab dari Mesir.</p>
                    </div>
                ) : (
                    <div className="grid gap-4">
                        <div className="flex flex-wrap items-center gap-2">
                            <p className="text-ink-3 min-w-0 flex-1 text-[13px]">Daftar urut per jadwal bagasi, tanpa nama pemesan dan maktabah.</p>
                            <a href="/warehouse/inbound/print" target="_blank" rel="noopener" className="border-line hover:border-ink-3 inline-flex h-10 items-center gap-2 rounded-[10px] border px-4 text-sm font-medium">
                                <Printer className="size-4" /> Unduh PDF daftar
                            </a>
                        </div>
                        {bySchedule.map(([sid, s]) => {
                            return (
                                <section key={sid} className="card">
                                    <IconTitle icon={<Plane className="size-[18px]" />} title={`Bagasi ${s.title}`} hint={s.carrier}>
                                        <Btn variant="primary" size="sm" disabled={busy === 's' + sid} onClick={() => receiveAll(sid)}>
                                            <Check className="size-4" /> Centang semua
                                        </Btn>
                                    </IconTitle>
                                    <ul className="grid gap-2">
                                        {s.lines.map((l, k) => (
                                            <li key={l.id} className="border-line flex items-center gap-3 rounded-xl border p-2.5">
                                                <span className="text-ink-3 num w-6 shrink-0 text-right text-[13px]">{k + 1}.</span>
                                                <Box label={`Terima ${l.title_latin}`} busy={busy === 'l' + l.id || busy === 's' + sid} onClick={() => receive(l.id)} checked={false} />
                                                <Photo id={l.product_id} has={l.has_photo} cls="h-14 w-10" />
                                                <div className="min-w-0 flex-1">
                                                    {l.title_ar && <span className="ar block text-left text-[16px]">{l.title_ar}</span>}
                                                    <span className="text-ink-2 text-[14px]">{l.title_latin}</span>
                                                </div>
                                                <span className="font-display num text-lg font-semibold">×{l.qty}</span>
                                            </li>
                                        ))}
                                    </ul>
                                </section>
                            );
                        })}
                    </div>
                ))}
        </>
    );
}
