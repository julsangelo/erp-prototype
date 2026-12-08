import { Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { SubmitEvent } from 'react';
import {
    FieldError,
    fieldStyle,
    numCell,
    PageHeader,
} from '@/components/inventory/shared';
import StatusBadge from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { money } from '@/lib/inventory-format';
import { cn } from '@/lib/utils';
import { show as showBom } from '@/routes/manufacturing/boms';
import { store, update } from '@/routes/manufacturing/work-centers';
import type { WorkCenterRow } from '@/types/manufacturing';

export default function WorkCentersIndex({
    workCenters,
    capacityNote,
    can,
}: {
    workCenters: WorkCenterRow[];
    capacityNote: string;
    can: { manage: boolean; costs: boolean };
}) {
    const initial = Number(
        new URLSearchParams(
            typeof window === 'undefined' ? '' : window.location.search,
        ).get('selected'),
    );
    const [selectedId, setSelectedId] = useState<number | 'new' | null>(
        workCenters.find((center) => center.id === initial)?.id ??
            workCenters.find((center) => center.bottleneck)?.id ??
            workCenters[0]?.id ??
            null,
    );
    const selected =
        selectedId === 'new'
            ? null
            : (workCenters.find((center) => center.id === selectedId) ?? null);

    return (
        <AppLayout
            title="Work centers"
            breadcrumbs={[
                { label: 'Manufacturing' },
                { label: 'Work centers' },
            ]}
        >
            <PageHeader
                title="Work centers"
                subtitle="Lines and stations with their hourly cost, overhead rate and weekly load."
                actions={
                    can.manage && (
                        <Button size="sm" onClick={() => setSelectedId('new')}>
                            New work center
                        </Button>
                    )
                }
            />
            <div className="min-w-0 rounded-md border border-border">
                <Table>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead scope="col">Code</TableHead>
                            <TableHead scope="col">Name</TableHead>
                            {can.costs && (
                                <>
                                    <TableHead scope="col" className={numCell}>
                                        Cost / hour (₱)
                                    </TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Overhead / hour (₱)
                                    </TableHead>
                                </>
                            )}
                            <TableHead scope="col" className={numCell}>
                                Capacity / day
                            </TableHead>
                            <TableHead scope="col">Load this week</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {workCenters.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={6}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    No work centers yet.
                                </TableCell>
                            </TableRow>
                        )}
                        {workCenters.map((center) => (
                            <TableRow
                                key={center.id}
                                aria-selected={center.id === selectedId}
                                className={cn(
                                    'cursor-pointer',
                                    center.id === selectedId && 'bg-muted/50',
                                )}
                                onClick={() => setSelectedId(center.id)}
                            >
                                <TableCell>
                                    <button
                                        type="button"
                                        className="font-mono text-xs hover:underline"
                                        onClick={() => setSelectedId(center.id)}
                                    >
                                        {center.code}
                                    </button>
                                    {center.bottleneck && (
                                        <StatusBadge
                                            tone="danger"
                                            className="ml-2"
                                        >
                                            Bottleneck
                                        </StatusBadge>
                                    )}
                                    {center.status !== 'active' && (
                                        <StatusBadge
                                            tone="muted"
                                            className="ml-2"
                                        >
                                            Inactive
                                        </StatusBadge>
                                    )}
                                </TableCell>
                                <TableCell>{center.name}</TableCell>
                                {can.costs && (
                                    <>
                                        <TableCell className={numCell}>
                                            {money(center.cost_display)}
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            {money(center.overhead_display)}
                                        </TableCell>
                                    </>
                                )}
                                <TableCell className={numCell}>
                                    {center.capacity_hours_per_day} h
                                </TableCell>
                                <TableCell>
                                    <LoadBar pct={center.load_pct} />
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </div>
            <p className="text-xs text-muted-foreground">{capacityNote}</p>
            {(selected || selectedId === 'new') && (
                <WorkCenterPanel
                    key={selectedId ?? 'none'}
                    center={selected}
                    can={can}
                    onCreated={() => setSelectedId(null)}
                />
            )}
        </AppLayout>
    );
}

function LoadBar({ pct }: { pct: number }) {
    const over = pct > 90;

    return (
        <div className="flex items-center gap-2">
            <div
                className="h-2 w-32 overflow-hidden rounded-full bg-muted"
                role="meter"
                aria-valuenow={pct}
                aria-valuemin={0}
                aria-valuemax={100}
                aria-label="Load this week"
            >
                <div
                    className={cn(
                        'h-full rounded-full',
                        over ? 'bg-red-600' : 'bg-foreground/70',
                    )}
                    style={{ width: Math.min(100, pct) + '%' }}
                />
            </div>
            <span
                className={cn(
                    'text-xs tabular-nums',
                    over && 'font-semibold text-red-700 dark:text-red-300',
                )}
            >
                {pct}%
            </span>
        </div>
    );
}

function WorkCenterPanel({
    center,
    can,
    onCreated,
}: {
    center: WorkCenterRow | null;
    can: { manage: boolean; costs: boolean };
    onCreated: () => void;
}) {
    const form = useForm({
        code: center?.code ?? '',
        name: center?.name ?? '',
        cost_per_hour: center?.cost_per_hour ?? '',
        overhead_per_hour: center?.overhead_per_hour ?? '',
        capacity_hours_per_day: center?.capacity_hours_per_day ?? '8',
        efficiency_pct: center?.efficiency_pct ?? '100',
        status: center?.status ?? 'active',
    });
    const { data, setData, errors } = form;
    const editable = can.manage;

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.submit(center ? update(center.id) : store(), {
            preserveScroll: true,
            onSuccess: () => {
                if (!center) {
                    onCreated();
                }
            },
        });
    }

    function toggleStatus() {
        if (!center) {
            return;
        }

        router.put(
            update(center.id).url,
            {
                ...data,
                status: data.status === 'active' ? 'archived' : 'active',
            },
            { preserveScroll: true },
        );
    }

    const field = (id: keyof typeof data, label: string, hidden = false) =>
        hidden ? null : (
            <div className="grid gap-1.5">
                <Label htmlFor={'wc-' + id}>{label}</Label>
                <Input
                    id={'wc-' + id}
                    value={data[id]}
                    readOnly={!editable}
                    inputMode={
                        id === 'code' || id === 'name' ? undefined : 'decimal'
                    }
                    aria-invalid={Boolean(errors[id])}
                    onChange={(event) => setData(id, event.target.value)}
                    className={fieldStyle}
                />
                <FieldError message={errors[id]} />
            </div>
        );

    return (
        <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
            <section className="grid gap-4 rounded-md border border-border p-4">
                <h2 className="text-base font-semibold">
                    {center
                        ? center.code + ' · ' + center.name
                        : 'New work center'}
                </h2>
                <form onSubmit={submit} noValidate className="grid gap-4">
                    <div className="grid gap-3 sm:grid-cols-2">
                        {field('code', 'Code')}
                        {field('name', 'Name')}
                        {field(
                            'cost_per_hour',
                            'Cost per hour (₱)',
                            !can.costs,
                        )}
                        {field(
                            'overhead_per_hour',
                            'Overhead per hour (₱)',
                            !can.costs,
                        )}
                        {field(
                            'capacity_hours_per_day',
                            'Capacity per day (h)',
                        )}
                        {field('efficiency_pct', 'Efficiency (%)')}
                    </div>
                    {editable && (
                        <div className="flex justify-end gap-2">
                            {center && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={toggleStatus}
                                >
                                    {center.status === 'active'
                                        ? 'Deactivate'
                                        : 'Activate'}
                                </Button>
                            )}
                            <Button
                                type="submit"
                                size="sm"
                                disabled={form.processing}
                            >
                                {center ? 'Save' : 'Create'}
                            </Button>
                        </div>
                    )}
                </form>
            </section>
            {center && (
                <section className="grid content-start gap-4 rounded-md border border-border p-4">
                    <h2 className="text-base font-semibold">
                        Load this week · capacity{' '}
                        {center.capacity_hours_per_day} h/day at{' '}
                        {center.efficiency_pct}%
                    </h2>
                    <ul
                        className="flex h-40 items-end gap-3"
                        aria-label="Load per day"
                    >
                        {center.days.map((day) => (
                            <li
                                key={day.label}
                                className="flex h-full flex-1 flex-col items-center justify-end gap-1"
                            >
                                <span className="text-xs tabular-nums">
                                    {day.hours} h
                                </span>
                                <div className="flex h-24 w-full items-end rounded bg-muted">
                                    <div
                                        className={cn(
                                            'w-full rounded',
                                            day.over
                                                ? 'bg-red-600'
                                                : 'bg-foreground/70',
                                        )}
                                        style={{
                                            height:
                                                Math.min(100, day.pct) + '%',
                                        }}
                                    />
                                </div>
                                <span className="text-xs text-muted-foreground">
                                    {day.label}
                                </span>
                            </li>
                        ))}
                    </ul>
                    <p className="text-sm text-muted-foreground">
                        Used by:{' '}
                        {center.used_by.length === 0
                            ? 'no BOM yet.'
                            : center.used_by.map((use, position) => (
                                  <span key={use.bom_id + '-' + position}>
                                      {position > 0 && ', '}
                                      <Link
                                          href={showBom(use.bom_id).url}
                                          className="hover:underline"
                                      >
                                          {use.label}
                                      </Link>{' '}
                                      ({use.hours})
                                  </span>
                              ))}
                        . Labour and overhead are applied to WIP from booked
                        hours.
                    </p>
                </section>
            )}
        </div>
    );
}
