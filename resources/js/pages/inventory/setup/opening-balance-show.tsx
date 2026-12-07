import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import {
    Card,
    codeCell,
    ErrorNotice,
    SetupShell,
    tableHead,
} from '@/components/inventory/settings-nav';
import { ConfirmButton, numCell } from '@/components/inventory/shared';
import { Kpi, WizardSteps } from '@/components/inventory/wizard-steps';
import StatusBadge from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { money } from '@/lib/inventory-format';
import { show as showDocument } from '@/routes/inventory/documents';
import {
    errors as errorReport,
    index,
    post,
    template,
} from '@/routes/inventory/opening-balances';

type ImportInfo = {
    id: number;
    file_name: string;
    balance_date: string;
    warehouse: string;
    counter_account: string;
    status: string;
    created_by: string;
    created_at: string | null;
    document: { id: number; number: string; status: string } | null;
};

type Issue = {
    row_no: number;
    sku: string | null;
    column: string;
    level: 'error' | 'warning';
    message: string;
    value: string | null;
};

type PreviewRow = {
    row_no: number;
    sku: string;
    item: string;
    location: string;
    lot_no: string | null;
    expiry_date: string | null;
    qty: string;
    unit_cost: string | null;
    value: string | null;
};

export default function OpeningBalanceShow({
    import: info,
    stats,
    issues,
    issueCount,
    preview,
    can,
}: {
    import: ImportInfo;
    stats: {
        rows: number;
        valid: number;
        warnings: number;
        errors: number;
        total_value: string | null;
    };
    issues: Issue[];
    issueCount: number;
    preview: PreviewRow[];
    can: { post: boolean };
}) {
    const [posting, setPosting] = useState(false);
    const posted = info.document !== null;
    const step = posted ? 4 : stats.errors > 0 ? 2 : 3;

    function submitPost() {
        router.post(
            post(info.id).url,
            {},
            {
                preserveScroll: true,
                onStart: () => setPosting(true),
                onFinish: () => setPosting(false),
            },
        );
    }

    return (
        <SetupShell
            title="Opening balance import"
            breadcrumb="Opening balances"
            current="opening-balances"
            subtitle="Upload quantities, lots and costs as of your cut-off date. Nothing posts until the file is clean."
        >
            <WizardSteps current={step} done={posted} />
            <ErrorNotice fields={['import', 'document']} />

            <Card
                title="File"
                labelledBy="ob-file"
                actions={
                    <>
                        <Button asChild size="sm" variant="outline">
                            <a href={template().url}>Download template</a>
                        </Button>
                        {!posted && (
                            <Button asChild size="sm" variant="outline">
                                <Link href={index().url}>Replace file</Link>
                            </Button>
                        )}
                    </>
                }
            >
                <div className="grid gap-1">
                    <b className="text-sm">{info.file_name}</b>
                    <span className="text-xs text-muted-foreground">
                        {stats.rows} rows · uploaded by {info.created_by}
                    </span>
                </div>
                <dl className="grid grid-cols-[repeat(auto-fit,minmax(180px,1fr))] gap-3 text-sm">
                    <div>
                        <dt className="text-xs text-muted-foreground">
                            Balance date
                        </dt>
                        <dd>{info.balance_date}</dd>
                    </div>
                    <div>
                        <dt className="text-xs text-muted-foreground">
                            Warehouse
                        </dt>
                        <dd>{info.warehouse}</dd>
                    </div>
                    <div>
                        <dt className="text-xs text-muted-foreground">
                            Counter-account
                        </dt>
                        <dd className="font-mono text-xs">
                            {info.counter_account} · Opening Balance Equity
                        </dd>
                    </div>
                </dl>
            </Card>

            <div className="grid grid-cols-[repeat(auto-fit,minmax(170px,1fr))] gap-3">
                <Kpi label="Rows" value={String(stats.rows)} />
                <Kpi
                    label="Valid"
                    value={String(stats.valid)}
                    hint="ready to post"
                />
                <Kpi
                    label="Warnings"
                    value={String(stats.warnings)}
                    hint="can post after review"
                />
                <Kpi
                    label="Errors"
                    value={String(stats.errors)}
                    hint="fix and re-upload"
                />
                <Kpi
                    label="Total value"
                    value={money(stats.total_value)}
                    hint="valid rows only"
                />
            </div>

            <Card
                title="Rows that need attention"
                labelledBy="ob-issues"
                actions={
                    issueCount > 0 && (
                        <Button asChild size="sm" variant="outline">
                            <a href={errorReport(info.id).url}>
                                Download error report
                            </a>
                        </Button>
                    )
                }
                description={
                    issueCount > issues.length
                        ? `First ${issues.length} of ${issueCount} issues shown.`
                        : undefined
                }
            >
                <div className="rounded-md border border-border">
                    <Table aria-labelledby="ob-issues">
                        <TableHeader className={tableHead}>
                            <TableRow>
                                <TableHead scope="col">Row</TableHead>
                                <TableHead scope="col">SKU</TableHead>
                                <TableHead scope="col">Column</TableHead>
                                <TableHead scope="col">Level</TableHead>
                                <TableHead scope="col">Issue</TableHead>
                                <TableHead scope="col">Value</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {issues.map((issue, position) => (
                                <TableRow
                                    key={
                                        issue.row_no +
                                        '-' +
                                        issue.column +
                                        '-' +
                                        position
                                    }
                                >
                                    <TableCell className="tabular-nums">
                                        {issue.row_no}
                                    </TableCell>
                                    <TableCell className={codeCell}>
                                        {issue.sku ?? '—'}
                                    </TableCell>
                                    <TableCell className={codeCell}>
                                        {issue.column}
                                    </TableCell>
                                    <TableCell>
                                        <StatusBadge
                                            tone={
                                                issue.level === 'error'
                                                    ? 'danger'
                                                    : 'warning'
                                            }
                                        >
                                            {issue.level === 'error'
                                                ? 'Error'
                                                : 'Warning'}
                                        </StatusBadge>
                                    </TableCell>
                                    <TableCell>{issue.message}</TableCell>
                                    <TableCell className={codeCell}>
                                        {issue.value ?? '(empty)'}
                                    </TableCell>
                                </TableRow>
                            ))}
                            {issues.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={6}
                                        className="py-6 text-center text-muted-foreground"
                                    >
                                        Every row passed the checks.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>
            </Card>

            <Card
                title="Preview of valid rows"
                labelledBy="ob-preview"
                description={`${stats.valid} rows · first ${preview.length} shown`}
            >
                <div className="rounded-md border border-border">
                    <Table aria-labelledby="ob-preview">
                        <TableHeader className={tableHead}>
                            <TableRow>
                                <TableHead scope="col">SKU</TableHead>
                                <TableHead scope="col">Item</TableHead>
                                <TableHead scope="col">Location</TableHead>
                                <TableHead scope="col">Lot</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Qty
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Unit cost
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Value
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {preview.map((row) => (
                                <TableRow key={row.row_no}>
                                    <TableCell className={codeCell}>
                                        {row.sku}
                                    </TableCell>
                                    <TableCell>{row.item}</TableCell>
                                    <TableCell className={codeCell}>
                                        {row.location}
                                    </TableCell>
                                    <TableCell className={codeCell}>
                                        {row.lot_no ?? '—'}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {row.qty}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {money(row.unit_cost)}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {money(row.value)}
                                    </TableCell>
                                </TableRow>
                            ))}
                            {preview.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={7}
                                        className="py-6 text-center text-muted-foreground"
                                    >
                                        No valid rows.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>
            </Card>

            <div className="flex flex-wrap items-center justify-between gap-3">
                {posted && info.document ? (
                    <p className="text-sm">
                        Posted as{' '}
                        <Link
                            href={showDocument(info.document.id).url}
                            className="font-medium underline"
                        >
                            {info.document.number}
                        </Link>
                        {info.document.status === 'for_approval'
                            ? ', waiting for approval.'
                            : '.'}
                    </p>
                ) : (
                    <p className="text-sm text-muted-foreground">
                        {stats.errors > 0
                            ? 'Errors block posting: fix the file and upload it again.'
                            : 'Posting creates one opening-balance document that goes to approval. Do a trial count first; dirty opening balances mean wrong cost from day one.'}
                    </p>
                )}
                {!posted && (
                    <div className="flex gap-2">
                        <Button asChild size="sm" variant="outline">
                            <Link href={index().url}>Cancel import</Link>
                        </Button>
                        <ConfirmButton
                            label={
                                posting ? 'Posting…' : 'Post opening balance'
                            }
                            title="Post the opening balance?"
                            description={`One document with ${stats.valid} lines is created and sent for approval. Warnings stay as they are.`}
                            onConfirm={submitPost}
                            disabled={!can.post || posting}
                        />
                    </div>
                )}
            </div>
        </SetupShell>
    );
}
