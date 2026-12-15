import { Badge, Btn, ErrorBanner, PageHeader, Segmented } from '@/components/erp';
import ErpLayout from '@/layouts/erp-layout';
import { courierName } from '@/lib/courier';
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
    return `Assalamu'alaikum ${l.customer}, pesanan ${l.number} sudah dikirim via ${courierName(l.courier, l.service)}. Nomor resi: ${l.waybill_id}. Jazakumullahu khairan.`;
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
            if (n.has(id)) n.delete(id);
            else n.add(id);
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

    const sending = scope === 'kirim';

    return (
        <ErpLayout>
            <Head title="Cetak Resi" />
            <PageHeader title="Resi" subtitle={sending ? 'Kirim nomor resi ke customer lewat WhatsApp, satu per satu.' : 'Pilih resi lalu unduh sekaligus sebagai satu PDF.'} />

            <div className="mb-3 overflow-x-auto">
                <Segmented
                    value={sending ? 'kirim' : 'cetak'}
                    options={[{ value: 'cetak', label: 'Cetak resi' }, ...(canSend ? [{ value: 'kirim', label: 'Kirim ke customer' }] : [])]}
                    onChange={(v) => changeScope(v === 'kirim' ? 'kirim' : 'siap')}
                />
            </div>
            {!sending && (
                <div className="mb-4 flex flex-wrap items-center gap-x-4 gap-y-1">
                    {(
                        [
                            ['siap', 'Siap packing'],
                            ['hari', 'Hari ini'],
                            ['minggu', '7 hari terakhir'],
                        ] as [Scope, string][]
                    ).map(([v, label]) => (
                        <button key={v} type="button" onClick={() => changeScope(v)} className={'text-sm font-medium ' + (scope === v ? 'text-brand underline underline-offset-4' : 'text-ink-3 hover:text-ink-2')}>
                            {label}
                        </button>
                    ))}
                    <span className="text-ink-3 ml-auto text-[13px]">Ukuran resi 10 × 15 cm, satu halaman per resi.</span>
                </div>
            )}
            <ErrorBanner message={err} />

            {labels.length === 0 ? (
                <div className="card py-14 text-center">
                    <p className="font-medium">{sending ? 'Semua resi sudah dikirim ke customer.' : 'Belum ada resi di pilihan ini.'}</p>
                    <p className="text-ink-3 mt-1 text-sm">{sending ? 'Resi baru muncul di sini begitu nomornya keluar.' : 'Resi muncul otomatis setelah Tim Gudang membooking kurir.'}</p>
                </div>
            ) : sending ? (
                <section className="card">
                    <ul className="grid gap-1.5">
                        {labels.map((l) => (
                            <li key={l.id} className="border-line flex flex-wrap items-center gap-3 rounded-xl border p-2.5">
                                <span className="min-w-0 flex-1">
                                    <Link href={`/orders/${l.id}`} className="num text-sm font-medium">
                                        {l.number}
                                    </Link>
                                    <span className="text-ink-3 block truncate text-[13px]">
                                        {l.customer} · {l.courier ?? 'resi manual'}
                                        {l.waybill_id && <span className="num"> · {l.waybill_id}</span>}
                                    </span>
                                </span>
                                {l.sent && (
                                    <Badge tone="ok" title={`Terkirim ${l.sent}`}>
                                        Terkirim
                                    </Badge>
                                )}
                                {waLink(l.phone) ? (
                                    <a
                                        href={`${waLink(l.phone)}?text=${encodeURIComponent(resiText(l))}`}
                                        target="_blank"
                                        rel="noopener"
                                        onClick={() => router.post('/labels/sent', { order_ids: [l.id] }, { preserveScroll: true, preserveState: true })}
                                        className={'inline-flex h-[34px] items-center gap-1.5 rounded-[10px] px-3 text-sm font-medium ' + (l.sent ? 'border-line hover:border-ink-3 border' : 'bg-brand text-white hover:opacity-95')}
                                    >
                                        <Send className="size-4" /> {l.sent ? 'Kirim lagi' : 'Kirim ke customer'}
                                    </a>
                                ) : (
                                    <Badge tone="warn">Nomor WhatsApp kosong</Badge>
                                )}
                            </li>
                        ))}
                    </ul>
                </section>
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
                                        <span className="text-ink-3 block truncate text-[13px]">
                                            {l.customer} · {l.courier ?? 'resi manual'}
                                            {l.waybill_id && <span className="num"> · {l.waybill_id}</span>}
                                        </span>
                                    </span>
                                    {l.downloaded && (
                                        <Badge tone="neutral" title={`Diunduh ${l.downloaded}`}>
                                            Sudah diunduh
                                        </Badge>
                                    )}
                                    <span className="text-ink-3 text-right text-[13px]">
                                        {l.status}
                                        <span className="block">{l.at}</span>
                                    </span>
                                </label>
                            </li>
                        ))}
                    </ul>
                    <p className="text-ink-3 mt-3 text-[13px]">Gambar resi disiapkan di perangkat ini, jadi pemrosesan puluhan resi bisa memakan beberapa detik.</p>
                </section>
            )}
        </ErpLayout>
    );
}
