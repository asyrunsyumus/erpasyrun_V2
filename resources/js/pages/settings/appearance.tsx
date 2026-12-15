import { Head } from '@inertiajs/react';

import AppearanceTabs from '@/components/appearance-tabs';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout, { SideCard } from '@/layouts/settings/layout';

export default function Appearance() {
    return (
        <AppLayout>
            <Head title="Tampilan" />

            <SettingsLayout
                title="Tampilan"
                description="Pilih tema terang, gelap, atau ikuti pengaturan perangkat Anda."
                aside={
                    <SideCard title="Kapan dipakai?">
                        <p>
                            <b className="text-ink font-medium">Terang</b> nyaman di ruangan terang dan saat mencetak.
                        </p>
                        <p>
                            <b className="text-ink font-medium">Gelap</b> lebih lembut di mata saat malam atau di ruangan redup.
                        </p>
                        <p>
                            <b className="text-ink font-medium">Ikuti perangkat</b> berganti sendiri sesuai pengaturan HP atau komputer Anda.
                        </p>
                        <p className="text-ink-3">Pilihan ini hanya berlaku di perangkat ini dan tidak mengubah tampilan orang lain.</p>
                    </SideCard>
                }
            >
                <AppearanceTabs />
            </SettingsLayout>
        </AppLayout>
    );
}
