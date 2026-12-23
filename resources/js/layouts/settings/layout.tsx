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

/** Kartu utama halaman pengaturan: judul (h2), satu kalimat penjelasan, lalu isi. */
export function SettingsCard({ title, description, children }: { title: string; description?: string; children: ReactNode }) {
    return (
        <section className="card grid gap-5">
            <div>
                <h2 className="text-lg font-semibold">{title}</h2>
                {description && <p className="text-ink-2 mt-1 text-sm">{description}</p>}
            </div>
            {children}
        </section>
    );
}

/**
 * Susunan halaman pengaturan, dipakai "Akun saya" dan "Toko & Invoice":
 * kartu utama di kiri, kartu samping (`aside`) di kanan supaya ruang tidak kosong.
 * Di layar sempit kartu samping turun ke bawah kartu utamanya.
 */
export function SettingsGrid({ aside, children }: { aside?: ReactNode; children: ReactNode }) {
    return (
        <div className="grid gap-4 xl:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)] xl:items-start">
            <div className="grid max-w-2xl min-w-0 gap-4 xl:max-w-none">{children}</div>
            {aside && <div className="grid max-w-2xl min-w-0 content-start gap-4 xl:sticky xl:top-7 xl:max-w-none">{aside}</div>}
        </div>
    );
}

/** Kerangka "Akun saya". Setiap tab adalah halaman sendiri, jadi berpindah tab = membuka alamatnya. */
export default function SettingsLayout({ title, description, aside, children }: { title: string; description?: string; aside?: ReactNode; children: ReactNode }) {
    const currentPath = window.location.pathname;

    return (
        <div>
            <PageHeader title="Akun saya" subtitle="Atur profil dan keamanan akun Anda." />

            <div className="mb-4 overflow-x-auto">
                <Segmented value={currentPath} options={TABS} onChange={(url) => url !== currentPath && router.get(url)} />
            </div>

            <SettingsGrid aside={aside}>
                <SettingsCard title={title} description={description}>
                    {children}
                </SettingsCard>
            </SettingsGrid>
        </div>
    );
}
