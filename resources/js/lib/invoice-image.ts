import { rupiah } from '@/lib/format';

export interface InvoiceData {
    shop: { name: string; bank: string | null; note: string | null; phone: string | null };
    invoice: {
        number: string;
        issued_at: string;
        order_number: string;
        paid: boolean;
        paid_at: string | null;
        customer: { name: string; phone: string | null; address: string | null; city: string | null };
        items: { title: string; title_ar: string | null; qty: number; price: number; total: number }[];
        subtotal: number;
        discount: number;
        shipping_fee: number;
        total: number;
    };
}

const W = 900;
const PAD = 48;
const INK = '#122630';
const MUTED = '#4b5b62';
const LINE = '#e3e6e3';
const SANS = '"Inter", "Segoe UI", Arial, sans-serif';

function wrap(ctx: CanvasRenderingContext2D, text: string, maxWidth: number): string[] {
    const out: string[] = [];
    for (const para of text.split('\n')) {
        let line = '';
        for (const word of para.split(/\s+/)) {
            const test = line ? `${line} ${word}` : word;
            if (line && ctx.measureText(test).width > maxWidth) {
                out.push(line);
                line = word;
            } else {
                line = test;
            }
        }
        out.push(line);
    }
    return out;
}

function loadLogo(): Promise<HTMLImageElement | null> {
    return new Promise((resolve) => {
        const img = new Image();
        img.onload = () => resolve(img);
        img.onerror = () => resolve(null);
        img.src = '/logo.png';
    });
}

/** Gambar invoice (PNG) digambar langsung di canvas, tanpa pustaka tambahan. */
export async function renderInvoiceImage({ shop, invoice: inv }: InvoiceData): Promise<Blob> {
    const logo = await loadLogo();
    if (document.fonts?.ready) await document.fonts.ready;

    // Dua lintasan: pertama hitung tinggi, kedua menggambar.
    const draw = (ctx: CanvasRenderingContext2D | null): number => {
        let y = PAD;
        const t = (text: string, x: number, yy: number, font: string, color: string, align: CanvasTextAlign = 'left') => {
            if (!ctx) return;
            ctx.font = font;
            ctx.fillStyle = color;
            ctx.textAlign = align;
            ctx.fillText(text, x, yy);
        };
        const rule = (yy: number, color = LINE, w = 1) => {
            if (!ctx) return;
            ctx.strokeStyle = color;
            ctx.lineWidth = w;
            ctx.beginPath();
            ctx.moveTo(PAD, yy);
            ctx.lineTo(W - PAD, yy);
            ctx.stroke();
        };
        const measure = (font: string) => {
            const c = ctx ?? document.createElement('canvas').getContext('2d')!;
            c.font = font;
            return c;
        };

        // Kepala
        if (logo && ctx) ctx.drawImage(logo, PAD, y, 72, 72);
        t(shop.name, PAD + 90, y + 30, `600 24px ${SANS}`, INK);
        if (shop.phone) t(`WhatsApp ${shop.phone}`, PAD + 90, y + 56, `400 16px ${SANS}`, MUTED);
        t('INVOICE', W - PAD, y + 28, `600 30px ${SANS}`, '#0b5a7a', 'right');
        t(inv.number, W - PAD, y + 54, `400 16px ${SANS}`, INK, 'right');
        t(inv.issued_at, W - PAD, y + 76, `400 15px ${SANS}`, MUTED, 'right');
        y += 108;

        // Pembeli & status
        t('DITAGIHKAN KEPADA', PAD, y, `600 12px ${SANS}`, '#7f8c91');
        t('STATUS', W - PAD, y, `600 12px ${SANS}`, '#7f8c91', 'right');
        y += 24;
        t(inv.customer.name, PAD, y, `600 18px ${SANS}`, INK);
        t(inv.paid ? `LUNAS${inv.paid_at ? ` · ${inv.paid_at}` : ''}` : 'BELUM DIBAYAR', W - PAD, y, `700 17px ${SANS}`, inv.paid ? '#2f8a5b' : '#a86e14', 'right');
        y += 24;
        t(`Order ${inv.order_number}`, W - PAD, y, `400 15px ${SANS}`, MUTED, 'right');
        if (inv.customer.phone) {
            t(inv.customer.phone, PAD, y, `400 16px ${SANS}`, INK);
            y += 22;
        }
        const addr = [inv.customer.address, inv.customer.city].filter(Boolean).join(', ');
        if (addr) {
            const c = measure(`400 15px ${SANS}`);
            for (const l of wrap(c, addr, 520)) {
                t(l, PAD, y, `400 15px ${SANS}`, MUTED);
                y += 21;
            }
        }
        y += 22;

        // Tabel
        const colQty = W - PAD - 290;
        const colPrice = W - PAD - 150;
        const colTotal = W - PAD;
        rule(y, INK, 2);
        y += 26;
        t('Kitab', PAD, y, `600 15px ${SANS}`, INK);
        t('Jml', colQty, y, `600 15px ${SANS}`, INK, 'right');
        t('Harga', colPrice, y, `600 15px ${SANS}`, INK, 'right');
        t('Subtotal', colTotal, y, `600 15px ${SANS}`, INK, 'right');
        y += 12;
        rule(y, INK, 1);
        for (const it of inv.items) {
            const c = measure(`400 16px ${SANS}`);
            const lines = wrap(c, it.title, colQty - PAD - 70);
            y += 28;
            lines.forEach((l, i) => t(l, PAD, y + i * 21, `400 16px ${SANS}`, INK));
            t(String(it.qty), colQty, y, `400 16px ${SANS}`, INK, 'right');
            t(rupiah(it.price), colPrice, y, `400 16px ${SANS}`, INK, 'right');
            t(rupiah(it.total), colTotal, y, `400 16px ${SANS}`, INK, 'right');
            y += (lines.length - 1) * 21;
            if (it.title_ar) {
                y += 24;
                if (ctx) ctx.direction = 'rtl';
                t(it.title_ar, PAD + 380, y, `400 16px "Amiri", "Scheherazade New", "Noto Naskh Arabic", serif`, MUTED, 'right');
                if (ctx) ctx.direction = 'ltr';
            }
            y += 14;
            rule(y);
        }

        // Total
        y += 30;
        const row = (label: string, value: string, bold = false) => {
            t(label, W - PAD - 300, y, `${bold ? 600 : 400} ${bold ? 19 : 16}px ${SANS}`, bold ? INK : MUTED);
            t(value, W - PAD, y, `${bold ? 700 : 400} ${bold ? 19 : 16}px ${SANS}`, INK, 'right');
            y += bold ? 30 : 26;
        };
        row('Subtotal', rupiah(inv.subtotal));
        if (inv.discount > 0) row('Diskon', `− ${rupiah(inv.discount)}`);
        row('Ongkir', rupiah(inv.shipping_fee));
        y -= 8;
        if (ctx) {
            ctx.strokeStyle = INK;
            ctx.lineWidth = 2;
            ctx.beginPath();
            ctx.moveTo(W - PAD - 300, y);
            ctx.lineTo(W - PAD, y);
            ctx.stroke();
        }
        y += 30;
        row('Total tagihan', rupiah(inv.total), true);

        // Kaki
        if (shop.bank || shop.note) {
            y += 14;
            rule(y);
            y += 28;
            const c = measure(`400 15px ${SANS}`);
            if (shop.bank) {
                for (const l of wrap(c, `Pembayaran ke: ${shop.bank}`, W - PAD * 2)) {
                    t(l, PAD, y, `400 15px ${SANS}`, MUTED);
                    y += 22;
                }
            }
            if (shop.note) {
                y += 6;
                for (const l of wrap(c, shop.note, W - PAD * 2)) {
                    t(l, PAD, y, `400 15px ${SANS}`, MUTED);
                    y += 22;
                }
            }
        }
        y += 24;
        t('Jazakumullahu khairan atas kepercayaan Anda.', W / 2, y, `400 14px ${SANS}`, '#7f8c91', 'center');
        y += 20;
        return y + PAD - 20;
    };

    const height = Math.ceil(draw(null));
    const scale = 2;
    const canvas = document.createElement('canvas');
    canvas.width = W * scale;
    canvas.height = height * scale;
    const ctx = canvas.getContext('2d')!;
    ctx.scale(scale, scale);
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, W, height);
    draw(ctx);

    return new Promise((resolve, reject) => canvas.toBlob((b) => (b ? resolve(b) : reject(new Error('Gagal membuat gambar'))), 'image/png'));
}

/** Simpan Blob sebagai file unduhan. */
export function downloadBlob(blob: Blob, name: string) {
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = name;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 5000);
}

/**
 * Bagikan gambar. Di HP, lembar bagikan bawaan (ada WhatsApp) membawa gambarnya langsung.
 * Di komputer: gambar diunduh, lalu chat WhatsApp pembeli dibuka agar gambar tinggal dilampirkan.
 */
export async function shareImage(blob: Blob, fileName: string, text: string, waUrl: string | null): Promise<'shared' | 'downloaded'> {
    const file = new File([blob], fileName, { type: blob.type });
    if (navigator.canShare?.({ files: [file] })) {
        try {
            await navigator.share({ files: [file], text });
            return 'shared';
        } catch (e) {
            if ((e as Error).name === 'AbortError') return 'shared';
        }
    }
    downloadBlob(blob, fileName);
    if (waUrl) window.open(`${waUrl}${waUrl.includes('?') ? '&' : '?'}text=${encodeURIComponent(text)}`, '_blank', 'noopener');
    return 'downloaded';
}
