import { Btn, Field, inputCls, MoneyInput, PageHeader } from '@/components/erp';
import { OrderQuote, type Rate } from '@/components/order-quote';
import { QuickCustomer, QuickProduct } from '@/components/quick-add';
import ErpLayout from '@/layouts/erp-layout';
import { kg, rupiah } from '@/lib/format';
import { Head, Link, useForm } from '@inertiajs/react';
import { BookOpen, Minus, Plus, Search, Trash2, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

interface CustomerOpt {
    id: number;
    code: string;
    name: string;
    type: 'reguler' | 'reseller';
    city: string | null;
    phone: string | null;
}
interface ProductOpt {
    id: number;
    sku: string;
    title_latin: string;
    title_ar: string | null;
    has_photo: boolean;
    weight_grams: number | null;
    price: number;
    stock: number;
}
interface Line extends ProductOpt {
    qty: number;
    /** Berat yang diisi di form ini untuk kitab yang belum punya berat di master. */
    weight_input: number | '';
    /** Harga di master saat kitab dipilih; bila harga diubah di form, harga master ikut diperbarui. */
    price_master: number;
    /** Ubah order: ditandai kosong/batal oleh Tim Mesir. */
    held?: 'kosong' | 'batal' | null;
}
/** Terisi bila form dipakai untuk mengubah order yang sudah ada. */
interface Editing {
    id: number;
    number: string;
    paid: boolean;
    booked: boolean;
    channel: 'whatsapp' | 'shopee';
    customer: CustomerOpt;
    shipping_fee: number;
    discount: number;
    total: number;
    notes: string | null;
    courier: string | null;
    lines: (ProductOpt & { qty: number; held: 'kosong' | 'batal' | null })[];
}

function useLookup<T>(url: string, q: string, extra = '') {
    const [data, setData] = useState<T[]>([]);
    useEffect(() => {
        const ctrl = new AbortController();
        const t = setTimeout(() => {
            fetch(`${url}?q=${encodeURIComponent(q)}${extra}`, { signal: ctrl.signal, headers: { Accept: 'application/json' } })
                .then((r) => r.json())
                .then(setData)
                .catch(() => {});
        }, 200);
        return () => {
            clearTimeout(t);
            ctrl.abort();
        };
    }, [url, q, extra]);
    return data;
}

/** Kotak pencarian dengan daftar pilihan di bawahnya. */
function Picker<T>({
    placeholder,
    url,
    extra,
    render,
    onPick,
    autoFocus,
}: {
    placeholder: string;
    url: string;
    extra?: string;
    render: (x: T) => React.ReactNode;
    onPick: (x: T) => void;
    autoFocus?: boolean;
}) {
    const [q, setQ] = useState('');
    const [open, setOpen] = useState(false);
    const box = useRef<HTMLDivElement>(null);
    const list = useLookup<T>(url, q, extra);
    useEffect(() => {
        const h = (e: MouseEvent) => !box.current?.contains(e.target as Node) && setOpen(false);
        document.addEventListener('mousedown', h);
        return () => document.removeEventListener('mousedown', h);
    }, []);
    return (
        <div ref={box} className="relative">
            <label className={inputCls + ' flex items-center gap-2'}>
                <Search className="text-ink-3 size-[18px]" />
                <input
                    className="w-full bg-transparent outline-none"
                    placeholder={placeholder}
                    value={q}
                    autoFocus={autoFocus}
                    onFocus={() => setOpen(true)}
                    onChange={(e) => {
                        setQ(e.target.value);
                        setOpen(true);
                    }}
                />
            </label>
            {open && (
                <div className="bg-surface border-line absolute inset-x-0 top-full z-20 mt-1 max-h-80 overflow-y-auto rounded-xl border shadow-lg">
                    {list.length === 0 ? (
                        <p className="text-ink-3 px-4 py-3 text-sm">Tidak ditemukan.</p>
                    ) : (
                        list.map((x, i) => (
                            <button
                                key={i}
                                type="button"
                                className="hover:bg-soft border-line block w-full border-b px-4 py-2.5 text-left last:border-0"
                                onClick={() => {
                                    onPick(x);
                                    setQ('');
                                    setOpen(false);
                                }}
                            >
                                {render(x)}
                            </button>
                        ))
                    )}
                </div>
            )}
        </div>
    );
}

export default function CreateOrder({ shipping_enabled = false, shipping_provider = '', order }: { shipping_enabled?: boolean; shipping_provider?: string; order?: Editing }) {
    const [customer, setCustomer] = useState<CustomerOpt | null>(order?.customer ?? null);
    const [lines, setLines] = useState<Line[]>(() => order?.lines.map((l) => ({ ...l, weight_input: '' as const, price_master: l.price })) ?? []);
    const pricedFor = useRef(order?.customer.type ?? null);
    const [quickCust, setQuickCust] = useState(false);
    const [quickProd, setQuickProd] = useState(false);
    const [courier, setCourier] = useState<{ company: string; type: string; label: string } | null>(null);
    const form = useForm<{ customer_id: number | ''; channel: 'whatsapp' | 'shopee'; shipping_fee: number | ''; discount: number | ''; notes: string; items: { product_id: number; qty: number }[] }>({
        customer_id: order?.customer.id ?? '',
        channel: order?.channel ?? 'whatsapp',
        shipping_fee: order?.shipping_fee || '',
        discount: order?.discount || '',
        notes: order?.notes ?? '',
        items: [],
    });

    // Harga mengikuti tipe pembeli: bila pembeli diganti, harga di keranjang ikut diperbarui.
    useEffect(() => {
        if (!customer) return;
        // Ubah order: harga yang sudah disepakati tetap, kecuali tipe pembelinya memang berganti.
        const same = order && pricedFor.current === customer.type;
        pricedFor.current = customer.type;
        if (same || lines.length === 0) return;
        Promise.all(
            lines.map((l) =>
                fetch(`/orders/lookup/products?type=${customer.type}&q=${encodeURIComponent(l.sku)}`, { headers: { Accept: 'application/json' } })
                    .then((r) => r.json())
                    .then((arr: ProductOpt[]) => arr.find((p) => p.id === l.id)),
            ),
        ).then((fresh) => setLines((ls) => ls.map((l, i) => (fresh[i] ? { ...l, price: fresh[i]!.price, price_master: fresh[i]!.price, stock: fresh[i]!.stock } : l))));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [customer?.id]);

    const add = (p: ProductOpt) =>
        setLines((ls) => (ls.some((l) => l.id === p.id) ? ls.map((l) => (l.id === p.id ? { ...l, qty: l.qty + 1 } : l)) : [...ls, { ...p, qty: 1, weight_input: '', price_master: p.price }]));
    const setPrice = (id: number, price: number) => setLines((ls) => ls.map((l) => (l.id === id ? { ...l, price } : l)));
    const setWeight = (id: number, w: number | '') => setLines((ls) => ls.map((l) => (l.id === id ? { ...l, weight_input: w } : l)));
    const weightOf = (l: Line) => l.weight_grams ?? Number(l.weight_input || 0);
    const missingWeight = lines.filter((l) => l.weight_grams === null && !l.weight_input);
    const setQty = (id: number, qty: number) => setLines((ls) => ls.map((l) => (l.id === id ? { ...l, qty: Math.max(1, qty) } : l)));

    const subtotal = lines.reduce((s, l) => s + l.price * l.qty, 0);
    const discount = Math.min(Number(form.data.discount || 0), subtotal);
    const total = subtotal - discount + Number(form.data.shipping_fee || 0);
    const fromStock = lines.reduce((s, l) => s + Math.min(l.qty, l.stock), 0);
    const toBuy = lines.reduce((s, l) => s + Math.max(0, l.qty - l.stock), 0);
    const buyGrams = lines.reduce((s, l) => s + Math.max(0, l.qty - l.stock) * weightOf(l), 0);
    const missingPrice = lines.filter((l) => l.price <= 0);

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            courier_company: courier?.company ?? null,
            courier_type: courier?.type ?? null,
            courier_label: courier?.label ?? null,
            items: lines.map((l) => ({
                product_id: l.id,
                qty: l.qty,
                weight_grams: l.weight_grams === null ? l.weight_input || null : null,
                unit_price: order || l.price !== l.price_master ? l.price : null,
            })),
        }));
        order ? form.put(`/orders/${order.id}`) : form.post('/orders');
    };

    const errs = form.errors as Record<string, string>;
    const itemError = errs.items ?? Object.entries(errs).find(([k]) => k.startsWith('items.'))?.[1];

    return (
        <ErpLayout>
            <Head title={order ? `Ubah order ${order.number}` : 'Order baru'} />
            <PageHeader
                title={order ? `Ubah order ${order.number}` : 'Order baru'}
                subtitle={
                    order
                        ? 'Stok, daftar belanja Mesir, dan kuota bagasi menyesuaikan sendiri setelah disimpan.'
                        : 'Pilih pembeli, tambahkan kitab, lalu simpan. Order baru berstatus belum bayar sampai dikonfirmasi lunas.'
                }
            >
                <Link href={order ? `/orders/${order.id}` : '/orders'} className="text-ink-2 text-sm font-medium">
                    Batal
                </Link>
            </PageHeader>

            {order?.booked && (
                <div className="bg-gold-soft text-gold-ink mb-4 rounded-xl px-4 py-3 text-sm">
                    Kurir order ini sudah dibooking. Kitab dan pembeli baru bisa diganti setelah booking kurirnya dibatalkan; diskon, ongkir, dan catatan tetap bisa diubah.
                </div>
            )}

            <form onSubmit={submit} className="grid gap-4 xl:grid-cols-[1fr_360px]">
                <div className="grid content-start gap-4">
                    {/* 1. Pembeli */}
                    <section className="card">
                        <h2 className="mb-3 text-base font-semibold">1. Pembeli</h2>
                        {customer ? (
                            <div className="border-line flex items-center gap-3 rounded-xl border p-3">
                                <div className="flex-1">
                                    <b className="font-medium">{customer.name}</b>{' '}
                                    <span className={'ml-1 rounded-full px-2 py-0.5 text-[13px] font-medium ' + (customer.type === 'reseller' ? 'bg-gold-soft text-gold-ink' : 'bg-soft text-ink-2')}>
                                        {customer.type === 'reseller' ? 'Reseller' : 'Reguler'}
                                    </span>
                                    <small className="text-ink-3 block text-[13px]">{[customer.code, customer.city, customer.phone].filter(Boolean).join(' · ')}</small>
                                </div>
                                <Btn
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    onClick={() => {
                                        setCustomer(null);
                                        form.setData('customer_id', '');
                                    }}
                                >
                                    <X className="size-4" /> Ganti
                                </Btn>
                            </div>
                        ) : (
                            <>
                                <Picker<CustomerOpt>
                                    placeholder="Ketik nama atau nomor HP pembeli…"
                                    url="/orders/lookup/customers"
                                    autoFocus
                                    onPick={(c) => {
                                        setCustomer(c);
                                        form.setData('customer_id', c.id);
                                    }}
                                    render={(c) => (
                                        <>
                                            <span className="font-medium">{c.name}</span> <span className="text-ink-3 text-[13px]">· {c.type === 'reseller' ? 'Reseller' : 'Reguler'}</span>
                                            <small className="text-ink-3 block text-[13px]">{[c.code, c.city, c.phone].filter(Boolean).join(' · ')}</small>
                                        </>
                                    )}
                                />
                                <p className="text-ink-3 mt-2 text-[13px]">
                                    Pembeli belum terdaftar?{' '}
                                    <button type="button" className="text-brand font-medium" onClick={() => setQuickCust(true)}>
                                        + Tambah pembeli baru
                                    </button>{' '}
                                    — tipe pembeli menentukan harga.
                                </p>
                            </>
                        )}
                        {errs.customer_id && <p className="text-bad mt-2 text-[13px]">{errs.customer_id}</p>}
                    </section>

                    {/* 2. Kitab */}
                    <section className={'card ' + (customer ? '' : 'pointer-events-none opacity-50')}>
                        <h2 className="mb-3 text-base font-semibold">2. Kitab yang dipesan</h2>
                        {customer && (
                            <Picker<ProductOpt>
                                placeholder="Ketik judul kitab (Latin atau Arab)…"
                                url="/orders/lookup/products"
                                extra={`&type=${customer.type}`}
                                onPick={add}
                                render={(p) => (
                                    <div className="flex items-center gap-3">
                                        {p.has_photo ? (
                                            <img src={`/products/${p.id}/photo`} className="h-10 w-8 rounded object-cover" alt="" />
                                        ) : (
                                            <span className="bg-soft text-ink-3 grid h-10 w-8 place-items-center rounded">
                                                <BookOpen className="size-4" />
                                            </span>
                                        )}
                                        <div className="min-w-0 flex-1">
                                            {p.title_ar && <span className="ar block text-left">{p.title_ar}</span>}
                                            <span className="text-[14px]">{p.title_latin}</span>
                                        </div>
                                        <div className="num text-right text-[13px]">
                                            <div className={p.price > 0 ? 'font-medium' : 'text-warn'}>{p.price > 0 ? rupiah(p.price) : 'harga belum diisi'}</div>
                                            <div className="text-ink-3">stok {p.stock}</div>
                                        </div>
                                    </div>
                                )}
                            />
                        )}

                        {customer && (
                            <p className="text-ink-3 mt-2 text-[13px]">
                                Kitab tidak ada di daftar?{' '}
                                <button type="button" className="text-brand font-medium" onClick={() => setQuickProd(true)}>
                                    + Tambah kitab baru
                                </button>
                            </p>
                        )}

                        {lines.length > 0 && (
                            <div className="mt-4 grid gap-2">
                                {lines.map((l) => {
                                    const take = Math.min(l.qty, l.stock);
                                    const buy = l.qty - take;
                                    return (
                                        <div key={l.id} className="border-line num flex flex-wrap items-center gap-3 rounded-xl border p-3">
                                            <div className="min-w-[180px] flex-1">
                                                {l.title_ar && <span className="ar block text-left">{l.title_ar}</span>}
                                                <span className="text-[14px]">{l.title_latin}</span>
                                                <div className="mt-1 flex flex-wrap gap-1.5 text-[12px]">
                                                    {l.held && <span className="bg-bad-soft text-bad rounded-md px-2 py-0.5">{l.held === 'kosong' ? 'kosong di Mesir' : 'batal dibeli'}</span>}
                                                    {!order && take > 0 && <span className="bg-ok-soft text-ok rounded-md px-2 py-0.5">{take} dari gudang</span>}
                                                    {!order && buy > 0 && <span className="bg-gold-soft text-gold-ink rounded-md px-2 py-0.5">{buy} dibeli di Mesir</span>}
                                                    {l.weight_grams !== null && <span className="text-ink-3 px-1 py-0.5">{l.weight_grams} g</span>}
                                                </div>
                                                {l.weight_grams === null && (
                                                    <label
                                                        className={
                                                            'mt-2 flex items-center gap-2 rounded-lg border px-2.5 py-1.5 text-[13px] ' + (l.weight_input ? 'border-line' : 'border-warn bg-warn-soft')
                                                        }
                                                    >
                                                        <span className={l.weight_input ? 'text-ink-2' : 'text-warn font-medium'}>Berat belum ada — isi:</span>
                                                        <input
                                                            className="bg-surface border-input num h-8 w-20 rounded-md border px-2 text-right outline-none"
                                                            inputMode="numeric"
                                                            placeholder="gram"
                                                            value={l.weight_input}
                                                            onChange={(e) => {
                                                                const d = e.target.value.replace(/\D/g, '');
                                                                setWeight(l.id, d === '' ? '' : Number(d));
                                                            }}
                                                        />
                                                        <span className="text-ink-3">gram · tersimpan ke data kitab</span>
                                                    </label>
                                                )}
                                            </div>
                                            <div className="border-line flex items-center rounded-[10px] border">
                                                <button
                                                    type="button"
                                                    className="hover:bg-soft grid size-10 place-items-center rounded-l-[10px]"
                                                    onClick={() => setQty(l.id, l.qty - 1)}
                                                    aria-label="Kurangi"
                                                >
                                                    <Minus className="size-4" />
                                                </button>
                                                <input
                                                    className="w-12 bg-transparent text-center outline-none"
                                                    inputMode="numeric"
                                                    value={l.qty}
                                                    onChange={(e) => setQty(l.id, Number(e.target.value.replace(/\D/g, '') || 1))}
                                                />
                                                <button
                                                    type="button"
                                                    className="hover:bg-soft grid size-10 place-items-center rounded-r-[10px]"
                                                    onClick={() => setQty(l.id, l.qty + 1)}
                                                    aria-label="Tambah"
                                                >
                                                    <Plus className="size-4" />
                                                </button>
                                            </div>
                                            <div className="w-40 text-right">
                                                <div className="text-ink-3 mb-1 flex items-center justify-end gap-1 text-[13px]">
                                                    <span>@</span>
                                                    <div className="w-28">
                                                        <MoneyInput value={l.price || ''} onChange={(v) => setPrice(l.id, v === '' ? 0 : v)} />
                                                    </div>
                                                </div>
                                                <div className={l.price > 0 ? 'font-medium' : 'text-bad text-[13px]'}>{l.price > 0 ? rupiah(l.price * l.qty) : 'isi harga'}</div>
                                                {l.price !== l.price_master && l.price > 0 && (
                                                    <div className="text-gold-ink text-[12px]">{order ? 'khusus order ini' : 'harga master ikut diperbarui'}</div>
                                                )}
                                            </div>
                                            <Btn type="button" size="sm" variant="ghost" onClick={() => setLines((ls) => ls.filter((x) => x.id !== l.id))} aria-label="Hapus">
                                                <Trash2 className="size-4" />
                                            </Btn>
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                        {missingPrice.length > 0 && (
                            <p className="text-bad mt-3 text-[13px]">Ada kitab yang harganya belum diisi. Isi harganya di baris kitab (tersimpan ke data kitab) atau hapus dari order.</p>
                        )}
                        {missingWeight.length > 0 && <p className="text-warn mt-3 text-[13px]">Isi berat kitab yang ditandai kuning dulu. Cukup sekali — berikutnya terisi otomatis.</p>}
                        {itemError && <p className="text-bad mt-3 text-[13px]">{itemError}</p>}
                    </section>

                    {/* 3. Pembayaran: order selalu belum bayar sampai dikonfirmasi lunas */}
                    {!order && (
                        <section className={'card ' + (lines.length ? '' : 'pointer-events-none opacity-50')}>
                            <h2 className="mb-3 text-base font-semibold">3. Pembayaran</h2>
                            <p className="bg-soft text-ink-2 rounded-xl p-3 text-sm">
                                Order berstatus belum bayar. Kitab dari gudang langsung ditahan; belanja Mesir dimulai setelah Anda menandai lunas di halaman order, usai invoice dikirim.
                            </p>
                        </section>
                    )}

                    {/* 4. Ongkir lewat penyedia aktif (hanya bila Owner sudah mengaktifkannya) */}
                    {shipping_enabled && (
                        <OrderQuote
                            provider={shipping_provider}
                            customerId={customer?.id ?? null}
                            lines={lines.map((l) => ({ product_id: l.id, qty: l.qty, weight_grams: l.weight_grams === null ? Number(l.weight_input || 0) || null : null }))}
                            onPick={(r: Rate) => {
                                form.setData('shipping_fee', r.price);
                                setCourier({ company: r.company, type: r.type, label: `${r.courier_name} ${r.service_name}`.trim() });
                            }}
                            onReset={() => setCourier(null)}
                        />
                    )}
                </div>

                {/* Ringkasan */}
                <aside className="grid content-start gap-4 xl:sticky xl:top-6 xl:self-start">
                    <section className="card num">
                        <h2 className="mb-3 text-base font-semibold">Ringkasan tagihan</h2>
                        <div className="text-ink-2 flex justify-between py-1.5">
                            <span>Subtotal ({lines.reduce((s, l) => s + l.qty, 0)} kitab)</span>
                            <b className="text-ink font-medium">{rupiah(subtotal)}</b>
                        </div>
                        <div className="grid grid-cols-2 gap-3 py-2">
                            <Field label="Diskon" error={errs.discount}>
                                <MoneyInput value={form.data.discount} onChange={(v) => form.setData('discount', v)} />
                            </Field>
                            <Field label="Ongkir" error={errs.shipping_fee}>
                                <MoneyInput value={form.data.shipping_fee} onChange={(v) => form.setData('shipping_fee', v)} />
                            </Field>
                        </div>
                        <div className="border-line mt-1 flex items-baseline justify-between border-t pt-3">
                            <span className="font-semibold">Total tagihan</span>
                            <b className="font-display text-xl font-semibold">{rupiah(total)}</b>
                        </div>
                        {order && total !== order.total && (
                            <div className="bg-gold-soft text-gold-ink mt-4 rounded-xl p-3 text-[13px]">
                                Sebelumnya {rupiah(order.total)}.{' '}
                                {order.paid ? (
                                    <>
                                        Order ini sudah lunas: {total > order.total ? 'tagih kekurangan' : 'kembalikan kelebihan'}{' '}
                                        <b className="font-medium">{rupiah(Math.abs(total - order.total))}</b> ke pembeli.
                                    </>
                                ) : (
                                    'Kirim ulang invoice ke pembeli.'
                                )}
                            </div>
                        )}
                        {order?.courier && <p className="text-ink-3 mt-3 text-[13px]">Ekspedisi: {courier?.label ?? order.courier}</p>}
                        {!order && lines.length > 0 && (
                            <div className="bg-soft text-ink-2 mt-4 rounded-xl p-3 text-[13px]">
                                <b className="text-ink font-medium">{fromStock}</b> kitab diambil dari gudang
                                {toBuy > 0 && (
                                    <>
                                        , <b className="text-ink font-medium">{toBuy}</b> dibeli di Mesir (± {kg(buyGrams)} bagasi)
                                    </>
                                )}
                                .
                            </div>
                        )}
                        <Field label="Catatan (opsional)" className="mt-4">
                            <textarea className={inputCls + ' h-16 py-2'} value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} />
                        </Field>
                        <Btn variant="primary" className="mt-4 w-full" disabled={form.processing || !customer || lines.length === 0 || missingPrice.length > 0 || missingWeight.length > 0}>
                            {form.processing ? 'Menyimpan…' : order ? 'Simpan perubahan' : 'Simpan order'}
                        </Btn>
                    </section>
                </aside>
            </form>
            <QuickCustomer
                open={quickCust}
                onClose={() => setQuickCust(false)}
                onCreated={(c) => {
                    setCustomer(c);
                    form.setData('customer_id', c.id);
                }}
            />
            <QuickProduct
                open={quickProd}
                onClose={() => setQuickProd(false)}
                onCreated={(p) => {
                    fetch(`/orders/lookup/products?type=${customer?.type ?? 'reguler'}&q=${encodeURIComponent(p.sku)}`, { headers: { Accept: 'application/json' } })
                        .then((r) => r.json())
                        .then((arr: ProductOpt[]) => {
                            const found = arr.find((x) => x.id === p.id);
                            if (found) add(found);
                        });
                }}
            />
        </ErpLayout>
    );
}
