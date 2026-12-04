import { Btn, Field, inputCls, Modal, MoneyInput } from '@/components/erp';
import { useState } from 'react';

function xsrf(): string {
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}

async function post<T>(url: string, body: unknown): Promise<{ ok: true; data: T } | { ok: false; errors: Record<string, string>; message: string }> {
    const res = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf(), 'X-Requested-With': 'XMLHttpRequest' },
        body: JSON.stringify(body),
    });
    const json = await res.json().catch(() => ({}));
    if (res.ok) return { ok: true, data: json as T };
    const errors: Record<string, string> = {};
    for (const [k, v] of Object.entries((json.errors ?? {}) as Record<string, string[]>)) errors[k] = v[0];
    return { ok: false, errors, message: json.message ?? 'Gagal menyimpan. Coba lagi.' };
}

export interface NewCustomer {
    id: number;
    code: string;
    name: string;
    type: 'reguler' | 'reseller';
    city: string | null;
    phone: string | null;
}

/** Pembeli belum terdaftar: isi data utama dan langsung terpilih di order. */
export function QuickCustomer({ open, onClose, onCreated }: { open: boolean; onClose: () => void; onCreated: (c: NewCustomer) => void }) {
    const empty = { name: '', type: 'reguler', phone: '', address: '', kelurahan: '', kecamatan: '', city: '', kode_pos: '' };
    const [f, setF] = useState(empty);
    const [errs, setErrs] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const [msg, setMsg] = useState('');
    const set = (k: keyof typeof empty, v: string) => setF((x) => ({ ...x, [k]: v }));

    const save = async (e: React.FormEvent) => {
        e.preventDefault();
        e.stopPropagation();
        setBusy(true);
        setErrs({});
        setMsg('');
        const r = await post<NewCustomer>('/orders/quick/customer', f);
        setBusy(false);
        if (!r.ok) {
            setErrs(r.errors);
            setMsg(Object.keys(r.errors).length ? '' : r.message);
            return;
        }
        onCreated(r.data);
        setF(empty);
        onClose();
    };

    return (
        <Modal open={open} onClose={onClose} title="Pembeli baru" description="Data lengkap bisa dilengkapi nanti di menu Customer. Alamat diperlukan untuk cek ongkir.">
            <form onSubmit={save} className="grid gap-3">
                <Field label="Nama" error={errs.name}>
                    <input className={inputCls} value={f.name} onChange={(e) => set('name', e.target.value)} autoFocus required />
                </Field>
                <div className="grid grid-cols-2 gap-3">
                    <Field label="Tipe (menentukan harga)" error={errs.type}>
                        <select className={inputCls} value={f.type} onChange={(e) => set('type', e.target.value)}>
                            <option value="reguler">Reguler</option>
                            <option value="reseller">Reseller</option>
                        </select>
                    </Field>
                    <Field label="No. HP / WhatsApp" error={errs.phone}>
                        <input className={inputCls} inputMode="tel" value={f.phone} onChange={(e) => set('phone', e.target.value)} />
                    </Field>
                </div>
                <Field label="Alamat" error={errs.address}>
                    <textarea className={inputCls + ' h-16 py-2'} value={f.address} onChange={(e) => set('address', e.target.value)} />
                </Field>
                <div className="grid grid-cols-2 gap-3">
                    <Field label="Kelurahan" error={errs.kelurahan}>
                        <input className={inputCls} value={f.kelurahan} onChange={(e) => set('kelurahan', e.target.value)} />
                    </Field>
                    <Field label="Kecamatan" error={errs.kecamatan}>
                        <input className={inputCls} value={f.kecamatan} onChange={(e) => set('kecamatan', e.target.value)} />
                    </Field>
                    <Field label="Kota / Kabupaten" error={errs.city}>
                        <input className={inputCls} value={f.city} onChange={(e) => set('city', e.target.value)} />
                    </Field>
                    <Field label="Kode pos" error={errs.kode_pos}>
                        <input className={inputCls} inputMode="numeric" value={f.kode_pos} onChange={(e) => set('kode_pos', e.target.value.replace(/\D/g, '').slice(0, 5))} />
                    </Field>
                </div>
                {msg && <p className="text-bad text-[13px]">{msg}</p>}
                <div className="flex justify-end gap-2">
                    <Btn type="button" onClick={onClose}>
                        Batal
                    </Btn>
                    <Btn variant="primary" disabled={busy || !f.name.trim()}>
                        {busy ? 'Menyimpan…' : 'Simpan & pilih'}
                    </Btn>
                </div>
            </form>
        </Modal>
    );
}

/** Kitab belum ada di daftar: tambah ke master produk lalu langsung masuk keranjang. */
export function QuickProduct({ open, onClose, onCreated }: { open: boolean; onClose: () => void; onCreated: (p: { id: number; sku: string }) => void }) {
    const empty = { title_latin: '', title_ar: '', weight_grams: '' as number | '', price_regular: '' as number | '', price_reseller: '' as number | '' };
    const [f, setF] = useState(empty);
    const [errs, setErrs] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const [msg, setMsg] = useState('');

    const save = async (e: React.FormEvent) => {
        e.preventDefault();
        e.stopPropagation();
        setBusy(true);
        setErrs({});
        setMsg('');
        const r = await post<{ id: number; sku: string }>('/orders/quick/product', { ...f, weight_grams: f.weight_grams === '' ? null : f.weight_grams });
        setBusy(false);
        if (!r.ok) {
            setErrs(r.errors);
            setMsg(Object.keys(r.errors).length ? '' : r.message);
            return;
        }
        onCreated(r.data);
        setF(empty);
        onClose();
    };

    return (
        <Modal open={open} onClose={onClose} title="Kitab baru" description="Tersimpan ke daftar Produk. Foto, penulis, dan maktabah bisa dilengkapi nanti di menu Produk.">
            <form onSubmit={save} className="grid gap-3">
                <Field label="Judul (Latin)" error={errs.title_latin}>
                    <input className={inputCls} value={f.title_latin} onChange={(e) => setF({ ...f, title_latin: e.target.value })} autoFocus required />
                </Field>
                <Field label="Judul (Arab, opsional)" error={errs.title_ar}>
                    <input className={inputCls + ' ar'} dir="rtl" value={f.title_ar} onChange={(e) => setF({ ...f, title_ar: e.target.value })} />
                </Field>
                <div className="grid grid-cols-2 gap-3">
                    <Field label="Harga reguler" error={errs.price_regular}>
                        <MoneyInput value={f.price_regular} onChange={(v) => setF({ ...f, price_regular: v })} />
                    </Field>
                    <Field label="Harga reseller (opsional)" error={errs.price_reseller} hint="Kosong = reseller memakai harga reguler.">
                        <MoneyInput value={f.price_reseller} onChange={(v) => setF({ ...f, price_reseller: v })} />
                    </Field>
                </div>
                <Field label="Berat (gram)" error={errs.weight_grams} hint="Boleh dikosongkan, tapi harus diisi sebelum order disimpan.">
                    <input
                        className={inputCls + ' num'}
                        inputMode="numeric"
                        value={f.weight_grams}
                        onChange={(e) => {
                            const d = e.target.value.replace(/\D/g, '');
                            setF({ ...f, weight_grams: d === '' ? '' : Number(d) });
                        }}
                    />
                </Field>
                {msg && <p className="text-bad text-[13px]">{msg}</p>}
                <div className="flex justify-end gap-2">
                    <Btn type="button" onClick={onClose}>
                        Batal
                    </Btn>
                    <Btn variant="primary" disabled={busy || !f.title_latin.trim() || !f.price_regular}>
                        {busy ? 'Menyimpan…' : 'Simpan & tambahkan'}
                    </Btn>
                </div>
            </form>
        </Modal>
    );
}
