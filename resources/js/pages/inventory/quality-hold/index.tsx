import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import {
    FieldError,
    numCell,
    PageHeader,
    SelectBox,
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
import { index, release, tests as saveTests } from '@/routes/inventory/qc';
import type { Option } from '@/types/inventory';

type QcTest = {
    test: string;
    spec: string | null;
    result: string | null;
    status: 'pass' | 'fail' | 'pending';
};

type Selected = {
    id: number;
    lot_no: string;
    item: string;
    qty: string;
    qty_raw: string | null;
    locations: string[];
    source: string | null;
    mfg_date: string | null;
    qc_status: string;
    tests: QcTest[];
    has_pending: boolean;
};

const testTones = {
    pass: 'success',
    fail: 'danger',
    pending: 'warning',
} as const;

type Props = {
    lots: {
        id: number;
        lot_no: string;
        item: string;
        sku: string;
        qty: string;
        source: string | null;
        waiting: string;
    }[];
    selected: Selected | null;
    locations: Option[];
    canRelease: boolean;
    idempotencyKey: string;
};

/** Keyed by the selected lot so the test and decision state resets per lot. */
export default function QualityHoldIndex(props: Props) {
    return <QualityHoldPage key={props.selected?.id ?? 0} {...props} />;
}

function QualityHoldPage({
    lots,
    selected,
    locations,
    canRelease,
    idempotencyKey,
}: Props) {
    const { errors } = usePage().props as { errors: Record<string, string> };
    const [tests, setTests] = useState<QcTest[]>(selected?.tests ?? []);
    const [decision, setDecision] = useState('release_all');
    const [qty, setQty] = useState(selected?.qty_raw ?? '');
    const [target, setTarget] = useState(locations[0]?.value ?? '');
    const pending = tests.some((test) => test.status === 'pending');

    function updateTest(position: number, patch: Partial<QcTest>) {
        setTests((state) =>
            state.map((test, at) =>
                at === position ? { ...test, ...patch } : test,
            ),
        );
    }

    return (
        <AppLayout
            title="Quality hold"
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Quality hold' }]}
        >
            <PageHeader
                title="Quality hold"
                subtitle="Lots waiting for QC. Release moves them to stock; reject sends them to scrap."
            />
            <div className="grid gap-5 xl:grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)]">
                <div className="grid content-start gap-2">
                    <p className="text-sm text-muted-foreground">
                        On hold · available stock excludes everything here.
                    </p>
                    <div className="min-w-0 rounded-md border border-border">
                        <Table>
                            <TableHeader className="bg-muted/60">
                                <TableRow>
                                    <TableHead scope="col">Lot</TableHead>
                                    <TableHead scope="col">Item</TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Qty
                                    </TableHead>
                                    <TableHead scope="col">Source</TableHead>
                                    <TableHead scope="col">Waiting</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {lots.map((lot) => (
                                    <TableRow
                                        key={lot.id}
                                        className={
                                            lot.id === selected?.id
                                                ? 'bg-muted/50'
                                                : undefined
                                        }
                                    >
                                        <TableCell>
                                            <Link
                                                href={
                                                    index({
                                                        query: { lot: lot.id },
                                                    }).url
                                                }
                                                className="font-mono text-xs hover:underline"
                                            >
                                                {lot.lot_no}
                                            </Link>
                                        </TableCell>
                                        <TableCell>{lot.item}</TableCell>
                                        <TableCell className={numCell}>
                                            {lot.qty}
                                        </TableCell>
                                        <TableCell className="font-mono text-xs">
                                            {lot.source ?? '—'}
                                        </TableCell>
                                        <TableCell>{lot.waiting}</TableCell>
                                    </TableRow>
                                ))}
                                {lots.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={5}
                                            className="py-8 text-center text-muted-foreground"
                                        >
                                            Nothing on quality hold.
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                    </div>
                </div>
                {selected && (
                    <section
                        aria-label={'Release ' + selected.lot_no}
                        className="grid content-start gap-4 rounded-md border border-border p-4"
                    >
                        <div>
                            <h2 className="font-semibold">
                                {selected.lot_no} · {selected.item}
                            </h2>
                            <p className="text-sm text-muted-foreground">
                                {selected.qty} in{' '}
                                {selected.locations.join(', ') || '—'}
                                {selected.source &&
                                    ' · from ' + selected.source}
                                {selected.mfg_date &&
                                    ' · made ' + selected.mfg_date}
                            </p>
                        </div>
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead scope="col">Test</TableHead>
                                    <TableHead scope="col">Spec</TableHead>
                                    <TableHead scope="col">Result</TableHead>
                                    <TableHead scope="col">Status</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {tests.map((test, position) => (
                                    <TableRow key={position}>
                                        {canRelease ? (
                                            <>
                                                <TableCell>
                                                    <Input
                                                        aria-label="Test"
                                                        className="h-8"
                                                        value={test.test}
                                                        onChange={(event) =>
                                                            updateTest(
                                                                position,
                                                                {
                                                                    test: event
                                                                        .target
                                                                        .value,
                                                                },
                                                            )
                                                        }
                                                    />
                                                </TableCell>
                                                <TableCell>
                                                    <Input
                                                        aria-label="Spec"
                                                        className="h-8"
                                                        value={test.spec ?? ''}
                                                        onChange={(event) =>
                                                            updateTest(
                                                                position,
                                                                {
                                                                    spec: event
                                                                        .target
                                                                        .value,
                                                                },
                                                            )
                                                        }
                                                    />
                                                </TableCell>
                                                <TableCell>
                                                    <Input
                                                        aria-label="Result"
                                                        className="h-8"
                                                        value={
                                                            test.result ?? ''
                                                        }
                                                        onChange={(event) =>
                                                            updateTest(
                                                                position,
                                                                {
                                                                    result: event
                                                                        .target
                                                                        .value,
                                                                },
                                                            )
                                                        }
                                                    />
                                                </TableCell>
                                                <TableCell className="w-32">
                                                    <SelectBox
                                                        size="sm"
                                                        label="Status"
                                                        value={test.status}
                                                        onChange={(value) =>
                                                            updateTest(
                                                                position,
                                                                {
                                                                    status: value as QcTest['status'],
                                                                },
                                                            )
                                                        }
                                                        options={[
                                                            {
                                                                value: 'pass',
                                                                label: 'Pass',
                                                            },
                                                            {
                                                                value: 'fail',
                                                                label: 'Fail',
                                                            },
                                                            {
                                                                value: 'pending',
                                                                label: 'Pending',
                                                            },
                                                        ]}
                                                    />
                                                </TableCell>
                                            </>
                                        ) : (
                                            <>
                                                <TableCell>
                                                    {test.test}
                                                </TableCell>
                                                <TableCell>
                                                    {test.spec ?? '—'}
                                                </TableCell>
                                                <TableCell>
                                                    {test.result ?? '—'}
                                                </TableCell>
                                                <TableCell>
                                                    <StatusBadge
                                                        tone={
                                                            testTones[
                                                                test.status
                                                            ]
                                                        }
                                                    >
                                                        {test.status}
                                                    </StatusBadge>
                                                </TableCell>
                                            </>
                                        )}
                                    </TableRow>
                                ))}
                                {tests.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={4}
                                            className="text-muted-foreground"
                                        >
                                            No QC tests recorded.
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                        {canRelease && (
                            <div className="flex gap-2">
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        setTests((state) => [
                                            ...state,
                                            {
                                                test: '',
                                                spec: '',
                                                result: '',
                                                status: 'pending',
                                            },
                                        ])
                                    }
                                >
                                    Add test
                                </Button>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        router.put(
                                            saveTests(selected.id),
                                            { tests },
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    Save results
                                </Button>
                            </div>
                        )}
                        {canRelease && (
                            <fieldset className="grid gap-3">
                                <legend className="mb-1 text-sm font-medium">
                                    Decision
                                </legend>
                                {[
                                    {
                                        value: 'release_all',
                                        label: 'Release all ' + selected.qty,
                                        help: 'Transfer out of quarantine; the lot becomes Released',
                                    },
                                    {
                                        value: 'partial',
                                        label: 'Partial release',
                                        help: 'Release part, keep the rest on hold in quarantine',
                                    },
                                    {
                                        value: 'reject',
                                        label: 'Reject',
                                        help: 'Scrap (reason QCR); the lot becomes Rejected',
                                    },
                                ].map((option) => (
                                    <label
                                        key={option.value}
                                        className="flex items-start gap-2 text-sm"
                                    >
                                        <input
                                            type="radio"
                                            name="decision"
                                            value={option.value}
                                            checked={decision === option.value}
                                            onChange={() =>
                                                setDecision(option.value)
                                            }
                                            className="mt-1"
                                        />
                                        <span>
                                            {option.label}
                                            <span className="block text-xs text-muted-foreground">
                                                {option.help}
                                            </span>
                                        </span>
                                    </label>
                                ))}
                                {decision === 'partial' && (
                                    <div className="grid max-w-48 gap-1.5">
                                        <Label htmlFor="qty">
                                            Quantity to release
                                        </Label>
                                        <Input
                                            id="qty"
                                            inputMode="decimal"
                                            value={qty}
                                            onChange={(event) =>
                                                setQty(event.target.value)
                                            }
                                            aria-invalid={!!errors.qty}
                                        />
                                        <FieldError message={errors.qty} />
                                    </div>
                                )}
                                {decision !== 'reject' && (
                                    <div className="grid max-w-64 gap-1.5">
                                        <Label htmlFor="to_location_id">
                                            Released to
                                        </Label>
                                        <SelectBox
                                            id="to_location_id"
                                            value={target}
                                            onChange={setTarget}
                                            options={locations}
                                            invalid={!!errors.to_location_id}
                                        />
                                        <FieldError
                                            message={errors.to_location_id}
                                        />
                                    </div>
                                )}
                                <FieldError message={errors.decision} />
                                <FieldError message={errors.document} />
                                {pending && decision !== 'reject' && (
                                    <p className="text-sm text-muted-foreground">
                                        Release is blocked while a test is
                                        pending.
                                    </p>
                                )}
                                <div>
                                    <Button
                                        size="sm"
                                        variant={
                                            decision === 'reject'
                                                ? 'destructive'
                                                : 'default'
                                        }
                                        disabled={
                                            pending && decision !== 'reject'
                                        }
                                        onClick={() =>
                                            router.post(
                                                release(selected.id),
                                                {
                                                    decision,
                                                    qty:
                                                        decision === 'partial'
                                                            ? qty
                                                            : null,
                                                    to_location_id:
                                                        decision === 'reject'
                                                            ? null
                                                            : Number(target),
                                                    idempotency_key:
                                                        idempotencyKey,
                                                },
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        {decision === 'reject'
                                            ? 'Reject lot'
                                            : decision === 'partial'
                                              ? 'Release ' + (qty || '…')
                                              : 'Release ' + selected.qty}
                                    </Button>
                                </div>
                            </fieldset>
                        )}
                    </section>
                )}
            </div>
        </AppLayout>
    );
}
