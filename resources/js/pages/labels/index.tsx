import { Btn, ErrorBanner, PageHeader, Segmented } from '@/components/erp';
import ErpLayout from '@/layouts/erp-layout';
import { waLink } from '@/lib/phone';
import { buildLabelsPdf, downloadBlob, labelJpeg } from '@/lib/resi';
import { useWaybillSync } from '@/lib/waybill-sync';
import { Head, Link, router } from '@inertiajs/react';
import { Download, Send } from 'lucide-react';
import { useState } from 'react';

interface Label {
    id: number;
    number: string;
    customer: string;
    status: string;
    courier: string | null;
    waybill_id: string | null;
    is_pdf: boolean;
    at: string;
    downloaded: string | null;
    service: string | null;
    phone: string | null;
    sent: string | null;
}
type Scope = 'siap' | 'hari' | 'minggu' | 'kirim';

/** Pesan WhatsApp ke customer: nomor resi + kurir. Nomor dari data customer, dinormalkan oleh waLink. */
function resiText(l: Label): string {
    return `Assalamu'alaikum ${l.customer}, pesanan ${l.number} sudah dikirim via ${l.courier ?? 'kurir'}${l.service ? ' ' + l.service : ''}. Nomor resi: ${l.waybill_id}. Jazakumullahu khairan.`;
}

export default function Labels({ labels, scope, canSend, waiting }: { labels: Label[]; scope: Scope; canSend: boolean; waiting: number }) {
    useWaybillSync(waiting > 0);
    // Resi yang sudah pernah diunduh tidak ikut terpilih otomatis, supaya tidak tercetak dobel.
    const fresh = () => new Set(labels.filter((l) => !l.downloaded).map((l) => l.id));
    const [sel, setSel] = useState<Set<number>>(fresh);
    const [progress, setProgress] = useState<string | null>(null);
    const [err, setErr] = useState('');

    const toggle = (id: number) =>
        setSel((s) => {
            const n = new Set(s);
            n.has(id) ? n.delete(id) : n.add(id);
            return n;
        });
    const allOn = labels.length > 0 && labels.every((l) => sel.has(l.id));
    const chosen = labels.filter((l) => sel.has(l.id));

    const changeScope = (s: Scope) => router.get('/labels', { scope: s }, { preserveState: false, replace: true });

    const download = async () => {
        setErr('');
        const jpgs: Blob[] = [];
        try {
            for (let i = 0; i < chosen.length; i++) {
                setProgress(`Menyiapkan resi ${i + 1} dari ${chosen.length}…`);
                jpgs.push(await labelJpeg(chosen[i].id));
            }
            setProgress('Menyusun PDF…');
            const pdf = await buildLabelsPdf(jpgs);
            downloadBlob(pdf, `resi-${new Date().toISOString().slice(0, 10)}-${chosen.length}.pdf`);
            // Tandai sudah diunduh, lalu lepas dari pilihan.
            const ids = chosen.map((l) => l.id);
            setSel(new Set());
            router.post('/labels/downloaded', { order_ids: ids }, { preserveScroll: true, preserveState: true });
        } catch {
            setErr('Ada resi yang gagal disiapkan. Coba lagi, atau buka resi satu per satu dari halaman order.');
        } finally {
            setProgress(null);
        }
    };

    return (
        <ErpLayout>
            <Head title="Cetak Resi" />
            <PageHeader title="Cetak Resi" subtitle="Pilih resi lalu unduh sekaligus sebagai satu PDF. Setiap resi satu halaman berdiri (portrait), lebar 10 cm × tinggi 15 cm. Resi yang sudah pernah diunduh diberi tanda." />

            <div className="mb-4 overflow-x-auto">
                <Segmented
                    value={scope}
                    options={[
                        { value: 'siap', label: 'Siap packing' },
                        { value: 'hari', label: 'Hari ini' },
                        { value: 'minggu', label: '7 hari terakhir' },
                        ...(canSend ? [{ value: 'kirim' as const, label: 'Belum dikirim ke customer' }] : []),
                    ]}
                    onChange={changeScope}
                />
            </div>
            <ErrorBanner message={err} />

            {labels.length === 0 ? (
                <div className="card py-14 text-center">
                    <p className="font-medium">Belum ada resi di pilihan ini.</p>
                    <p className="text-ink-3 mt-1 text-sm">Resi muncul otomatis setelah Tim Gudang membooking kurir.</p>
                </div>
            ) : (
                <section className="card">
                    <div className="mb-3 flex flex-wrap items-center gap-3">
                        <label className="flex items-center gap-2 text-sm">
                            <input type="checkbox" className="accent-[var(--brand)] size-4" checked={allOn} onChange={() => setSel(allOn ? new Set() : new Set(labels.map((l) => l.id)))} />
                            Pilih semua ({labels.length})
                        </label>
                        {labels.some((l) => l.downloaded) && (
                            <button type="button" className="text-brand text-[13px] font-medium" onClick={() => setSel(fresh())}>
                                Pilih yang belum diunduh
                            </button>
                        )}
                        <Btn variant="primary" className="ml-auto" onClick={download} disabled={chosen.length === 0 || progress !== null}>
                            <Download className="size-4" /> {progress ?? `Unduh PDF (${chosen.length} resi)`}
                        </Btn>
                    </div>
                    <ul className="grid gap-1.5">
                        {labels.map((l) => (
                            <li key={l.id}>
                                <label className={'flex cursor-pointer items-center gap-3 rounded-xl border p-2.5 ' + (sel.has(l.id) ? 'border-brand bg-brand-soft' : 'border-line')}>
                                    <input type="checkbox" className="accent-[var(--brand)] size-4" checked={sel.has(l.id)} onChange={() => toggle(l.id)} />
                                    <span className="min-w-0 flex-1">
                                        <Link href={`/orders/${l.id}`} className="num text-sm font-medium" onClick={(e) => e.stopPropagation()}>
                                            {l.number}
                                        </Link>
                                        <span className="text-ink-3 block truncate text-[12.5px]">
                                            {l.customer} · {l.courier ?? 'resi manual'}
                                            {l.waybill_id && <span className="num"> · {l.waybill_id}</span>}
                                        </span>
                                    </span>
                                    {canSend && l.waybill_id && (
                                        <span className="flex shrink-0 items-center gap-1.5" onClick={(e) => e.stopPropagation()}>
                                            {l.sent && <span className="bg-ok-soft text-ok rounded-full px-2.5 py-0.5 text-[12px] font-medium" title={`Terkirim ${l.sent}`}>Terkirim</span>}
                                            {waLink(l.phone) && (
                                                <a
                                                    href={`${waLink(l.phone)}?text=${encodeURIComponent(resiText(l))}`}
                                                    target="_blank"
                                                    rel="noopener"
                                                    onClick={() => router.post('/labels/sent', { order_ids: [l.id] }, { preserveScroll: true, preserveState: true })}
                                                    className="border-line hover:border-ink-3 inline-flex h-8 items-center gap-1.5 rounded-lg border px-2.5 text-[13px] font-medium"
                                                >
                                                    <Send className="size-3.5" /> {l.sent ? 'Kirim lagi' : 'Kirim ke customer'}
                                                </a>
                                            )}
                                        </span>
                                    )}
                                    {l.downloaded && (
                                        <span className="bg-warn-soft text-warn shrink-0 rounded-full px-2.5 py-0.5 text-[12px] font-medium" title={`Diunduh ${l.downloaded}`}>
                                            Sudah diunduh
                                        </span>
                                    )}
                                    <span className="text-ink-3 text-right text-[12.5px]">
                                        {l.status}
                                        <span className="block">{l.at}</span>
                                    </span>
                                </label>
                            </li>
                        ))}
                    </ul>
                    <p className="text-ink-3 mt-3 text-[12.5px]">Gambar resi disiapkan di perangkat ini, jadi pemrosesan puluhan resi bisa memakan beberapa detik.</p>
                </section>
            )}
        </ErpLayout>
    );
}
