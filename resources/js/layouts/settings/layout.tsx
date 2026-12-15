import { Link } from '@inertiajs/react';

const items = [
    { title: 'Profil', url: '/settings/profile' },
    { title: 'Ganti password', url: '/settings/password' },
    { title: 'Verifikasi dua langkah', url: '/settings/two-factor' },
    { title: 'Tampilan', url: '/settings/appearance' },
];

/**
 * Kerangka halaman "Akun saya": judul halaman, menu samping, lalu satu kartu isi.
 * Setiap halaman memberi `title` (judul kartu) dan `description` (satu kalimat penjelasan),
 * supaya urutannya selalu sama: halaman → bagian → isi.
 */
export default function SettingsLayout({ title, description, children }: { title: string; description?: string; children: React.ReactNode }) {
    const currentPath = window.location.pathname;

    return (
        <div>
            <h1 className="mb-1 text-[26px] font-semibold">Akun saya</h1>
            <p className="text-ink-2 mb-6">Atur profil dan keamanan akun Anda.</p>

            <div className="flex flex-col gap-6 lg:flex-row lg:items-start lg:gap-10">
                <nav aria-label="Pengaturan akun" className="flex gap-1 overflow-x-auto lg:w-52 lg:shrink-0 lg:flex-col">
                    {items.map((item) => (
                        <Link
                            key={item.url}
                            href={item.url}
                            aria-current={currentPath === item.url ? 'page' : undefined}
                            className={
                                'rounded-[10px] px-3 py-2 text-sm font-medium whitespace-nowrap ' +
                                (currentPath === item.url ? 'bg-brand-soft text-brand' : 'text-ink-2 hover:bg-soft')
                            }
                        >
                            {item.title}
                        </Link>
                    ))}
                </nav>
                <section className="card w-full max-w-xl">
                    <header className="border-line mb-5 border-b pb-4">
                        <h2 className="text-lg font-semibold">{title}</h2>
                        {description && <p className="text-ink-2 mt-1 text-sm">{description}</p>}
                    </header>
                    <div className="grid gap-6">{children}</div>
                </section>
            </div>
        </div>
    );
}
