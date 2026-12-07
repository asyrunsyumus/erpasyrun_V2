import { Btn, PageHeader } from '@/components/erp';
import ErpLayout from '@/layouts/erp-layout';
import { Head, router } from '@inertiajs/react';
import { Check, ShoppingBag, Truck } from 'lucide-react';
import { useState } from 'react';

interface Item {
    title: string;
    title_ar: string | null;
    qty: number;
    supplier: string | null;
}
interface IndoOrder {
    id: number;
    number: string;
    customer: string;
    status: string;
    note: string | null;
    since: string;
    items: Item[];
}
interface Recap {
    supplier: string;
    total: number;
    items: { title: string; qty: number }[];
}

/**
 * Belanja ke supplier Indonesia. Admin atau Owner memesan ke supplier (lewat WhatsApp/telepon), lalu menandai
 * "sudah dipesan". Tim Gudang mengonfirmasi saat barang sampai; pesanan lalu lanjut ke Siap packing.
 */
export default function Indo({ toOrder, ordered, recap }: { toOrder: IndoOrder[]; ordered: IndoOrder[]; recap: Recap[] }) {
    const [busy, setBusy] = useState<string | null>(null);

    const mark = (ids: number[] | null, key: string) => {
        setBusy(key);
        router.post('/indo/ordered', ids ? { order_ids: ids } : {}, { preserveScroll: true, onFinish: () => setBusy(null) });
    };

    return (
        <ErpLayout>
            <Head title="Belanja Indo" />
            <PageHeader title="Belanja Indo" subtitle="Kitab dari supplier Indonesia. Pesan ke supplier, tandai sudah dipesan, lalu Tim Gudang mengonfirmasi saat barang sampai." />

            <section className="card mb-4">
                <div className="mb-3 flex flex-wrap items-center gap-2.5">
                    <span className="bg-brand-soft text-brand grid size-9 place-items-center rounded-full">
                        <ShoppingBag className="size-[18px]" />
                    </span>
                    <div className="min-w-0 flex-1">
                        <h2 className="font-display text-lg leading-tight font-semibold">Perlu dipesan ke supplier ({toOrder.length})</h2>
                        <p className="text-ink-3 text-[13px]">Pesanan sudah lunas. Setelah dipesan ke supplier, tandai di sini.</p>
                    </div>
                    {toOrder.length > 1 && (
                        <Btn variant="primary" size="sm" disabled={busy !== null} onClick={() => mark(null, 'all')}>
                            <Check className="size-4" /> Tandai semua sudah dipesan
                        </Btn>
                    )}
                </div>

                {toOrder.length === 0 ? (
                    <p className="text-ink-3 text-sm">Tidak ada pesanan yang perlu dipesan ke supplier Indonesia.</p>
                ) : (
                    <>
                        {recap.length > 0 && (
                            <div className="bg-soft mb-3 grid gap-2 rounded-xl p-3">
                                <p className="text-[13px] font-medium">Rekap per supplier</p>
                                {recap.map((r) => (
                                    <div key={r.supplier} className="text-sm">
                                        <b className="font-medium">
                                            {r.supplier} <span className="text-ink-3 font-normal">· {r.total} buah</span>
                                        </b>
                                        <ul className="text-ink-2 text-[13px]">
                                            {r.items.map((i) => (
                                                <li key={i.title}>
                                                    {i.title} <b className="num font-medium">×{i.qty}</b>
                                                </li>
                                            ))}
                                        </ul>
                                    </div>
                                ))}
                            </div>
                        )}
                        <ul className="grid gap-2">
                            {toOrder.map((o) => (
                                <li key={o.id} className="border-line rounded-xl border p-3">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <b className="num font-medium">{o.number}</b>
                                        <span className="text-ink-2 text-sm">{o.customer}</span>
                                        <span className="text-ink-3 text-[12.5px]">· lunas, menunggu dipesan sejak {o.since}</span>
                                        <Btn size="sm" variant="primary" className="ml-auto" disabled={busy !== null} onClick={() => mark([o.id], 'o' + o.id)}>
                                            <Check className="size-4" /> Sudah dipesan
                                        </Btn>
                                    </div>
                                    <ul className="mt-2 grid gap-1 text-sm">
                                        {o.items.map((i, k) => (
                                            <li key={k} className="flex items-baseline gap-2">
                                                <span className="min-w-0 flex-1">
                                                    {i.title}
                                                    {i.supplier && <span className="text-ink-3 text-[12.5px]"> · {i.supplier}</span>}
                                                </span>
                                                <b className="num font-medium">×{i.qty}</b>
                                            </li>
                                        ))}
                                    </ul>
                                </li>
                            ))}
                        </ul>
                    </>
                )}
            </section>

            <section className="card">
                <div className="mb-3 flex items-center gap-2.5">
                    <span className="bg-brand-soft text-brand grid size-9 place-items-center rounded-full">
                        <Truck className="size-[18px]" />
                    </span>
                    <div>
                        <h2 className="font-display text-lg leading-tight font-semibold">Dalam perjalanan ({ordered.length})</h2>
                        <p className="text-ink-3 text-[13px]">Sudah dipesan, menunggu Tim Gudang mengonfirmasi barang sampai.</p>
                    </div>
                </div>
                {ordered.length === 0 ? (
                    <p className="text-ink-3 text-sm">Belum ada.</p>
                ) : (
                    <ul className="grid gap-2">
                        {ordered.map((o) => (
                            <li key={o.id} className="border-line rounded-xl border p-3">
                                <div className="flex flex-wrap items-center gap-2">
                                    <b className="num font-medium">{o.number}</b>
                                    <span className="text-ink-2 text-sm">{o.customer}</span>
                                    <span className="text-ink-3 ml-auto text-[12.5px]">dipesan {o.since}</span>
                                </div>
                                <p className="text-ink-2 mt-1 text-[13px]">{o.items.map((i) => `${i.title} ×${i.qty}`).join(', ')}</p>
                            </li>
                        ))}
                    </ul>
                )}
            </section>
        </ErpLayout>
    );
}
