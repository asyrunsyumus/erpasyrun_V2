import { BookOpen, Check } from 'lucide-react';
import { type ReactNode } from 'react';
export interface Inbound {
    id: number;
    schedule_id: number;
    qty: number;
    product_id: number;
    title_latin: string;
    title_ar: string | null;
    has_photo: boolean;
    maktabah: string | null;
    schedule: string;
    carrier: string;
}
export interface PackItem {
    id: number;
    qty: number;
    product_id: number;
    title_latin: string;
    title_ar: string | null;
    has_photo: boolean;
    checked: boolean;
}
export interface ShipInfo {
    courier: string;
    service: string | null;
    waybill_id: string | null;
    type: string;
    pickup_at: string | null;
    is_test: boolean;
    can_refresh: boolean;
}
export interface Group {
    customer: string;
    city: string | null;
    orders: { id: number; number: string; channel: string; has_label: boolean; label_downloaded: string | null; paid: boolean; courier: string | null; has_courier: boolean; shipment: ShipInfo | null; items: PackItem[] }[];
}

export interface Arrival {
    id: number;
    qty: number;
    product_id: number;
    title_latin: string;
    title_ar: string | null;
    has_photo: boolean;
    source: string;
    schedule: string | null;
}

export interface IndoOrder {
    id: number;
    number: string;
    customer: string;
    ordered: string;
    items: { product_id: number; qty: number; title_latin: string; title_ar: string | null; has_photo: boolean; supplier: string | null }[];
}
export interface Cancelled {
    orders: { id: number; number: string; customer: string; reason: string | null; final: boolean; at: string; items: string[]; resi: string | null }[];
    labels: { number: string; customer: string; courier: string; waybill_id: string | null; at: string; rebook: boolean }[];
    pending: { order_id: number; number: string; customer: string; courier: string; waybill_id: string | null }[];
}

export function Photo({ id, has, cls }: { id: number; has: boolean; cls: string }) {
    return has ? (
        <img src={`/products/${id}/photo`} alt="" loading="lazy" className={`${cls} bg-soft shrink-0 rounded-md object-cover`} />
    ) : (
        <span className={`${cls} bg-soft text-ink-3 grid shrink-0 place-items-center rounded-md`}>
            <BookOpen className="size-4" />
        </span>
    );
}

/** Checkbox besar yang bisa disentuh dari HP. */
export function Box({ checked, busy, onClick, label }: { checked: boolean; busy?: boolean; onClick?: () => void; label: string }) {
    return (
        <button
            type="button"
            onClick={onClick}
            disabled={busy || !onClick}
            aria-label={label}
            className={
                'grid size-8 shrink-0 place-items-center rounded-lg border-2 transition duration-150 ' +
                (checked ? 'border-ok bg-ok text-white' : 'border-input bg-surface hover:border-brand active:scale-95') +
                (busy ? ' opacity-50' : '')
            }
        >
            {checked && <Check className="size-[18px]" strokeWidth={2.5} />}
        </button>
    );
}
/** Judul bagian: lingkaran ikon + judul + keterangan kecil, dipakai di kartu Gudang. */
export function IconTitle({ icon, title, hint, children }: { icon: ReactNode; title: ReactNode; hint?: ReactNode; children?: ReactNode }) {
    return (
        <div className="mb-3 flex flex-wrap items-center gap-2.5">
            <span className="bg-brand-soft text-brand grid size-9 place-items-center rounded-full">{icon}</span>
            <div className="min-w-0 flex-1">
                <h2 className="font-display text-lg leading-tight font-semibold">{title}</h2>
                {hint && <p className="text-ink-3 text-[13px]">{hint}</p>}
            </div>
            {children}
        </div>
    );
}
