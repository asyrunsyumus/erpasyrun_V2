import { Btn, Field, inputCls } from '@/components/erp';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout, { SideCard } from '@/layouts/settings/layout';
import { Head, useForm } from '@inertiajs/react';
import { FormEventHandler, useRef } from 'react';

export default function Password() {
    const passwordInput = useRef<HTMLInputElement>(null);
    const currentPasswordInput = useRef<HTMLInputElement>(null);

    const { data, setData, errors, put, reset, processing, recentlySuccessful } = useForm({
        current_password: '',
        password: '',
        password_confirmation: '',
    });

    const updatePassword: FormEventHandler = (e) => {
        e.preventDefault();

        put(route('password.update'), {
            preserveScroll: true,
            onSuccess: () => reset(),
            onError: (errors) => {
                if (errors.password) {
                    reset('password', 'password_confirmation');
                    passwordInput.current?.focus();
                }

                if (errors.current_password) {
                    reset('current_password');
                    currentPasswordInput.current?.focus();
                }
            },
        });
    };

    return (
        <AppLayout>
            <Head title="Ganti password" />

            <SettingsLayout
                title="Ganti password"
                description="Pakai password yang panjang dan sulit ditebak supaya akun Anda aman."
                aside={
                    <SideCard title="Tips password yang aman">
                        <ul className="list-disc space-y-1.5 pl-5">
                            <li>Makin panjang makin baik. Kalimat singkat yang mudah Anda ingat lebih kuat daripada satu kata rumit.</li>
                            <li>Jangan memakai password yang sama dengan akun lain (email, bank, marketplace).</li>
                            <li>Jangan kirim password lewat WhatsApp atau tulis di tempat yang bisa dilihat orang lain.</li>
                        </ul>
                    </SideCard>
                }
            >
                <form onSubmit={updatePassword} className="grid gap-5">
                    <Field label="Password sekarang" error={errors.current_password}>
                        <input
                            ref={currentPasswordInput}
                            className={inputCls}
                            type="password"
                            value={data.current_password}
                            onChange={(e) => setData('current_password', e.target.value)}
                            autoComplete="current-password"
                        />
                    </Field>

                    <Field label="Password baru" error={errors.password}>
                        <input ref={passwordInput} className={inputCls} type="password" value={data.password} onChange={(e) => setData('password', e.target.value)} autoComplete="new-password" />
                    </Field>

                    <Field label="Ulangi password baru" error={errors.password_confirmation}>
                        <input
                            className={inputCls}
                            type="password"
                            value={data.password_confirmation}
                            onChange={(e) => setData('password_confirmation', e.target.value)}
                            autoComplete="new-password"
                        />
                    </Field>

                    <div className="flex items-center gap-3">
                        <Btn variant="primary" disabled={processing}>
                            Simpan password
                        </Btn>
                        {recentlySuccessful && <span className="text-ok text-sm">Tersimpan</span>}
                    </div>
                </form>
            </SettingsLayout>
        </AppLayout>
    );
}
