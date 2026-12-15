import { type Cancelled } from '@/components/warehouse/bits';

/** Tab "Dibatalkan": pesanan dan resi yang tidak boleh dipacking atau ditempel. */
export function TabBatal({ cancelled, cancelCount }: { cancelled: Cancelled; cancelCount: number }) {
    return (
        <>
            {(
                <div className="grid gap-4">
                    {cancelCount === 0 && (
                        <div className="card py-14 text-center">
                            <p className="font-medium">Tidak ada pesanan atau resi yang dibatalkan.</p>
                            <p className="text-ink-3 mt-1 text-sm">Yang batal dalam 30 hari terakhir tampil di sini.</p>
                        </div>
                    )}
                    {cancelled.pending.length > 0 && (
                        <section className="card border-bad border">
                            <h2 className="text-bad font-display mb-1 text-lg leading-tight font-semibold">Resi masih aktif, perlu dibatalkan di Everpro ({cancelled.pending.length})</h2>
                            <p className="text-ink-3 mb-3 text-[13px]">Pesanannya sudah batal. Jangan tempel resi ini di paket. Minta Admin/Owner membatalkannya di web Everpro.</p>
                            <ul className="grid gap-2">
                                {cancelled.pending.map((p) => (
                                    <li key={p.order_id} className="border-line rounded-xl border p-3">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <b className="num font-medium">{p.number}</b>
                                            <span className="text-ink-2 text-sm">{p.customer}</span>
                                        </div>
                                        <p className="text-ink-3 mt-1 text-[13px]">
                                            {p.courier} · resi <span className="num">{p.waybill_id ?? 'belum keluar'}</span>
                                        </p>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}
                    {cancelled.orders.length > 0 && (
                        <section className="card">
                            <h2 className="font-display mb-1 text-lg leading-tight font-semibold">Pesanan dibatalkan ({cancelled.orders.length})</h2>
                            <p className="text-ink-3 mb-3 text-[13px]">Jangan dipacking. Kitab dari gudang otomatis kembali ke stok setelah pembatalan disetujui.</p>
                            <ul className="grid gap-2">
                                {cancelled.orders.map((o) => (
                                    <li key={o.id} className="border-line rounded-xl border p-3">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <b className="num font-medium">{o.number}</b>
                                            <span className="text-ink-2 text-sm">{o.customer}</span>
                                            <span className={'ml-auto rounded-full px-2.5 py-0.5 text-[12px] font-medium ' + (o.final ? 'bg-bad-soft text-bad' : 'bg-warn-soft text-warn')}>{o.final ? 'Dibatalkan' : 'Diajukan batal'}</span>
                                        </div>
                                        <p className="text-ink-3 mt-1 text-[13px]">
                                            {o.at}
                                            {o.reason ? ` · alasan: ${o.reason}` : ''}
                                            {o.resi ? ` · resi ${o.resi}` : ''}
                                        </p>
                                        {o.items.length > 0 && <p className="text-ink-2 mt-1 text-[13px]">{o.items.join(', ')}</p>}
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}
                    {cancelled.labels.length > 0 && (
                        <section className="card">
                            <h2 className="font-display mb-1 text-lg leading-tight font-semibold">Resi dibatalkan ({cancelled.labels.length})</h2>
                            <p className="text-ink-3 mb-3 text-[13px]">Resi kurir ini sudah tidak berlaku. Jangan ditempel di paket.</p>
                            <ul className="grid gap-2">
                                {cancelled.labels.map((l, k) => (
                                    <li key={k} className="border-line rounded-xl border p-3">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <b className="num font-medium">{l.number}</b>
                                            <span className="text-ink-2 text-sm">{l.customer}</span>
                                            {l.rebook && <span className="bg-warn-soft text-warn ml-auto rounded-full px-2.5 py-0.5 text-[12px] font-medium">Perlu booking ulang di tab Siap packing</span>}
                                        </div>
                                        <p className="text-ink-3 mt-1 text-[13px]">
                                            {l.courier} · resi <span className="num">{l.waybill_id ?? 'belum keluar'}</span> · {l.at}
                                        </p>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}
                </div>
            )}
        </>
    );
}
