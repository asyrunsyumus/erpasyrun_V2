import { BookCourier } from '@/components/book-courier';
import { Badge, Btn } from '@/components/erp';
import { WaybillEntry } from '@/components/resi-panel';
import { Box, IconTitle, type Group, type PackItem, Photo } from '@/components/warehouse/bits';
import { courierName } from '@/lib/courier';
import { router } from '@inertiajs/react';
import { Package, Printer, Truck, User } from 'lucide-react';
import { useState } from 'react';

/** Tab "Siap packing": centang kitab per pesanan, cek kurir dan resi, lalu Selesai. */
export function TabPacking({ groups }: { groups: Group[] }) {
    const [busy, setBusy] = useState<string | null>(null);
    const toggle = (item: PackItem) => router.post(`/warehouse/items/${item.id}/check`, { checked: !item.checked }, { preserveScroll: true, preserveState: true });

    return (
        <>
            {
                (groups.length === 0 ? (
                    <div className="card py-14 text-center">
                        <p className="font-medium">Tidak ada pesanan yang siap dipacking.</p>
                    </div>
                ) : (
                    <div className="grid gap-4">
                        {groups.map((g) => (
                            <section key={g.customer} className="card">
                                <IconTitle icon={<User className="size-[18px]" />} title={g.customer} hint={`${g.city ?? '—'} · ${g.orders.length} pesanan`} />
                                <div className="grid gap-3">
                                    {g.orders.map((o) => {
                                        const done = o.items.filter((i) => i.checked).length;
                                        const all = done === o.items.length;
                                        return (
                                            <div key={o.id} className="border-line rounded-xl border">
                                                <div className="flex flex-wrap items-center gap-2 px-3 pt-3">
                                                    <b className="num font-semibold">{o.number}</b>
                                                    <span className="text-ink-3 text-[13px]">{o.channel === 'shopee' ? 'Shopee' : 'WhatsApp'}</span>
                                                    <span className="ml-auto">
                                                        <Badge tone={all ? 'ok' : 'neutral'}>
                                                            {all ? 'Semua tercentang' : `${done}/${o.items.length} tercentang`}
                                                        </Badge>
                                                    </span>
                                                </div>

                                                <div className="divide-line mt-2 grid divide-y px-3">
                                                    {o.items.map((i) => (
                                                        <div key={i.id} className={'-mx-3 flex items-center gap-3 px-3 py-2 ' + (i.checked ? 'bg-ok-soft' : '')}>
                                                            <Box label={`Packing ${i.title_latin}`} checked={i.checked} onClick={() => toggle(i)} />
                                                            <Photo id={i.product_id} has={i.has_photo} cls="h-11 w-8" />
                                                            <span className="min-w-0 flex-1">
                                                                {i.title_ar && <span className="ar block text-left">{i.title_ar}</span>}
                                                                <span className="text-ink-2 text-[13px]">{i.title_latin}</span>
                                                            </span>
                                                            <span className="font-display num text-lg font-semibold">×{i.qty}</span>
                                                        </div>
                                                    ))}
                                                </div>

                                                <div className="border-line mt-1 border-t px-3 py-3">
                                                    {o.shipment ? (
                                                        <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                                                            <Truck className="text-brand size-[18px] shrink-0" />
                                                            <div className="min-w-0 flex-1">
                                                                <p className="text-sm font-medium">
                                                                    {courierName(o.shipment.courier, o.shipment.service)}
                                                                    {o.shipment.is_test && <span className="text-ink-3 font-normal"> · uji coba</span>}
                                                                </p>
                                                                <p className="text-ink-3 text-[13px]">{o.shipment.type === 'pickup' ? `Dijemput ${o.shipment.pickup_at ?? ''}` : 'Diantar ke agen kurir'}</p>
                                                            </div>
                                                            <div className="text-right">
                                                                <p className="text-ink-3 text-[12px]">Resi</p>
                                                                {o.shipment.waybill_id ? <p className="num text-base font-semibold select-all">{o.shipment.waybill_id}</p> : <p className="text-warn text-sm font-medium">belum keluar</p>}
                                                            </div>
                                                            {o.shipment.can_refresh && (
                                                                <div className="flex w-full flex-wrap items-center gap-x-4 gap-y-1">
                                                                    {!o.shipment.waybill_id && (
                                                                        <button type="button" className="text-brand text-[13px] font-medium" onClick={() => router.post(`/warehouse/orders/${o.id}/shipping/refresh`, {}, { preserveScroll: true })}>
                                                                            Cek resi sekarang
                                                                        </button>
                                                                    )}
                                                                    <WaybillEntry action={`/warehouse/orders/${o.id}/shipping/waybill`} reference={o.number} current={o.shipment.waybill_id} />
                                                                </div>
                                                            )}
                                                        </div>
                                                    ) : o.paid ? (
                                                        <div className="flex flex-wrap items-center gap-2.5">
                                                            <Truck className="text-brand size-[18px] shrink-0" />
                                                            <p className="min-w-0 flex-1 text-sm">
                                                                {o.has_courier ? (
                                                                    <>
                                                                        Ekspedisi: <b className="font-medium">{o.courier}</b>
                                                                    </>
                                                                ) : (
                                                                    <span className="text-warn">Belum ada ekspedisi pilihan</span>
                                                                )}
                                                            </p>
                                                            <BookCourier orderId={o.id} orderNumber={o.number} courier={o.courier} hasCourier={o.has_courier} />
                                                        </div>
                                                    ) : (
                                                        <p className="text-warn text-sm">Menunggu pelunasan sebelum kurir dibooking.</p>
                                                    )}
                                                </div>

                                                <div className="bg-soft flex flex-wrap items-center gap-2.5 rounded-b-xl px-3 py-2.5">
                                                    {o.has_label ? (
                                                        <>
                                                            <a
                                                                href={`/orders/${o.id}/label`}
                                                                target="_blank"
                                                                rel="noopener"
                                                                onClick={() => router.post('/labels/downloaded', { order_ids: [o.id] }, { preserveScroll: true, preserveState: true })}
                                                                className="border-line bg-surface hover:border-ink-3 inline-flex h-[42px] items-center gap-2 rounded-[10px] border px-4 font-medium"
                                                            >
                                                                <Printer className="size-[18px]" /> Lihat / cetak resi
                                                            </a>
                                                            {o.label_downloaded && (
                                                                <Badge tone="neutral" title="Jangan dicetak dua kali">
                                                                    Sudah diunduh · {o.label_downloaded}
                                                                </Badge>
                                                            )}
                                                        </>
                                                    ) : (
                                                        <span className="text-warn text-sm font-medium">Resi belum ada, booking kurir dulu.</span>
                                                    )}
                                                    <Btn
                                                        variant="primary"
                                                        size="lg"
                                                        className="ml-auto"
                                                        disabled={!all || !o.has_label || busy === 'o' + o.id}
                                                        onClick={() => {
                                                            setBusy('o' + o.id);
                                                            router.post(`/warehouse/orders/${o.id}/finish`, {}, { preserveScroll: true, onFinish: () => setBusy(null) });
                                                        }}
                                                        title={!all ? 'Centang semua kitab dulu' : !o.has_label ? 'Resi belum ada' : ''}
                                                    >
                                                        <Package className="size-4" /> Selesai
                                                    </Btn>
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            </section>
                        ))}
                    </div>
                ))}
        </>
    );
}
