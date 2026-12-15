import { BulkBook } from '@/components/book-courier';
import { ErrorBanner, PageHeader, Segmented } from '@/components/erp';
import { type Arrival, type Cancelled, type Group, type Inbound, type IndoOrder } from '@/components/warehouse/bits';
import { TabBatal } from '@/components/warehouse/tab-batal';
import { TabIndo } from '@/components/warehouse/tab-indo';
import { TabPacking } from '@/components/warehouse/tab-packing';
import { TabTerima } from '@/components/warehouse/tab-terima';
import ErpLayout from '@/layouts/erp-layout';
import { useWaybillSync } from '@/lib/waybill-sync';
import { Head, usePage } from '@inertiajs/react';
import { useState } from 'react';

export default function Warehouse({ inbound, arrivals, groups, packCount, bookable, bookSkipped, cancelled, indo }: { inbound: Inbound[]; arrivals: Arrival[]; groups: Group[]; packCount: number; bookable: { id: number; number: string }[]; bookSkipped: { number: string; why: string }[]; cancelled: Cancelled; indo: IndoOrder[] }) {
    const cancelCount = cancelled.orders.length + cancelled.labels.length + cancelled.pending.length;
    const { errors } = usePage().props as unknown as { errors: Record<string, string> };
    const [tab, setTab] = useState<'terima' | 'indo' | 'packing' | 'batal'>(inbound.length === 0 && packCount > 0 ? 'packing' : 'terima');
    // Order Everpro yang menunggu resi (belum dibayar di web Everpro): dicek otomatis, tanpa tombol "Ambil resi".
    useWaybillSync(groups.some((g) => g.orders.some((o) => o.shipment && o.shipment.can_refresh && !o.shipment.waybill_id)));
    return (
        <ErpLayout>
            <Head title="Gudang & Packing" />
            <PageHeader title="Gudang & Packing" subtitle="Kerjakan dari kiri ke kanan: centang kiriman dari Mesir, lalu packing per pembeli." />

            <div className="mb-4 overflow-x-auto">
                <Segmented
                    value={tab}
                    options={[
                        { value: 'terima', label: `1. Dari Mesir (${inbound.length})` },
                        { value: 'indo', label: `Supplier Indo (${indo.length})` },
                        { value: 'packing', label: `2. Siap packing (${packCount})` },
                        { value: 'batal', label: `Dibatalkan (${cancelCount})` },
                    ]}
                    onChange={setTab}
                />
            </div>
            <ErrorBanner message={errors.finish || errors.line || errors.indo} />
            <BulkBook targets={bookable} skipped={bookSkipped} />

            {tab === 'terima' && <TabTerima inbound={inbound} arrivals={arrivals} />}
            {tab === 'indo' && <TabIndo indo={indo} />}
            {tab === 'packing' && <TabPacking groups={groups} />}
            {tab === 'batal' && <TabBatal cancelled={cancelled} cancelCount={cancelCount} />}
        </ErpLayout>
    );
}
