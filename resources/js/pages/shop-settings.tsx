import { Btn, Field, inputCls, PageHeader } from '@/components/erp';
import ErpLayout from '@/layouts/erp-layout';
import { Head, router, useForm, usePage } from '@inertiajs/react';

/**
 * Unduh cadangan: form HTML biasa (bukan Inertia) agar browser menerima file.
 * Password salah → server mengembalikan ke halaman ini dengan pesan error.
 */
function BackupCard() {
    const { errors, csrf } = usePage().props as unknown as { errors: Record<string, string>; csrf: string };
    const token = csrf;
    return (
        <form method="post" action="/backup" className="card mt-4 grid max-w-2xl gap-4">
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

interface ShippingValues {
    has_key: boolean;
    mode: string | null;
    origin_name: string;
    origin_phone: string;
    origin_address: string;
    origin_postal_code: string;
    couriers: string;
    webhook_secret: string;
    webhook_url: string;
}

/** Pengaturan Biteship. API key hanya bisa diketik/tempel Owner di sini; tidak pernah ditampilkan kembali. */
function BiteshipCard({ s }: { s: ShippingValues }) {
    const { errors } = usePage().props as unknown as { errors: Record<string, string> };
    const form = useForm({
        api_key: '',
        origin_name: s.origin_name,
        origin_phone: s.origin_phone,
        origin_address: s.origin_address,
        origin_postal_code: s.origin_postal_code,
        couriers: s.couriers,
    });
    return (
        <section className="card mt-4 grid max-w-2xl gap-5">
            <div>
                <h2 className="text-lg font-semibold">Pengiriman (Biteship)</h2>
                <p className="text-ink-2 mt-1 text-sm">Cek ongkir dan booking kurir langsung dari halaman order.</p>
                <p className="mt-2 text-sm">
                    Status:{' '}
                    {s.has_key ? <b className="text-ok font-medium">Aktif (mode {s.mode})</b> : <b className="text-warn font-medium">Belum diaktifkan</b>}
                </p>
            </div>
            <form
                className="grid gap-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.put('/shop-settings/shipping', { preserveScroll: true, onSuccess: () => form.setData('api_key', '') });
                }}
            >
                <Field
                    label="API key Biteship"
                    error={form.errors.api_key}
                    hint={s.has_key ? 'Sudah tersimpan (terenkripsi). Kosongkan bila tidak ingin mengganti.' : 'Awalan biteship_test. untuk uji coba, biteship_live. untuk produksi.'}
                >
                    <input type="password" autoComplete="off" className={inputCls} value={form.data.api_key} onChange={(e) => form.setData('api_key', e.target.value.trim())} placeholder={s.has_key ? '••••••••••••' : 'biteship_test.…'} />
                </Field>
                <div className="grid gap-4 sm:grid-cols-2">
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
                <div className="grid gap-4 sm:grid-cols-2">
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
                </div>
            )}
        </section>
    );
}

export default function ShopSettings({ values, shipping }: { values: { shop_phone: string; invoice_bank: string; invoice_note: string }; shipping: ShippingValues }) {
    const form = useForm(values);
    return (
        <ErpLayout>
            <Head title="Toko & Invoice" />
            <PageHeader title="Toko & Invoice" subtitle="Data ini tampil di setiap invoice yang dicetak." />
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

            <BiteshipCard s={shipping} />

            <BackupCard />
        </ErpLayout>
    );
}
