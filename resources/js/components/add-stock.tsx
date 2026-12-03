import { Btn, Field, inputCls, Modal, MoneyInput } from '@/components/erp';
import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';

export interface StockProduct {
    id: number;
    sku: string;
    title_latin: string;
    title_ar: string | null;
}

/** Tambah stok ready: kitab yang sudah ada fisiknya di Indonesia. Kitab tetap (dari daftar Produk) atau dipilih (dari Belanja Mesir). */
export function AddStockModal({ open, onClose, product, products, isOwner }: { open: boolean; onClose: () => void; product?: StockProduct | null; products?: StockProduct[]; isOwner: boolean }) {
    const [pid, setPid] = useState<number | ''>('');
    const [qty, setQty] = useState<number | ''>('');
    const [cost, setCost] = useState<number | ''>('');
    const [note, setNote] = useState('');
    const [busy, setBusy] = useState(false);
    const [errs, setErrs] = useState<Record<string, string>>({});

    useEffect(() => {
        if (open) {
            setPid(product?.id ?? '');
            setQty('');
            setCost('');
            setNote('');
            setErrs({});
        }
    }, [open, product?.id]);

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        if (!pid) return;
        setBusy(true);
        router.post(
            `/products/${pid}/stock`,
            { qty, unit_cost: isOwner && cost !== '' ? cost : null, note: note || null },
            {
                preserveScroll: true,
                onError: (e) => setErrs(e),
                onSuccess: () => onClose(),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <Modal open={open} onClose={onClose} title="Tambah stok ready" description="Untuk kitab yang sudah ada fisiknya di Indonesia. Stok langsung bertambah dan tercatat di riwayat stok.">
            <form onSubmit={submit} className="grid gap-3">
                {product ? (
                    <div className="bg-soft rounded-xl p-3 text-sm">
                        {product.title_ar && <span className="ar block text-left">{product.title_ar}</span>}
                        <b className="font-medium">{product.title_latin}</b> <span className="text-ink-3">· {product.sku}</span>
                    </div>
                ) : (
                    <Field label="Kitab">
                        <select className={inputCls} value={pid} onChange={(e) => setPid(e.target.value ? Number(e.target.value) : '')} required>
                            <option value="">— pilih kitab —</option>
                            {(products ?? []).map((p) => (
                                <option key={p.id} value={p.id}>
                                    {p.title_latin} ({p.sku})
                                </option>
                            ))}
                        </select>
                    </Field>
                )}
                <Field label="Jumlah ditambahkan" error={errs.qty}>
                    <input
                        className={inputCls + ' num text-lg'}
                        inputMode="numeric"
                        value={qty}
                        autoFocus
                        required
                        onChange={(e) => {
                            const d = e.target.value.replace(/\D/g, '');
                            setQty(d === '' ? '' : Number(d));
                        }}
                    />
                </Field>
                {isOwner && (
                    <Field label="Modal per kitab (Rp, opsional)" error={errs.unit_cost} hint="Dipakai untuk menghitung rata-rata modal (HPP). Kosongkan bila tidak tahu.">
                        <MoneyInput value={cost} onChange={setCost} />
                    </Field>
                )}
                <Field label="Catatan (opsional)" error={errs.note}>
                    <input className={inputCls} value={note} onChange={(e) => setNote(e.target.value)} placeholder="mis. titipan dari Mesir, stok lama ditemukan" />
                </Field>
                <div className="flex justify-end gap-2">
                    <Btn type="button" onClick={onClose}>
                        Batal
                    </Btn>
                    <Btn variant="primary" disabled={busy || !pid || !qty}>
                        {busy ? 'Menyimpan…' : 'Tambah stok'}
                    </Btn>
                </div>
            </form>
        </Modal>
    );
}
