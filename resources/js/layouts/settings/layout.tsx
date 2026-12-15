import { PageHeader, Segmented } from '@/components/erp';
import { router } from '@inertiajs/react';
import { type ReactNode } from 'react';

const TABS = [
    { value: '/settings/profile', label: 'Profil' },
    { value: '/settings/password', label: 'Ganti password' },
    { value: '/settings/two-factor', label: 'Verifikasi dua langkah' },
    { value: '/settings/appearance', label: 'Tampilan' },
];

/** Kartu samping: keterangan atau tips, tampil di sisi kanan layar lebar dan turun ke bawah di layar sempit. */
export function SideCard({ title, children }: { title: string; children: ReactNode }) {
    return (
        <aside className="card !bg-soft grid gap-3">
            <h3 className="text-base font-semibold">{title}</h3>
            <div className="text-ink-2 grid gap-2 text-sm">{children}</div>
        </aside>
    );
}

/**
 * Kerangka "Akun saya", susunannya sama dengan halaman Toko & Invoice:
 * judul halaman → tab → kartu berisi judul (h2), satu kalimat penjelasan, lalu isi.
 * Di layar lebar, kartu utama di kiri dan kartu samping (`aside`) di kanan supaya ruang tidak kosong.
 * Setiap tab adalah halaman sendiri, jadi berpindah tab = membuka alamatnya.
 */
export default function SettingsLayout({ title, description, aside, children }: { title: string; description?: string; aside?: ReactNode; children: ReactNode }) {
    const currentPath = window.location.pathname;

    return (
        <div>
            <PageHeader title="Akun saya" subtitle="Atur profil dan keamanan akun Anda." />

            <div className="mb-4 overflow-x-auto">
                <Segmented value={currentPath} options={TABS} onChange={(url) => url !== currentPath && router.get(url)} />
            </div>

            <div className="grid gap-4 xl:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)] xl:items-start">
                <section className="card grid max-w-2xl gap-5 xl:max-w-none">
                    <div>
                        <h2 className="text-lg font-semibold">{title}</h2>
                        {description && <p className="text-ink-2 mt-1 text-sm">{description}</p>}
                    </div>
                    {children}
                </section>
                {aside && <div className="grid max-w-2xl content-start gap-4 xl:max-w-none">{aside}</div>}
            </div>
        </div>
    );
}
