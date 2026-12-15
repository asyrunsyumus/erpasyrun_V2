import { Btn } from '@/components/erp';
import { IconTitle, type IndoOrder, Photo } from '@/components/warehouse/bits';
import { router } from '@inertiajs/react';
import { Check, Truck } from 'lucide-react';
import { useState } from 'react';

/** Tab "Supplier Indo": pesanan yang dipesan ke supplier dan ditunggu datang. */
export function TabIndo({ indo }: { indo: IndoOrder[] }) {
    const [busy, setBusy] = useState<string | null>(null);

    return (
        <>
            {
                (indo.length === 0 ? (
                    <div className="card py-14 text-center">
                        <p className="font-medium">Tidak ada kiriman supplier Indonesia yang ditunggu.</p>
                        <p className="text-ink-3 mt-1 text-sm">Muncul di sini setelah Admin menandai pesanan sudah dipesan ke supplier.</p>
                    </div>
                ) : (
                    <div className="grid gap-4">
                        {indo.map((o) => (
                            <section key={o.id} className="card">
                                <IconTitle icon={<Truck className="size-[18px]" />} title={o.number} hint={`${o.customer} · dipesan ${o.ordered}`}>
                                    <Btn
                                        variant="primary"
                                        size="sm"
                                        disabled={busy === 'i' + o.id}
                                        onClick={() => {
                                            setBusy('i' + o.id);
                                            router.post(`/warehouse/indo/${o.id}/receive`, {}, { preserveScroll: true, onFinish: () => setBusy(null) });
                                        }}
                                    >
                                        <Check className="size-4" /> Barang sudah sampai
                                    </Btn>
                                </IconTitle>
                                <ul className="grid gap-2">
                                    {o.items.map((i) => (
                                        <li key={i.product_id} className="border-line flex items-center gap-3 rounded-xl border p-2.5">
                                            <Photo id={i.product_id} has={i.has_photo} cls="h-14 w-10" />
                                            <div className="min-w-0 flex-1">
                                                {i.title_ar && <span className="ar block text-left text-[16px]">{i.title_ar}</span>}
                                                <span className="text-ink-2 text-[14px]">{i.title_latin}</span>
                                                {i.supplier && <span className="text-ink-3 block text-[12px]">{i.supplier}</span>}
                                            </div>
                                            <span className="font-display num text-lg font-semibold">×{i.qty}</span>
                                        </li>
                                    ))}
                                </ul>
                            </section>
                        ))}
                    </div>
                ))}
        </>
    );
}
