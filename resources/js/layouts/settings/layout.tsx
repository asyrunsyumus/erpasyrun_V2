import { PageHeader, Segmented } from '@/components/erp';
import { router } from '@inertiajs/react';

const TABS = [
    { value: '/settings/profile', label: 'Profil' },
    { value: '/settings/password', label: 'Ganti password' },
    { value: '/settings/two-factor', label: 'Verifikasi dua langkah' },
    { value: '/settings/appearance', label: 'Tampilan' },
];

/**
 * Kerangka "Akun saya", susunannya sama dengan halaman Toko & Invoice:
 * judul halaman → tab → kartu berisi judul (h2), satu kalimat penjelasan, lalu isi.
 * Setiap tab adalah halaman sendiri, jadi berpindah tab = membuka alamatnya.
 */
export default function SettingsLayout({ title, description, children }: { title: string; description?: string; children: React.ReactNode }) {
    const currentPath = window.location.pathname;

    return (
        <div>
            <PageHeader title="Akun saya" subtitle="Atur profil dan keamanan akun Anda." />

            <div className="mb-4 overflow-x-auto">
                <Segmented value={currentPath} options={TABS} onChange={(url) => url !== currentPath && router.get(url)} />
            </div>

            <section className="card grid max-w-2xl gap-5">
                <div>
                    <h2 className="text-lg font-semibold">{title}</h2>
                    {description && <p className="text-ink-2 mt-1 text-sm">{description}</p>}
                </div>
                {children}
            </section>
        </div>
    );
}
