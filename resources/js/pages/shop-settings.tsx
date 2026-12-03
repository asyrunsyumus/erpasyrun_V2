import { Btn, Field, inputCls, PageHeader, Segmented } from '@/components/erp';
import ErpLayout from '@/layouts/erp-layout';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { ChevronDown } from 'lucide-react';
import { type ReactNode, useState } from 'react';

type Tab = 'toko' | 'pengiriman' | 'cadangan';
const TABS: { value: Tab; label: string }[] = [
    { value: 'toko', label: 'Toko & Invoice' },
    { value: 'pengiriman', label: 'Pengiriman' },
    { value: 'cadangan', label: 'Cadangan' },
];

/** Tab aktif dibaca dari alamat (?tab=…) supaya tetap sama setelah menyimpan atau memuat ulang. */
function initialTab(): Tab {
    if (typeof window === 'undefined') return 'toko';
    const t = new URLSearchParams(window.location.search).get('tab');
    return TABS.some((x) => x.value === t) ? (t as Tab) : 'toko';
}

/** Lencana status kecil untuk judul panel. */
function Pill({ tone, children }: { tone: 'ok' | 'warn' | 'brand' | 'muted'; children: ReactNode }) {
    const cls = { ok: 'bg-ok-soft text-ok', warn: 'bg-warn-soft text-warn', brand: 'bg-brand-soft text-brand', muted: 'bg-soft text-ink-3' }[tone];
    return <span className={'rounded-full px-2.5 py-0.5 text-[12px] font-medium whitespace-nowrap ' + cls}>{children}</span>;
}

/** Panel lipat: judul dan status selalu terlihat, isinya dibuka bila perlu. */
function Collapsible({ title, hint, badges, defaultOpen = false, children }: { title: string; hint?: string; badges?: ReactNode; defaultOpen?: boolean; children: ReactNode }) {
    const [open, setOpen] = useState(defaultOpen);
    return (
        <section className="card">
            <button type="button" onClick={() => setOpen(!open)} aria-expanded={open} className="flex w-full items-center gap-3 text-left">
                <span className="min-w-0 flex-1">
                    <b className="block text-base font-semibold">{title}</b>
                    {hint && <small className="text-ink-3 text-[12.5px]">{hint}</small>}
                </span>
                <span className="flex flex-wrap items-center justify-end gap-1.5">{badges}</span>
                <ChevronDown className={'text-ink-3 size-5 shrink-0 transition-transform duration-200 ' + (open ? 'rotate-180' : '')} />
            </button>
            {open && <div className="mt-4">{children}</div>}
        </section>
    );
}

/**
 * Unduh cadangan: form HTML biasa (bukan Inertia) agar browser menerima file.
 * Password salah → server mengembalikan ke halaman ini dengan pesan error.
 */
function BackupCard() {
    const { errors, csrf } = usePage().props as unknown as { errors: Record<string, string>; csrf: string };
    const token = csrf;
    return (
        <form method="post" action="/backup" className="card grid max-w-2xl gap-4">
            <input type="hidden" name="_token" value={token} />
            <div>
                <h2 className="text-lg font-semibold">Cadangan data</h2>
                <p className="text-ink-2 mt-1 text-sm">
                    Unduh salinan seluruh data (produk, customer, pesanan, belanja, stok, keuangan) sebagai file .sql. Simpan di luar server, misalnya Google Drive pribadi. Sebaiknya seminggu sekali, dan
                    sebelum perubahan besar.
                </p>
                <p className="text-warn mt-2 text-sm font-medium">File ini rahasia — berisi data pembeli dan akun. Jangan dikirim lewat grup WhatsApp.</p>
            </div>
            <div className="flex flex-wrap items-end gap-3">
                <Field label="Ketik ulang password Anda" error={errors.password} className="w-64">
                    <input type="password" name="password" className={inputCls} autoComplete="current-password" required />
                </Field>
                <Btn variant="primary">Unduh cadangan</Btn>
            </div>
        </form>
    );
}

interface EverproValues {
    configured: boolean;
    has_callback_key: boolean;
    env: 'sandbox' | 'production';
    mode: string | null;
    production_url: string;
    origin_name: string;
    origin_phone: string;
    origin_address: string;
    origin_postal_code: string;
    origin_sub_district: string;
    pkg_length: number;
    pkg_width: number;
    pkg_height: number;
    package_type_id: number;
    couriers: string;
    callback_url: string;
}

interface ShippingValues {
    provider: 'biteship' | 'everpro';
    everpro: EverproValues;
    has_key: boolean;
    has_key_test: boolean;
    has_key_live: boolean;
    env: 'test' | 'live';
    mode: string | null;
    origin_name: string;
    origin_phone: string;
    origin_address: string;
    origin_postal_code: string;
    couriers: string;
    webhook_secret: string;
    webhook_url: string;
}

/** Saklar penyedia pengiriman aktif. Mengembalikan ke penyedia lama cukup memilih dan menyimpan, tanpa deploy. */
function ProviderCard({ s }: { s: ShippingValues }) {
    const { errors } = usePage().props as unknown as { errors: Record<string, string> };
    const [value, setValue] = useState<'biteship' | 'everpro'>(s.provider);
    const opts = [
        { key: 'biteship' as const, name: 'Biteship', ready: s.has_key },
        { key: 'everpro' as const, name: 'Everpro', ready: s.everpro.configured },
    ];
    return (
        <section className="@container card grid gap-4">
            <div>
                <h2 className="text-lg font-semibold">Penyedia pengiriman aktif</h2>
                <p className="text-ink-2 mt-1 text-sm">Dipakai untuk cek ongkir dan booking berikutnya. Pengiriman yang sudah dibooking tetap lewat penyedianya semula, jadi aman untuk berganti atau kembali.</p>
            </div>
            <div className="grid gap-2 @lg:grid-cols-2">
                {opts.map((o) => (
                    <label key={o.key} className={'flex cursor-pointer items-center gap-3 rounded-xl border p-3 ' + (value === o.key ? 'border-brand bg-brand-soft' : 'border-line hover:border-ink-3')}>
                        <input type="radio" name="provider" className="accent-[var(--brand)]" checked={value === o.key} onChange={() => setValue(o.key)} />
                        <span className="min-w-0 flex-1">
                            <b className="block font-medium">{o.name}</b>
                            <small className={o.ready ? 'text-ok' : 'text-warn'}>{o.ready ? 'Kunci sudah diisi' : 'Belum diisi'}</small>
                        </span>
                    </label>
                ))}
            </div>
            {errors.provider && <p className="text-bad text-[13px]">{errors.provider}</p>}
            <div className="flex justify-end">
                <Btn variant="primary" disabled={value === s.provider} onClick={() => router.put('/shop-settings/shipping/provider', { provider: value }, { preserveScroll: true })}>
                    Simpan pilihan
                </Btn>
            </div>
        </section>
    );
}

/** Pengaturan Everpro. Client Key, Client Secret, dan Callback Key hanya bisa diketik/tempel Owner di sini; tidak pernah ditampilkan kembali. */
function EverproCard({ s }: { s: EverproValues }) {
    const { errors } = usePage().props as unknown as { errors: Record<string, string> };
    const form = useForm({
        client_key: '',
        client_secret: '',
        callback_key: '',
        env: s.env,
        production_url: s.production_url,
        origin_name: s.origin_name,
        origin_phone: s.origin_phone,
        origin_address: s.origin_address,
        origin_postal_code: s.origin_postal_code,
        origin_sub_district: s.origin_sub_district,
        pkg_length: s.pkg_length,
        pkg_width: s.pkg_width,
        pkg_height: s.pkg_height,
        package_type_id: s.package_type_id,
        couriers: s.couriers,
    });
    const secretHint = (has: boolean) => (has ? 'Sudah tersimpan (terenkripsi). Kosongkan bila tidak ingin mengganti.' : 'Dari email Everpro.');
    const num = (k: 'pkg_length' | 'pkg_width' | 'pkg_height') => (e: React.ChangeEvent<HTMLInputElement>) => form.setData(k, Number(e.target.value.replace(/\D/g, '')) || 0);
    return (
        <div className="@container grid gap-5">
            <p className="text-ink-2 text-sm">Cek ongkir, booking, resi PDF otomatis, dan status lewat callback.</p>
            <form
                className="grid gap-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.put('/shop-settings/shipping/everpro', { preserveScroll: true, onSuccess: () => form.setData((d) => ({ ...d, client_key: '', client_secret: '', callback_key: '' })) });
                }}
            >
                <div className="grid gap-4 @lg:grid-cols-2">
                    <Field label="Client Key" error={form.errors.client_key} hint={secretHint(s.configured)}>
                        <input type="password" autoComplete="off" className={inputCls} value={form.data.client_key} onChange={(e) => form.setData('client_key', e.target.value.trim())} placeholder={s.configured ? '••••••••••••' : ''} />
                    </Field>
                    <Field label="Client Secret" error={form.errors.client_secret} hint={secretHint(s.configured)}>
                        <input type="password" autoComplete="off" className={inputCls} value={form.data.client_secret} onChange={(e) => form.setData('client_secret', e.target.value.trim())} placeholder={s.configured ? '••••••••••••' : ''} />
                    </Field>
                </div>
                <Field label="Callback Key (x-everpro-key)" error={form.errors.callback_key} hint={secretHint(s.has_callback_key)}>
                    <input type="password" autoComplete="off" className={inputCls} value={form.data.callback_key} onChange={(e) => form.setData('callback_key', e.target.value.trim())} placeholder={s.has_callback_key ? '••••••••••••' : ''} />
                </Field>

                <div className="grid gap-4 @lg:grid-cols-2">
                    <Field label="Mode" error={form.errors.env} hint="Mulai dari sandbox. Pindah ke produksi hanya setelah uji coba berhasil.">
                        <select className={inputCls} value={form.data.env} onChange={(e) => form.setData('env', e.target.value as 'sandbox' | 'production')}>
                            <option value="sandbox">Sandbox (uji coba)</option>
                            <option value="production">Produksi</option>
                        </select>
                    </Field>
                    {form.data.env === 'production' && (
                        <Field label="Alamat API produksi" error={form.errors.production_url} hint="Dari email Everpro.">
                            <input className={inputCls} inputMode="url" placeholder="https://…" value={form.data.production_url} onChange={(e) => form.setData('production_url', e.target.value.trim())} />
                        </Field>
                    )}
                </div>

                <div className="grid gap-4 @lg:grid-cols-2">
                    <Field label="Nama pengirim" error={form.errors.origin_name}>
                        <input className={inputCls} value={form.data.origin_name} onChange={(e) => form.setData('origin_name', e.target.value)} />
                    </Field>
                    <Field label="Telepon pengirim" error={form.errors.origin_phone}>
                        <input className={inputCls} inputMode="tel" value={form.data.origin_phone} onChange={(e) => form.setData('origin_phone', e.target.value)} />
                    </Field>
                </div>
                <Field label="Alamat gudang (asal pengiriman)" error={form.errors.origin_address}>
                    <textarea className={inputCls + ' h-20 py-2'} value={form.data.origin_address} onChange={(e) => form.setData('origin_address', e.target.value)} />
                </Field>
                <div className="grid gap-4 @lg:grid-cols-2">
                    <Field label="Kode pos asal" error={form.errors.origin_postal_code}>
                        <input className={inputCls + ' num'} inputMode="numeric" maxLength={5} value={form.data.origin_postal_code} onChange={(e) => form.setData('origin_postal_code', e.target.value.replace(/\D/g, ''))} />
                    </Field>
                    <Field label="Kelurahan asal" error={form.errors.origin_sub_district} hint="Wajib untuk Everpro.">
                        <input className={inputCls} value={form.data.origin_sub_district} onChange={(e) => form.setData('origin_sub_district', e.target.value)} />
                    </Field>
                </div>

                <div className="grid grid-cols-3 gap-3">
                    <Field label="Panjang paket (cm)" error={form.errors.pkg_length}>
                        <input className={inputCls + ' num'} inputMode="numeric" value={form.data.pkg_length} onChange={num('pkg_length')} />
                    </Field>
                    <Field label="Lebar (cm)" error={form.errors.pkg_width}>
                        <input className={inputCls + ' num'} inputMode="numeric" value={form.data.pkg_width} onChange={num('pkg_width')} />
                    </Field>
                    <Field label="Tinggi (cm)" error={form.errors.pkg_height}>
                        <input className={inputCls + ' num'} inputMode="numeric" value={form.data.pkg_height} onChange={num('pkg_height')} />
                    </Field>
                </div>
                <p className="text-ink-3 -mt-2 text-[12.5px]">Ukuran bawaan satu paket buku. Kurir bisa menagih selisih bila ukuran sebenarnya lebih besar.</p>
                <Field label="Kode logistik yang dicek (opsional)" error={form.errors.couriers} hint="Dipisah koma. Kosongkan untuk semua kurir yang tersedia.">
                    <input className={inputCls} value={form.data.couriers} onChange={(e) => form.setData('couriers', e.target.value)} />
                </Field>

                {errors.everpro && <p className="text-bad text-[13px]">{errors.everpro}</p>}
                <div className="flex flex-wrap justify-end gap-2">
                    <Btn type="button" disabled={!s.configured} onClick={() => router.post('/shop-settings/shipping/everpro/test', {}, { preserveScroll: true })}>
                        Tes koneksi
                    </Btn>
                    <Btn variant="primary" disabled={form.processing || !form.isDirty}>
                        Simpan
                    </Btn>
                </div>
            </form>

            <div className="bg-soft rounded-xl p-4 text-sm">
                <p className="font-medium">Callback Everpro</p>
                <p className="text-ink-2 mt-1">Di dashboard Everpro, menu Pengaturan &gt; Konfigurasi, isi URL callback:</p>
                <p className="num mt-2 break-all select-all">{s.callback_url}</p>
                <p className="text-ink-3 mt-2 text-[12.5px]">Pengamannya header x-everpro-key, memakai Callback Key di atas.</p>
            </div>
        </div>
    );
}

/** Pengaturan Biteship. API key hanya bisa diketik/tempel Owner di sini; tidak pernah ditampilkan kembali. */
function BiteshipCard({ s }: { s: ShippingValues }) {
    const { errors } = usePage().props as unknown as { errors: Record<string, string> };
    const form = useForm({
        api_key: '',
        env: s.env,
        origin_name: s.origin_name,
        origin_phone: s.origin_phone,
        origin_address: s.origin_address,
        origin_postal_code: s.origin_postal_code,
        couriers: s.couriers,
    });
    // Kunci yang ditempel menentukan slotnya dari awalan: biteship_live. = produksi, selain itu uji coba.
    const pasted = form.data.api_key.startsWith('biteship_live.') ? 'live' : form.data.api_key ? 'test' : null;
    const modes = [
        { key: 'test' as const, name: 'Uji coba', has: s.has_key_test || pasted === 'test' },
        { key: 'live' as const, name: 'Produksi', has: s.has_key_live || pasted === 'live' },
    ];
    return (
        <div className="@container grid gap-5">
            <p className="text-ink-2 text-sm">Cek ongkir dan booking kurir langsung dari halaman order.</p>
            <form
                className="grid gap-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.put('/shop-settings/shipping', { preserveScroll: true, onSuccess: () => form.setData('api_key', '') });
                }}
            >
                <Field label="Mode yang dipakai" error={form.errors.env} hint="Kunci uji coba dan produksi disimpan terpisah, jadi bisa berpindah kapan saja tanpa memasukkan ulang.">
                    <div className="grid gap-2 @lg:grid-cols-2">
                        {modes.map((m) => (
                            <label key={m.key} className={'flex items-center gap-3 rounded-xl border p-3 ' + (m.has ? 'cursor-pointer ' : 'opacity-60 ') + (form.data.env === m.key ? 'border-brand bg-brand-soft' : 'border-line')}>
                                <input type="radio" name="biteship_env" className="accent-[var(--brand)]" disabled={!m.has} checked={form.data.env === m.key} onChange={() => form.setData('env', m.key)} />
                                <span className="min-w-0 flex-1">
                                    <b className="block font-medium">{m.name}</b>
                                    <small className={m.has ? 'text-ok' : 'text-warn'}>{m.has ? 'Kunci sudah diisi' : 'Belum diisi'}</small>
                                </span>
                            </label>
                        ))}
                    </div>
                </Field>
                {form.data.env === 'live' && (
                    <p className="bg-warn-soft text-warn rounded-xl p-3 text-[13px]">
                        Mode produksi: booking memanggil kurir sungguhan dan memakai saldo Biteship. Pastikan Order API produksi sudah diaktifkan di dashboard Biteship.
                    </p>
                )}
                <Field
                    label="API key Biteship"
                    error={form.errors.api_key}
                    hint="Tempel kunci uji coba (biteship_test.) atau produksi (biteship_live.); otomatis disimpan ke slot yang sesuai. Kosongkan bila tidak ingin mengganti."
                >
                    <input type="password" autoComplete="off" className={inputCls} value={form.data.api_key} onChange={(e) => form.setData('api_key', e.target.value.trim())} placeholder="biteship_test.… atau biteship_live.…" />
                </Field>
                <div className="grid gap-4 @lg:grid-cols-2">
                    <Field label="Nama pengirim (asal)" error={form.errors.origin_name}>
                        <input className={inputCls} value={form.data.origin_name} onChange={(e) => form.setData('origin_name', e.target.value)} placeholder="Maktabah Asyrun Syumus" />
                    </Field>
                    <Field label="Telepon pengirim" error={form.errors.origin_phone}>
                        <input className={inputCls} inputMode="tel" value={form.data.origin_phone} onChange={(e) => form.setData('origin_phone', e.target.value)} />
                    </Field>
                </div>
                <Field label="Alamat gudang (asal pengiriman)" error={form.errors.origin_address}>
                    <textarea className={inputCls + ' h-20 py-2'} value={form.data.origin_address} onChange={(e) => form.setData('origin_address', e.target.value)} />
                </Field>
                <div className="grid gap-4 @lg:grid-cols-2">
                    <Field label="Kode pos asal" error={form.errors.origin_postal_code}>
                        <input className={inputCls + ' num'} inputMode="numeric" maxLength={5} value={form.data.origin_postal_code} onChange={(e) => form.setData('origin_postal_code', e.target.value.replace(/\D/g, ''))} />
                    </Field>
                    <Field label="Kurir yang dicek" error={form.errors.couriers} hint="Pakai kode kurir, dipisah koma, mis. jne,sicepat. Klik Tes koneksi untuk melihat kode yang tersedia.">
                        <input className={inputCls} value={form.data.couriers} onChange={(e) => form.setData('couriers', e.target.value)} />
                    </Field>
                </div>
                {errors.biteship && <p className="text-bad text-[13px]">{errors.biteship}</p>}
                <div className="flex flex-wrap justify-end gap-2">
                    <Btn type="button" disabled={!s.has_key} onClick={() => router.post('/shop-settings/shipping/test', {}, { preserveScroll: true })}>
                        Tes koneksi
                    </Btn>
                    <Btn variant="primary" disabled={form.processing || !form.isDirty}>
                        Simpan
                    </Btn>
                </div>
            </form>

            {s.webhook_secret && (
                <div className="bg-soft rounded-xl p-4 text-sm">
                    <p className="font-medium">Webhook status pengiriman (opsional)</p>
                    <p className="text-ink-2 mt-1">Di dashboard Biteship, menu Webhook, tambahkan:</p>
                    <dl className="mt-2 grid gap-1.5">
                        <div>
                            <dt className="text-ink-3 text-[12.5px]">URL</dt>
                            <dd className="num select-all break-all">{s.webhook_url}</dd>
                        </div>
                        <div>
                            <dt className="text-ink-3 text-[12.5px]">Nama header (signature key)</dt>
                            <dd className="num select-all">X-Erp-Signature</dd>
                        </div>
                        <div>
                            <dt className="text-ink-3 text-[12.5px]">Secret</dt>
                            <dd className="num select-all break-all">{s.webhook_secret}</dd>
                        </div>
                    </dl>
                    <p className="text-ink-3 mt-2 text-[12.5px]">Event: order.status, order.price, order.waybill_id.</p>
                    <p className="text-ink-3 mt-1 text-[12.5px]">Webhook di Biteship dipasang per mode. Pasang lagi dengan nilai yang sama saat Mode Testing di dashboard Biteship dimatikan (produksi).</p>
                </div>
            )}
        </div>
    );
}

/** Kurs baku EGP → Rupiah (disimpan ×10.000). Semua belanja Mesir baru otomatis memakai angka ini. */
function KursCard({ rate }: { rate: number }) {
    const toText = (r: number) => (r ? (r / 10000).toLocaleString('id-ID', { maximumFractionDigits: 4 }) : '');
    const [text, setText] = useState(toText(rate));
    const form = useForm({ rate });
    const parse = (v: string) => Number(v.replace(/\./g, '').replace(',', '.'));
    return (
        <form
            className="card grid max-w-2xl gap-3"
            onSubmit={(e) => {
                e.preventDefault();
                form.post('/purchases/rate', { preserveScroll: true });
            }}
        >
            <h3 className="text-base font-semibold">Kurs baku (Rp per 1 EGP)</h3>
            <p className="text-ink-3 text-[13px]">Dipakai otomatis untuk setiap belanja Mesir baru. Tim Mesir tidak mengisi kurs. Belanja yang sudah tercatat tidak berubah.</p>
            <div className="flex items-end gap-2">
                <Field label="Kurs" error={(form.errors as Record<string, string>).rate} className="max-w-[200px] flex-1">
                    <input
                        className={inputCls + ' num'}
                        inputMode="decimal"
                        value={text}
                        onChange={(e) => {
                            setText(e.target.value);
                            const n = parse(e.target.value);
                            form.setData('rate', isNaN(n) ? 0 : Math.round(n * 10000));
                        }}
                    />
                </Field>
                <Btn variant="primary" disabled={form.processing || form.data.rate === rate || form.data.rate < 10000}>
                    Simpan kurs
                </Btn>
            </div>
        </form>
    );
}

export default function ShopSettings({ values, shipping, default_rate = 0 }: { values: { shop_phone: string; invoice_bank: string; invoice_note: string }; shipping: ShippingValues; default_rate?: number }) {
    const form = useForm(values);
    const [tab, setTab] = useState<Tab>(initialTab);
    const changeTab = (t: Tab) => {
        setTab(t);
        const url = new URL(window.location.href);
        if (t === 'toko') url.searchParams.delete('tab');
        else url.searchParams.set('tab', t);
        window.history.replaceState(window.history.state, '', url);
    };
    const active = shipping.provider;
    const everproBadges = (
        <>
            {active === 'everpro' && <Pill tone="brand">Dipakai sekarang</Pill>}
            {shipping.everpro.configured ? <Pill tone="ok">Aktif · {shipping.everpro.mode}</Pill> : <Pill tone="warn">Belum diisi</Pill>}
        </>
    );
    const biteshipBadges = (
        <>
            {active === 'biteship' && <Pill tone="brand">Dipakai sekarang</Pill>}
            {shipping.has_key ? <Pill tone="ok">Aktif · {shipping.mode}</Pill> : <Pill tone="warn">Belum diisi</Pill>}
        </>
    );

    return (
        <ErpLayout>
            <Head title="Toko & Invoice" />
            <PageHeader title="Toko & Invoice" subtitle="Data toko untuk invoice, penyedia pengiriman, dan cadangan data." />

            <div className="mb-5 overflow-x-auto">
                <Segmented value={tab} options={TABS} onChange={changeTab} />
            </div>

            {tab === 'toko' && (
            <form
                className="card grid max-w-2xl gap-5"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.put('/shop-settings', { preserveScroll: true });
                }}
            >
                <Field label="Nomor WhatsApp toko" error={form.errors.shop_phone}>
                    <input className={inputCls} inputMode="tel" value={form.data.shop_phone} onChange={(e) => form.setData('shop_phone', e.target.value)} placeholder="0812 …" />
                </Field>
                <Field label="Rekening pembayaran" error={form.errors.invoice_bank} hint="Boleh lebih dari satu baris.">
                    <textarea className={inputCls + ' h-24 py-2'} value={form.data.invoice_bank} onChange={(e) => form.setData('invoice_bank', e.target.value)} placeholder={'BSI 1234567890 a.n. Maktabah Asyrun Syumus'} />
                </Field>
                <Field label="Catatan di bawah invoice" error={form.errors.invoice_note}>
                    <textarea className={inputCls + ' h-24 py-2'} value={form.data.invoice_note} onChange={(e) => form.setData('invoice_note', e.target.value)} placeholder="mis. Mohon kirim bukti transfer ke WhatsApp toko." />
                </Field>
                <div className="flex justify-end">
                    <Btn variant="primary" disabled={form.processing || !form.isDirty}>
                        Simpan
                    </Btn>
                </div>
            </form>
            )}

            {tab === 'toko' && (
                <div className="mt-4">
                    <KursCard rate={default_rate} />
                </div>
            )}

            {tab === 'pengiriman' && (
                /* Layar lebar: saklar + Biteship di kiri, Everpro (form terpanjang) di kanan.
                   HP: satu kolom dengan urutan saklar, Everpro, Biteship. */
                <div className="grid max-w-5xl items-start gap-4 lg:grid-cols-2">
                    <div className="lg:col-start-1">
                        <ProviderCard s={shipping} />
                    </div>
                    <div className="lg:col-start-2 lg:row-span-2">
                        <Collapsible title="Everpro" hint="Cek ongkir, booking, resi PDF, callback status" badges={everproBadges} defaultOpen={active === 'everpro'}>
                            <EverproCard s={shipping.everpro} />
                        </Collapsible>
                    </div>
                    <div className="lg:col-start-1">
                        <Collapsible title="Biteship" hint="Cek ongkir, booking, webhook status" badges={biteshipBadges} defaultOpen={active === 'biteship'}>
                            <BiteshipCard s={shipping} />
                        </Collapsible>
                    </div>
                </div>
            )}

            {tab === 'cadangan' && <BackupCard />}
        </ErpLayout>
    );
}
