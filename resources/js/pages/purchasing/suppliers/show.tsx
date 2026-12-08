import { Link, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import StatusBadge from '@/components/status-badge';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
    AlertDialogTrigger,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { useCan } from '@/lib/permissions';
import { archive, edit, index } from '@/routes/purchasing/suppliers';
import { peso } from '../format';
import PriceList from './price-list';
import type { PriceOptions, PriceRow } from './price-list';

type Supplier = {
    id: number;
    code: string;
    name: string;
    trade_name: string | null;
    tin: string | null;
    vat_status_label: string;
    address: string | null;
    city: string | null;
    contact_person: string | null;
    email: string | null;
    phone: string | null;
    default_ewt_atc: string | null;
    default_ewt_rate: string | null;
    default_ewt_label: string | null;
    service_ewt_atc: string | null;
    service_ewt_rate: string | null;
    service_ewt_label: string | null;
    payment_terms_days: number;
    currency: string;
    match_mode_label: string;
    default_line_type_label: string;
    is_preferred: boolean;
    is_subcontractor: boolean;
    subcontract_location: string | null;
    notes: string | null;
    status: string;
    status_label: string;
    created_at: string | null;
    tolerance: {
        qty_pct: string;
        price_pct: string;
        price_amount: string;
        from_settings: {
            qty_pct: boolean;
            price_pct: boolean;
            price_amount: boolean;
        };
    };
};

export default function SupplierShow({
    supplier,
    prices,
    priceOptions,
}: {
    supplier: Supplier;
    prices: PriceRow[] | null;
    priceOptions: PriceOptions | null;
}) {
    const can = useCan();
    const { purchasing } = usePage().props;
    const [confirming, setConfirming] = useState(false);
    const archiveForm = useForm({});
    const canManage = can('purchasing.suppliers.manage');
    const usesDefaults =
        supplier.tolerance.from_settings.qty_pct &&
        supplier.tolerance.from_settings.price_pct &&
        supplier.tolerance.from_settings.price_amount;
    const ewt = [
        supplier.default_ewt_atc &&
            supplier.default_ewt_atc +
                ' · ' +
                supplier.default_ewt_rate +
                '% on goods',
        supplier.service_ewt_atc &&
            supplier.service_ewt_atc +
                ' · ' +
                supplier.service_ewt_rate +
                '% on services',
    ].filter(Boolean);
    const subtitle = [
        supplier.trade_name,
        supplier.city,
        supplier.created_at &&
            'supplier since ' + supplier.created_at.slice(0, 4),
    ]
        .filter(Boolean)
        .join(' · ');

    return (
        <AppLayout
            title={supplier.name}
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Suppliers', href: index().url },
                { label: supplier.name },
            ]}
        >
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="grid gap-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <h1 className="text-2xl font-semibold tracking-tight">
                            {supplier.name}
                        </h1>
                        {supplier.is_preferred && (
                            <StatusBadge tone="info">Preferred</StatusBadge>
                        )}
                        {purchasing?.features.subcontracting &&
                            supplier.is_subcontractor && (
                                <StatusBadge tone="info">
                                    Subcontractor
                                    {supplier.subcontract_location
                                        ? ' · ' + supplier.subcontract_location
                                        : ''}
                                </StatusBadge>
                            )}
                        {supplier.status !== 'active' && (
                            <StatusBadge tone="muted">
                                {supplier.status_label}
                            </StatusBadge>
                        )}
                    </div>
                    <p className="text-sm text-muted-foreground">
                        {supplier.code}
                        {subtitle ? ' · ' + subtitle : ''}
                    </p>
                </div>
                {canManage && (
                    <div className="flex gap-2">
                        {supplier.status === 'active' && (
                            <AlertDialog
                                open={confirming}
                                onOpenChange={(open) => {
                                    if (!archiveForm.processing) {
                                        setConfirming(open);
                                    }
                                }}
                            >
                                <AlertDialogTrigger asChild>
                                    <Button variant="outline" size="sm">
                                        Archive
                                    </Button>
                                </AlertDialogTrigger>
                                <AlertDialogContent size="sm">
                                    <AlertDialogHeader>
                                        <AlertDialogTitle>
                                            Archive {supplier.name}?
                                        </AlertDialogTitle>
                                        <AlertDialogDescription>
                                            The supplier stays on existing
                                            documents but can no longer be
                                            picked on new ones. Nothing is
                                            deleted.
                                        </AlertDialogDescription>
                                    </AlertDialogHeader>
                                    <AlertDialogFooter>
                                        <AlertDialogCancel
                                            disabled={archiveForm.processing}
                                        >
                                            Cancel
                                        </AlertDialogCancel>
                                        <Button
                                            disabled={archiveForm.processing}
                                            onClick={() =>
                                                archiveForm.submit(
                                                    archive(supplier.id),
                                                    {
                                                        preserveScroll: true,
                                                        onSuccess: () =>
                                                            setConfirming(
                                                                false,
                                                            ),
                                                    },
                                                )
                                            }
                                        >
                                            Archive supplier
                                        </Button>
                                    </AlertDialogFooter>
                                </AlertDialogContent>
                            </AlertDialog>
                        )}
                        <Button asChild size="sm">
                            <Link href={edit(supplier.id)}>Edit</Link>
                        </Button>
                    </div>
                )}
            </div>

            <div className="grid gap-4 lg:grid-cols-2">
                <InfoCard title="Tax and payment">
                    <Row label="TIN">{supplier.tin ?? '—'}</Row>
                    <Row label="Registration">{supplier.vat_status_label}</Row>
                    <Row label="EWT ATC">
                        {ewt.length > 0 ? ewt.join('; ') : 'None'}
                    </Row>
                    <Row label="Terms">
                        {supplier.payment_terms_days} days · {supplier.currency}
                    </Row>
                </InfoCard>
                <InfoCard title="Purchasing rules">
                    <Row label="Matching">{supplier.match_mode_label}</Row>
                    <Row label="Tolerance">
                        Qty ±{supplier.tolerance.qty_pct}% · price ±
                        {supplier.tolerance.price_pct}% or{' '}
                        {peso(supplier.tolerance.price_amount)}
                        {usesDefaults && (
                            <span className="text-muted-foreground">
                                {' '}
                                (company default)
                            </span>
                        )}
                    </Row>
                    <Row label="Default line type">
                        {supplier.default_line_type_label}
                    </Row>
                    <Row label="Status">{supplier.status_label}</Row>
                </InfoCard>
                <InfoCard title="Contact">
                    <Row label="Contact person">
                        {supplier.contact_person ?? '—'}
                    </Row>
                    <Row label="Email">{supplier.email ?? '—'}</Row>
                    <Row label="Phone">{supplier.phone ?? '—'}</Row>
                    <Row label="Address">
                        {[supplier.address, supplier.city]
                            .filter(Boolean)
                            .join(', ') || '—'}
                    </Row>
                </InfoCard>
                <InfoCard title="Performance · 12 months">
                    <Row label="On time">—</Row>
                    <Row label="QC rejects">—</Row>
                    <Row label="Spend">—</Row>
                    <Row label="Open">—</Row>
                    <p className="text-xs text-muted-foreground">
                        Filled in once purchase orders and receipts exist.
                    </p>
                </InfoCard>
            </div>

            {supplier.notes && (
                <InfoCard title="Notes">
                    <p className="text-sm whitespace-pre-line">
                        {supplier.notes}
                    </p>
                </InfoCard>
            )}

            {purchasing?.features.supplier_price_lists && prices !== null && (
                <PriceList
                    supplierId={supplier.id}
                    prices={prices}
                    options={priceOptions}
                />
            )}
        </AppLayout>
    );
}

function InfoCard({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="grid content-start gap-3 rounded-lg border border-border p-4">
            <h2 className="text-[15px] font-semibold">{title}</h2>
            <div className="grid gap-2 text-sm">{children}</div>
        </section>
    );
}

function Row({ label, children }: { label: string; children: ReactNode }) {
    return (
        <dl className="grid gap-0.5 sm:grid-cols-[9rem_1fr] sm:gap-3">
            <dt className="text-muted-foreground">{label}</dt>
            <dd>{children}</dd>
        </dl>
    );
}
