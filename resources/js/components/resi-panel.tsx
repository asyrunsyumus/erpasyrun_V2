import { Btn } from '@/components/erp';
import { rupiah } from '@/lib/format';
import { waLink } from '@/lib/phone';
import { downloadBlob, forgetLabel, labelJpeg, shareLabel } from '@/lib/resi';
import { useWaybillSync } from '@/lib/waybill-sync';
import { router, useForm, usePage } from '@inertiajs/react';
import { Download, RefreshCw, Send, Truck, Upload } from 'lucide-react';
import { useEffect, useState } from 'react';

export interface ShipmentInfo {
    provider: string;
    courier: string;
    service: string | null;
    price: number;
    waybill_id: string | null;
    status: string;
    is_test: boolean;
    active: boolean;
    can_cancel: boolean;
    can_mark_cancelled: boolean;
    cancel_pending: boolean;
    can_refresh: boolean;
    type?: string;
    pickup_at?: string | null;
}

/**
 * Order Everpro baru terbentuk setelah booking, tetapi nomor resi baru keluar sesudah dibayar di web Everpro
 * (Everpro meminta PIN, jadi tidak bisa dibayar otomatis dari ERP). Bila nomor resi tidak ikut masuk,
 * nomornya bisa ditempel di sini; resi PDF-nya lalu diambil otomatis.
 */
export function WaybillEntry({ action, reference, current }: { action: string; reference?: string | null; current?: string | null }) {
    const f = useForm({ waybill: '' });
    const [open, setOpen] = useState(!current);

    // Nomor sudah ada: bisa dikoreksi bila salah ketik. Nomor baru diperiksa ke Everpro dulu sebelum disimpan.
    if (!open) {
        return (
            <button type="button" className="text-brand mt-1 w-fit text-[13px] font-medium" onClick={() => setOpen(true)}>
                Ubah nomor resi
            </button>
        );
    }

    return (
        <form
            className="mt-1 grid w-full gap-1.5"
            onSubmit={(e) => {
                e.preventDefault();
                f.post(action, { preserveScroll: true, onSuccess: () => { f.reset(); if (current) setOpen(false); } });
            }}
        >
            <p className="text-ink-3 text-[12.5px]">
                {current
                    ? 'Salah nomor? Tempel nomor resi yang benar dari web Everpro. Nomornya diperiksa dulu ke Everpro sebelum disimpan.'
                    : `Order di Everpro dibayar manual di web Everpro (tombol Bayar${reference ? `, cari ${reference}` : ''}), lalu tunggu: resi masuk sendiri (dicek tiap ±45 detik selama halaman ini terbuka; boleh juga tekan Ambil resi). Bila nomor resi tetap tidak masuk, tempel di sini:`}
            </p>
            <div className="flex gap-2">
                <input className="border-input num h-9 min-w-0 flex-1 rounded-[10px] border px-3 text-sm" value={f.data.waybill} onChange={(e) => f.setData('waybill', e.target.value)} placeholder="Nomor resi dari Everpro" />
                <Btn size="sm" disabled={f.processing || f.data.waybill.trim().length < 5}>
                    {f.processing ? 'Memeriksa…' : 'Simpan resi'}
                </Btn>
                {current && (
                    <Btn size="sm" type="button" onClick={() => { f.reset(); f.clearErrors(); setOpen(false); }}>
                        Batal
                    </Btn>
                )}
            </div>
            {f.errors.waybill && <p className="text-bad text-[13px]">{f.errors.waybill}</p>}
        </form>
    );
}

/** Status pengiriman dari Biteship dan Everpro dalam bahasa sehari-hari. */
export const SHIPMENT_STATUS: Record<string, string> = {
    // Biteship
    confirmed: 'Terkonfirmasi',
    allocated: 'Kurir dialokasikan',
    pickingUp: 'Kurir menuju pickup',
    picked: 'Sudah diambil kurir',
    inTransit: 'Dalam perjalanan',
    droppingOff: 'Menuju penerima',
    delivered: 'Terkirim ke penerima',
    returnInTransit: 'Retur dalam perjalanan',
    onHold: 'Tertahan',
    rejected: 'Ditolak',
    courierNotFound: 'Kurir tidak ditemukan',
    returned: 'Dikembalikan',
    cancelled: 'Dibatalkan',
    disposed: 'Dimusnahkan',
    // Everpro
    WAITING: 'Menunggu diantar/dijemput',
    'FAILED PICKUP': 'Gagal dijemput',
    PICKEDUP: 'Sudah diambil kurir',
    'IN PROCESS RETURN': 'Dalam proses retur',
    DELIVERED: 'Terkirim ke penerima',
    REJECTED: 'Ditolak',
    'IN TROUBLE': 'Bermasalah',
    CANCELED: 'Dibatalkan',
    RETURN: 'Diretur',
    'LOST/BROKEN': 'Hilang atau rusak',
    'FORCE MAJEURE': 'Force majeure',
};

interface Props {
    orderId: number;
    orderNumber: string;
    shipment: ShipmentInfo | null;
    label: { name: string; is_pdf: boolean; by: string | null; at: string; downloaded: string | null } | null;
    courier: string | null;
    buyer: { name: string; phone: string | null };
    canUpload: boolean;
}

/**
 * Kolom "Resi Pengiriman" di halaman order: kurir & nomor resi dari booking Tim Gudang, resi sebagai gambar JPG
 * yang bisa diunduh atau dikirim lewat WhatsApp. Unggah manual tetap ada sebagai cadangan.
 */
export function ResiPanel({ orderId, orderNumber, shipment, label, courier, buyer, canUpload }: Props) {
    const { errors } = usePage().props as unknown as { errors: Record<string, string> };
    const upload = useForm<{ file: File | null }>({ file: null });
    const [img, setImg] = useState<{ blob: Blob; url: string } | null>(null);
    const [imgErr, setImgErr] = useState('');
    const [loading, setLoading] = useState(false);
    const [busy, setBusy] = useState(false);
    const [cancelling, setCancelling] = useState(false);
    const [reason, setReason] = useState('');
    // Order Everpro belum punya resi (belum dibayar di web Everpro): cek otomatis sampai resinya keluar.
    useWaybillSync(!!shipment && shipment.active && shipment.can_refresh && !shipment.waybill_id);

    // Resi diubah jadi JPG di perangkat ini (pdf.js baru dimuat saat dibutuhkan).
    const sig = label ? `${label.name}|${label.at}` : '';
    useEffect(() => {
        let dead = false;
        let url = '';
        setImg(null);
        setImgErr('');
        if (!sig) return;
        setLoading(true);
        labelJpeg(orderId)
            .then((blob) => {
                if (dead) return;
                url = URL.createObjectURL(blob);
                setImg({ blob, url });
            })
            .catch(() => !dead && setImgErr('Resi tidak bisa ditampilkan sebagai gambar. Buka file aslinya.'))
            .finally(() => !dead && setLoading(false));
        return () => {
            dead = true;
            if (url) URL.revokeObjectURL(url);
        };
    }, [orderId, sig]);

    const text = shipment?.waybill_id
        ? `Assalamu'alaikum ${buyer.name}, pesanan ${orderNumber} sudah dikirim via ${shipment.courier}${shipment.service ? ' ' + shipment.service : ''}. Nomor resi: ${shipment.waybill_id}. Jazakumullahu khairan.`
        : `Assalamu'alaikum ${buyer.name}, berikut resi pengiriman pesanan ${orderNumber}. Jazakumullahu khairan.`;

    const send = async () => {
        if (!img) return;
        const viaShare = await shareLabel(img.blob, `resi-${orderNumber}.jpg`, text);
        const wa = waLink(buyer.phone);
        if (!viaShare && wa) window.open(`${wa}?text=${encodeURIComponent(text)}`, '_blank', 'noopener');
        router.post('/labels/sent', { order_ids: [orderId] }, { preserveScroll: true, preserveState: true });
    };
    const refresh = () => {
        setBusy(true);
        forgetLabel(orderId);
        router.post(`/orders/${orderId}/shipping/refresh`, {}, { preserveScroll: true, onFinish: () => setBusy(false) });
    };
    const cancel = () => {
        setBusy(true);
        router.post(shipment?.can_cancel ? `/orders/${orderId}/shipping/cancel` : `/orders/${orderId}/shipping/cancelled`, { reason }, { preserveScroll: true, onFinish: () => setBusy(false), onSuccess: () => { setCancelling(false); setReason(''); } });
    };

    return (
        <section className="card">
            <div className="mb-3 flex items-center gap-2">
                <h3 className="flex-1 text-base font-semibold">Resi pengiriman</h3>
                {shipment?.is_test && <span className="bg-warn-soft text-warn rounded-full px-2.5 py-0.5 text-[12px] font-medium">Mode uji coba</span>}
                {label ? <span className="text-ok text-[13px] font-medium">Sudah ada</span> : <span className="text-warn text-[13px] font-medium">Belum ada</span>}
            </div>

            {shipment?.cancel_pending && (
                <div className="bg-bad-soft text-bad mb-3 rounded-xl px-3 py-2.5 text-[13.5px]">
                    <b className="font-semibold">Pesanan ini dibatalkan, tapi order {shipment.provider}-nya masih aktif.</b> Batalkan di web {shipment.provider} (cari {orderNumber}) supaya ongkir tidak terbuang, lalu tekan “Perbarui status” atau “Pengiriman dibatalkan?”. Jangan tempel resi ini di paket.
                </div>
            )}

            {shipment ? (
                <div className={'mb-3 grid gap-1.5 text-sm ' + (shipment.active ? '' : 'opacity-60')}>
                    <div className="flex items-center gap-2.5">
                        <span className="bg-brand-soft text-brand grid size-9 place-items-center rounded-lg">
                            <Truck className="size-[18px]" />
                        </span>
                        <div className="min-w-0 flex-1">
                            <p className="font-medium">
                                {shipment.courier} {shipment.service}
                            </p>
                            <p className="text-ink-3 text-[12.5px]">
                                {SHIPMENT_STATUS[shipment.status] ?? shipment.status}
                                {shipment.type === 'pickup' ? ` · dijemput${shipment.pickup_at ? ' ' + shipment.pickup_at : ''}` : shipment.type === 'drop' ? ' · diantar ke agen' : ''}
                            </p>
                        </div>
                        <b className="num font-semibold">{rupiah(shipment.price)}</b>
                    </div>
                    <p className="text-ink-2">
                        Nomor resi: <b className="num text-ink font-medium select-all">{shipment.waybill_id ?? 'menyusul dari kurir'}</b>
                    </p>
                    {shipment.active && shipment.can_refresh && <WaybillEntry action={`/orders/${orderId}/shipping/waybill`} reference={orderNumber} current={shipment.waybill_id} />}
                    {shipment.active && (shipment.can_refresh || shipment.can_cancel || shipment.can_mark_cancelled) && (
                        <div className="mt-1 flex flex-wrap gap-2">
                            {shipment.can_refresh && (
                                <Btn size="sm" onClick={refresh} disabled={busy}>
                                    <RefreshCw className="size-4" /> {shipment.waybill_id ? 'Perbarui status' : 'Ambil resi'}
                                </Btn>
                            )}
                            {(shipment.can_cancel || shipment.can_mark_cancelled) && !cancelling && (
                                <Btn size="sm" variant="ghost" onClick={() => setCancelling(true)} disabled={busy}>
                                    {shipment.can_cancel ? 'Batalkan pengiriman' : 'Pengiriman dibatalkan?'}
                                </Btn>
                            )}
                        </div>
                    )}
                    {cancelling && (
                        <div className="border-line mt-1 grid gap-2 rounded-xl border p-3">
                            {shipment.can_mark_cancelled && !shipment.can_cancel ? (
                                <p className="text-ink-2 text-[13px]">
                                    Pengiriman {shipment.provider} <b className="font-medium">tidak bisa dibatalkan dari ERP</b>. Batalkan dulu di web {shipment.provider} (cari {orderNumber}), lalu catat di sini supaya Tim Gudang bisa membooking kurir lagi.
                                </p>
                            ) : (
                                <p className="text-ink-3 text-[12.5px]">Hanya bisa sebelum paket dijemput atau diserahkan ke kurir.</p>
                            )}
                            <label className="text-[13px] font-medium">Alasan pembatalan</label>
                            <input className="border-input h-10 rounded-[10px] border px-3" value={reason} onChange={(e) => setReason(e.target.value)} placeholder="mis. pembeli membatalkan" autoFocus />
                            <div className="flex justify-end gap-2">
                                <Btn size="sm" onClick={() => setCancelling(false)}>
                                    Tidak jadi
                                </Btn>
                                <Btn size="sm" variant="primary" onClick={cancel} disabled={busy || !reason.trim()}>
                                    {shipment.can_cancel ? 'Batalkan' : `Sudah dibatalkan di ${shipment.provider}`}
                                </Btn>
                            </div>
                        </div>
                    )}
                    {errors.shipping && <p className="text-bad text-[13px]">{errors.shipping}</p>}
                </div>
            ) : (
                <p className="text-ink-3 mb-3 text-sm">
                    {courier ? <>Ekspedisi pilihan: <b className="text-ink-2 font-medium">{courier}</b>. </> : null}
                    Resi muncul otomatis setelah Tim Gudang membooking kurir{label ? '' : ' (saat pesanan siap packing)'}.
                </p>
            )}

            {label && (
                <div className="border-line mb-3 grid gap-2 rounded-xl border p-3">
                    {loading && <p className="text-ink-3 text-sm">Menyiapkan gambar resi…</p>}
                    {imgErr && <p className="text-warn text-[13px]">{imgErr}</p>}
                    {img && <img src={img.url} alt={`Resi ${orderNumber}`} className="bg-soft mx-auto max-h-[420px] w-auto max-w-full rounded-lg" />}
                    <div className="flex flex-wrap gap-2">
                        <Btn size="sm" variant="primary" onClick={send} disabled={!img}>
                            <Send className="size-4" /> Kirim via WhatsApp
                        </Btn>
                        <Btn
                            size="sm"
                            onClick={() => {
                                if (!img) return;
                                downloadBlob(img.blob, `resi-${orderNumber}.jpg`);
                                router.post('/labels/downloaded', { order_ids: [orderId] }, { preserveScroll: true, preserveState: true });
                            }}
                            disabled={!img}
                        >
                            <Download className="size-4" /> Unduh JPG
                        </Btn>
                        <a
                            href={`/orders/${orderId}/label`}
                            target="_blank"
                            rel="noopener"
                            onClick={() => router.post('/labels/downloaded', { order_ids: [orderId] }, { preserveScroll: true, preserveState: true })}
                            className="text-brand ml-auto self-center text-sm font-medium"
                        >
                            File asli
                        </a>
                    </div>
                    {label.downloaded && <p className="bg-warn-soft text-warn rounded-lg px-3 py-1.5 text-[13px] font-medium">Sudah diunduh/dicetak · {label.downloaded}. Hati-hati jangan sampai resi dobel.</p>}
                    <p className="text-ink-3 text-[12.5px]">
                        {label.by} · {label.at}. Di HP, gambar langsung terlampir ke WhatsApp; di komputer, gambar diunduh lalu dilampirkan ke chat.
                    </p>
                </div>
            )}

            {canUpload && (
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        upload.post(`/orders/${orderId}/label`, { forceFormData: true, preserveScroll: true, onSuccess: () => { upload.reset(); forgetLabel(orderId); } });
                    }}
                    className="grid gap-2"
                >
                    <label className="border-line hover:border-brand text-ink-2 flex cursor-pointer items-center gap-2 rounded-[10px] border border-dashed px-3 py-2.5 text-sm">
                        <Upload className="size-4" />
                        <span className="truncate">{upload.data.file ? upload.data.file.name : label ? 'Ganti file resi (PDF/JPG)' : 'Unggah manual (PDF/JPG) bila perlu'}</span>
                        <input type="file" accept=".pdf,.jpg,.jpeg,.png" className="hidden" onChange={(e) => upload.setData('file', e.target.files?.[0] ?? null)} />
                    </label>
                    {upload.errors.file && <p className="text-bad text-[13px]">{upload.errors.file}</p>}
                    {upload.data.file && (
                        <Btn variant="primary" size="sm" disabled={upload.processing}>
                            Unggah resi
                        </Btn>
                    )}
                </form>
            )}
        </section>
    );
}
