import { Btn, Field, inputCls } from '@/components/erp';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout, { SideCard } from '@/layouts/settings/layout';
import { type SharedData } from '@/types';
import { Head, useForm, usePage } from '@inertiajs/react';
import { FormEventHandler } from 'react';

export default function Profile() {
    const { auth } = usePage<SharedData>().props;

    const { data, setData, patch, errors, processing, recentlySuccessful } = useForm({
        name: auth.user.name,
    });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        patch(route('profile.update'), { preserveScroll: true });
    };

    return (
        <AppLayout>
            <Head title="Profil" />

            <SettingsLayout
                title="Profil"
                description="Email dan peran hanya bisa diubah oleh Owner."
                aside={
                    <SideCard title="Ringkasan akun">
                        <div className="flex items-center gap-3">
                            <span className="bg-brand-soft text-brand font-display grid size-11 shrink-0 place-items-center rounded-full text-lg font-semibold">{auth.user.name.charAt(0).toUpperCase()}</span>
                            <div className="min-w-0">
                                <p className="text-ink truncate font-medium">{auth.user.name}</p>
                                <p className="truncate text-[13px]">{auth.user.email}</p>
                            </div>
                        </div>
                        <p>
                            Peran Anda: <b className="text-ink font-medium">{auth.user.role_label}</b>. Peran menentukan menu yang bisa dibuka.
                        </p>
                        <p>Perlu mengganti email atau peran? Minta Owner mengubahnya.</p>
                    </SideCard>
                }
            >
                <form onSubmit={submit} className="grid gap-6">
                    <Field label="Nama" error={errors.name}>
                        <input className={inputCls} value={data.name} onChange={(e) => setData('name', e.target.value)} required autoComplete="name" />
                    </Field>

                    <dl className="border-line divide-line grid divide-y rounded-xl border text-sm">
                        <div className="flex justify-between gap-4 px-4 py-3">
                            <dt className="text-ink-3">Email</dt>
                            <dd className="text-ink-2 min-w-0 truncate font-medium">{auth.user.email}</dd>
                        </div>
                        <div className="flex justify-between gap-4 px-4 py-3">
                            <dt className="text-ink-3">Peran</dt>
                            <dd className="text-ink-2 font-medium">{auth.user.role_label}</dd>
                        </div>
                    </dl>

                    <div className="flex items-center gap-3">
                        <Btn variant="primary" disabled={processing}>
                            Simpan
                        </Btn>
                        {recentlySuccessful && <span className="text-ok text-sm">Tersimpan</span>}
                    </div>
                </form>
            </SettingsLayout>
        </AppLayout>
    );
}
