/**
 * Resi pengiriman: PDF dari kurir → gambar JPG (pdf.js dimuat hanya saat dibutuhkan), dan gabungan banyak resi
 * → satu PDF berhalaman berdiri 10 × 15 cm (lebar × tinggi; ditulis langsung, tanpa pustaka tambahan).
 */

const cache = new Map<number, Promise<Blob>>();

function canvasToJpeg(c: HTMLCanvasElement, quality = 0.88): Promise<Blob> {
    return new Promise((ok, fail) => c.toBlob((b) => (b ? ok(b) : fail(new Error('Gagal membuat gambar resi.'))), 'image/jpeg', quality));
}

async function pdfToJpeg(data: ArrayBuffer): Promise<Blob> {
    const pdfjs = await import('pdfjs-dist/legacy/build/pdf.min.mjs');
    // Tanpa file worker terpisah (hosting bisa salah mengirim jenis file .mjs): modul worker ikut dimuat sebagai
    // chunk JavaScript biasa dan dijalankan di halaman ini; cukup untuk satu resi sekali waktu.
    const g = globalThis as unknown as { pdfjsWorker?: unknown };
    g.pdfjsWorker ??= await import('pdfjs-dist/legacy/build/pdf.worker.min.mjs');
    const task = pdfjs.getDocument({ data });
    const doc = await task.promise;
    try {
        const page = await doc.getPage(1);
        const view = page.getViewport({ scale: 2.2 });
        const c = document.createElement('canvas');
        c.width = Math.ceil(view.width);
        c.height = Math.ceil(view.height);
        const ctx = c.getContext('2d')!;
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, c.width, c.height);
        await page.render({ canvasContext: ctx, viewport: view, canvas: c }).promise;
        return await canvasToJpeg(c);
    } finally {
        void task.destroy();
    }
}

async function imageToJpeg(blob: Blob): Promise<Blob> {
    if (blob.type === 'image/jpeg') return blob;
    const bmp = await createImageBitmap(blob);
    const c = document.createElement('canvas');
    c.width = bmp.width;
    c.height = bmp.height;
    const ctx = c.getContext('2d')!;
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, c.width, c.height);
    ctx.drawImage(bmp, 0, 0);
    return canvasToJpeg(c);
}

/** Resi sebuah order sebagai JPG (hasil disimpan sementara di memori selama halaman terbuka). */
export function labelJpeg(orderId: number): Promise<Blob> {
    let p = cache.get(orderId);
    if (!p) {
        p = (async () => {
            const res = await fetch(`/orders/${orderId}/label`, { credentials: 'same-origin' });
            if (!res.ok) throw new Error('Resi belum tersedia.');
            const blob = await res.blob();
            return blob.type.includes('pdf') || blob.type === 'application/octet-stream' ? pdfToJpeg(await blob.arrayBuffer()) : imageToJpeg(blob);
        })();
        p.catch(() => cache.delete(orderId));
        cache.set(orderId, p);
    }

    return p;
}

export function forgetLabel(orderId: number) {
    cache.delete(orderId);
}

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

/** Kirim gambar resi lewat menu bagikan perangkat (WhatsApp); bila tidak didukung, gambar diunduh. @return true bila terkirim lewat share */
export async function shareLabel(blob: Blob, name: string, text: string): Promise<boolean> {
    const file = new File([blob], name, { type: 'image/jpeg' });
    if (navigator.canShare?.({ files: [file] })) {
        try {
            await navigator.share({ files: [file], text });
            return true;
        } catch (e) {
            if ((e as Error).name === 'AbortError') return true;
        }
    }
    downloadBlob(blob, name);

    return false;
}

// ------------------------------------------------------------------ PDF gabungan 10 × 15 cm (berdiri)

const PAGE_W = 283.465; // lebar 10 cm dalam poin
const PAGE_H = 425.197; // tinggi 15 cm
const PX_W = 1000;
const PX_H = 1500;

/** Satu resi → JPG 2:3 (portrait, berdiri); resi yang mendatar diputar agar tetap tegak. */
async function fitToPage(jpeg: Blob): Promise<Uint8Array> {
    const bmp = await createImageBitmap(jpeg);
    const landscape = bmp.width > bmp.height;
    const w = landscape ? bmp.height : bmp.width;
    const h = landscape ? bmp.width : bmp.height;
    const k = Math.min(PX_W / w, PX_H / h);
    const c = document.createElement('canvas');
    c.width = PX_W;
    c.height = PX_H;
    const ctx = c.getContext('2d')!;
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, PX_W, PX_H);
    ctx.translate(PX_W / 2, PX_H / 2);
    if (landscape) ctx.rotate(Math.PI / 2);
    ctx.drawImage(bmp, (-bmp.width * k) / 2, (-bmp.height * k) / 2, bmp.width * k, bmp.height * k);
    return new Uint8Array(await (await canvasToJpeg(c, 0.85)).arrayBuffer());
}

/** Gabungkan gambar resi menjadi satu PDF; setiap resi satu halaman berdiri (portrait), lebar 10 cm × tinggi 15 cm. */
export async function buildLabelsPdf(jpegs: Blob[]): Promise<Blob> {
    const enc = new TextEncoder();
    const parts: Uint8Array[] = [];
    const offsets: number[] = [];
    let size = 0;
    const push = (d: Uint8Array | string) => {
        const b = typeof d === 'string' ? enc.encode(d) : d;
        parts.push(b);
        size += b.length;
    };
    const obj = (n: number, body: string | Uint8Array[]) => {
        offsets[n] = size;
        push(`${n} 0 obj\n`);
        if (typeof body === 'string') push(body);
        else body.forEach(push);
        push('\nendobj\n');
    };

    const n = jpegs.length;
    push('%PDF-1.4\n');
    obj(1, '<</Type/Catalog/Pages 2 0 R>>');
    obj(2, `<</Type/Pages/Kids[${jpegs.map((_, i) => `${3 + 3 * i} 0 R`).join(' ')}]/Count ${n}>>`);
    for (let i = 0; i < n; i++) {
        const page = 3 + 3 * i;
        const data = await fitToPage(jpegs[i]);
        obj(page, `<</Type/Page/Parent 2 0 R/MediaBox[0 0 ${PAGE_W} ${PAGE_H}]/Resources<</XObject<</Im0 ${page + 2} 0 R>>>>/Contents ${page + 1} 0 R>>`);
        const content = `q ${PAGE_W} 0 0 ${PAGE_H} 0 0 cm /Im0 Do Q`;
        obj(page + 1, `<</Length ${content.length}>>\nstream\n${content}\nendstream`);
        obj(page + 2, [enc.encode(`<</Type/XObject/Subtype/Image/Width ${PX_W}/Height ${PX_H}/ColorSpace/DeviceRGB/BitsPerComponent 8/Filter/DCTDecode/Length ${data.length}>>\nstream\n`), data, enc.encode('\nendstream')]);
    }

    const total = 3 + 3 * n;
    const xref = size;
    let x = `xref\n0 ${total}\n0000000000 65535 f \n`;
    for (let i = 1; i < total; i++) x += `${String(offsets[i]).padStart(10, '0')} 00000 n \n`;
    push(`${x}trailer\n<</Size ${total}/Root 1 0 R>>\nstartxref\n${xref}\n%%EOF`);

    return new Blob(parts as BlobPart[], { type: 'application/pdf' });
}
