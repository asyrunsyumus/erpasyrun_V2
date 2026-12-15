/**
 * Nama kurir + layanan untuk ditampilkan atau dikirim ke customer. Nama layanan sering sudah memuat nama kurir
 * ("JAGOPACK" + "Lion Parcel JAGOPACK"), jadi digabung hanya bila belum ada di dalamnya.
 */
export function courierName(courier?: string | null, service?: string | null): string {
    const c = (courier ?? '').trim();
    const s = (service ?? '').trim();
    if (!c) return s || 'kurir';
    if (!s) return c;
    return s.toLowerCase().includes(c.toLowerCase()) ? s : `${c} ${s}`;
}
