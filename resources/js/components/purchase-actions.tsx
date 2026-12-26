import { Btn, Field, inputCls, Modal } from '@/components/erp';
import { kg } from '@/lib/format';
import type { NeedDetail } from '@/pages/purchases/index';
import { useForm } from '@inertiajs/react';
import { Plane } from 'lucide-react';
import { useState } from 'react';

export interface BaggageItem {
    key: string;
    id: number;
    restock: boolean;
    title_latin: string;
    title_ar: string | null;
    qty: number;
    grams: number;
    for: string;
    bought: boolean;
}
export interface BaggageSchedule {
    id: number;
    date: string;
    upcoming: boolean;
    quota_grams: number | null;
    used_grams: number;
    items: BaggageItem[];
}
export interface HoldTarget {
    title: string;
    reason: 'kosong' | 'batal';
    needs: NeedDetail[];
    restockId?: number;
}
export interface MoveTarget {
    title: string;
    loadItemIds: number[];
    restockIds: number[];
    /** Jadwal asal; tidak ditawarkan sebagai tujuan bila hanya satu. */
    from: number[];
}

const room = (s: BaggageSchedule) => (s.quota_grams === null ? 'tanpa batas' : `sisa ${kg(Math.max(0, s.quota_grams - s.used_grams))}`);

/** Tandai kosong / batal beli: pilih pesanan mana saja yang kena. */
export function HoldModal({ target, onClose }: { target: HoldTarget; onClose: () => void }) {
    const isRestock = target.restockId !== undefined;
    const form = useForm({ need_ids: target.needs.map((n) => n.id), restock_ids: isRestock ? [target.restockId!] : [], reason: target.reason, note: '' });
    const kosong = target.reason === 'kosong';
    const toggle = (id: number) => form.setData('need_ids', form.data.need_ids.includes(id) ? form.data.need_ids.filter((x) => x !== id) : [...form.data.need_ids, id]);

    return (
        <Modal
            open
            onClose={onClose}
            title={kosong ? 'Tandai kitab kosong?' : 'Batal beli kitab ini?'}
            description={`Kitab keluar dari daftar belanja, kuota bagasinya dilepas otomatis, dan ${isRestock ? 'Owner' : 'Admin'} diberi tahu.`}
        >
            <form
                className="grid gap-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post('/purchases/hold', { preserveScroll: true, onSuccess: onClose });
                }}
            >
                <p className="bg-soft rounded-xl p-3 text-sm font-medium">{target.title}</p>
                {!isRestock && (
                    <fieldset className="grid gap-1.5">
                        <legend className="mb-1.5 text-sm font-medium">Untuk pesanan</legend>
                        {target.needs.map((n) => (
                            <label key={n.id} className="border-line num flex items-center gap-3 rounded-[10px] border px-3 py-2.5 text-sm">
                                <input type="checkbox" className="accent-brand size-4" checked={form.data.need_ids.includes(n.id)} onChange={() => toggle(n.id)} />
                                <span className="flex-1">
                                    {n.number}
                                    <small className="text-ink-3 block text-[13px]">{n.schedules.length ? `Bagasi ${n.schedules.join(', ')}` : 'Belum masuk jadwal bagasi'}</small>
                                </span>
                                <span>{n.qty} buah</span>
                            </label>
                        ))}
                    </fieldset>
                )}
                {form.errors.need_ids && <p className="text-bad text-[13px]">{form.errors.need_ids}</p>}
                <Field label={kosong ? 'Catatan (opsional)' : 'Alasan batal'} error={form.errors.note}>
                    <input
                        className={inputCls}
                        maxLength={150}
                        required={!kosong}
                        value={form.data.note}
                        onChange={(e) => form.setData('note', e.target.value)}
                        placeholder={kosong ? 'mis. cetakan habis, ada lagi bulan depan' : 'mis. harganya naik dua kali lipat'}
                    />
                </Field>
                <div className="flex justify-end gap-2">
                    <Btn type="button" onClick={onClose}>
                        Kembali
                    </Btn>
                    <Btn variant="primary" className="!bg-bad" disabled={form.processing || (!isRestock && form.data.need_ids.length === 0)}>
                        {kosong ? 'Tandai kosong' : 'Batal beli'}
                    </Btn>
                </div>
            </form>
        </Modal>
    );
}

export function MoveModal({ target, schedules, onClose }: { target: MoveTarget; schedules: BaggageSchedule[]; onClose: () => void }) {
    const form = useForm<{ load_item_ids: number[]; restock_ids: number[]; target_id: number | '' }>({ load_item_ids: target.loadItemIds, restock_ids: target.restockIds, target_id: '' });
    const options = schedules.filter((s) => s.upcoming && !(target.from.length === 1 && target.from[0] === s.id));

    return (
        <Modal open onClose={onClose} title="Pindah jadwal bagasi" description="Kuota di jadwal lama dilepas dan dipakai pesanan lain yang menunggu.">
            <form
                className="grid gap-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post('/purchases/move', { preserveScroll: true, onSuccess: onClose });
                }}
            >
                <p className="bg-soft rounded-xl p-3 text-sm font-medium">{target.title}</p>
                {options.length === 0 ? (
                    <p className="text-warn text-sm">Belum ada jadwal bagasi lain yang akan berangkat. Minta Owner membuat jadwal baru dulu.</p>
                ) : (
                    <Field label="Pindah ke jadwal" error={form.errors.target_id}>
                        <select className={inputCls} value={form.data.target_id} onChange={(e) => form.setData('target_id', e.target.value ? Number(e.target.value) : '')} required>
                            <option value="">— pilih —</option>
                            {options.map((s) => (
                                <option key={s.id} value={s.id}>
                                    {s.date} · {room(s)}
                                </option>
                            ))}
                        </select>
                    </Field>
                )}
                <div className="flex justify-end gap-2">
                    <Btn type="button" onClick={onClose}>
                        Kembali
                    </Btn>
                    <Btn variant="primary" disabled={form.processing || !form.data.target_id}>
                        Pindahkan
                    </Btn>
                </div>
            </form>
        </Modal>
    );
}

/** Isi setiap jadwal bagasi; centang kitab yang tidak jadi ikut, lalu pindahkan. */
export function BaggageTab({ schedules, onMove }: { schedules: BaggageSchedule[]; onMove: (t: MoveTarget) => void }) {
    const [picked, setPicked] = useState<string[]>([]);
    if (schedules.length === 0) {
        return (
            <div className="card py-14 text-center">
                <p className="font-medium">Belum ada jadwal bagasi.</p>
                <p className="text-ink-3 mt-1 text-sm">Owner membuatnya di menu Jadwal Bagasi. Kitab dipasang otomatis sesuai kuota.</p>
            </div>
        );
    }

    return (
        <div className="grid gap-4">
            {schedules.map((s) => {
                const mine = s.items.filter((i) => picked.includes(i.key));
                return (
                    <section key={s.id} className="card">
                        <div className="flex flex-wrap items-center gap-3">
                            <Plane className="text-brand size-5" />
                            <div className="min-w-[200px] flex-1">
                                <h2 className="font-display num text-lg font-semibold">{s.date}</h2>
                                <p className="text-ink-3 num text-sm">
                                    {kg(s.used_grams)} terpakai · {room(s)}
                                    {!s.upcoming && ' · tanggal sudah lewat, belum diterima gudang'}
                                </p>
                            </div>
                            {s.items.length > 0 && (
                                <Btn
                                    size="sm"
                                    disabled={mine.length === 0}
                                    onClick={() =>
                                        onMove({
                                            title: mine.length === 1 ? `${mine[0].title_latin} ×${mine[0].qty}` : `${mine.length} kitab · ${kg(mine.reduce((t, i) => t + i.grams, 0))}`,
                                            loadItemIds: mine.filter((i) => !i.restock).map((i) => i.id),
                                            restockIds: mine.filter((i) => i.restock).map((i) => i.id),
                                            from: [s.id],
                                        })
                                    }
                                >
                                    Pindahkan{mine.length > 0 && ` (${mine.length})`}
                                </Btn>
                            )}
                        </div>
                        {s.items.length === 0 ? (
                            <p className="text-ink-3 mt-3 text-sm">Belum ada kitab di jadwal ini.</p>
                        ) : (
                            <div className="divide-line border-line mt-3 grid divide-y border-t">
                                {s.items.map((i) => (
                                    <label key={i.key} className="hover:bg-soft num flex cursor-pointer items-center gap-3 px-1 py-2.5">
                                        <input
                                            type="checkbox"
                                            className="accent-brand size-4 shrink-0"
                                            checked={picked.includes(i.key)}
                                            onChange={() => setPicked((p) => (p.includes(i.key) ? p.filter((k) => k !== i.key) : [...p, i.key]))}
                                        />
                                        <span className="min-w-0 flex-1">
                                            {i.title_ar && <span className="ar block text-left">{i.title_ar}</span>}
                                            <span className="text-[14px]">{i.title_latin}</span>
                                            <small className="text-ink-3 block text-[13px]">
                                                {i.for} · {i.bought ? 'sudah dibeli' : 'belum selesai dibeli'}
                                            </small>
                                        </span>
                                        <span className="text-right text-sm whitespace-nowrap">
                                            ×{i.qty}
                                            <small className="text-ink-3 block text-[13px]">{kg(i.grams)}</small>
                                        </span>
                                    </label>
                                ))}
                            </div>
                        )}
                    </section>
                );
            })}
        </div>
    );
}
