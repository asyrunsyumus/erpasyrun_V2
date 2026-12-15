import { Head } from '@inertiajs/react';

import AppearanceTabs from '@/components/appearance-tabs';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';

export default function Appearance() {
    return (
        <AppLayout>
            <Head title="Tampilan" />

            <SettingsLayout title="Tampilan" description="Pilih tema terang, gelap, atau ikuti pengaturan perangkat Anda.">
                <AppearanceTabs />
            </SettingsLayout>
        </AppLayout>
    );
}
