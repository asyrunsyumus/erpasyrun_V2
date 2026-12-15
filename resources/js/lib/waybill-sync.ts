import { router } from '@inertiajs/react';
import { useEffect } from 'react';

function xsrf(): string {
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}

/**
 * Selama halaman terbuka dan ada pengiriman Everpro yang menunggu resi, ERP mengecek ke Everpro tiap ±45 detik.
 * Begitu order dibayar di web Everpro, nomor resi dan PDF masuk sendiri dan halaman ikut diperbarui.
 */
export function useWaybillSync(waiting: boolean, intervalMs = 45000) {
    useEffect(() => {
        if (!waiting) return;
        let stopped = false;
        let busy = false;
        const tick = async () => {
            if (stopped || busy || document.hidden) return;
            busy = true;
            try {
                const res = await fetch('/labels/sync', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf(), 'X-Requested-With': 'XMLHttpRequest' } });
                if (res.ok) {
                    const j = (await res.json()) as { got: number };
                    if (j.got > 0) router.reload();
                }
            } catch {
                // jaringan putus: coba lagi di putaran berikutnya
            } finally {
                busy = false;
            }
        };
        const first = window.setTimeout(tick, 8000);
        const id = window.setInterval(tick, intervalMs);
        return () => {
            stopped = true;
            window.clearTimeout(first);
            window.clearInterval(id);
        };
    }, [waiting, intervalMs]);
}
