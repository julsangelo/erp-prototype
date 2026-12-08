import { Link, useForm } from '@inertiajs/react';
import type { SubmitEvent } from 'react';
import {
    Card,
    codeCell,
    SetupShell,
    tableHead,
} from '@/components/inventory/settings-nav';
import {
    FieldError,
    fieldStyle,
    numCell,
    SelectBox,
} from '@/components/inventory/shared';
import { WizardSteps } from '@/components/inventory/wizard-steps';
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
import { show as showDocument } from '@/routes/inventory/documents';
import { show, template, upload } from '@/routes/inventory/opening-balances';

type ImportRow = {
    id: number;
    file_name: string;
    balance_date: string;
    warehouse: string;
    status: string;
    rows: number;
    errors: number;
    document: { id: number; number: string } | null;
};

type UploadForm = {
    file: File | null;
    balance_date: string;
    warehouse_id: string;
    counter_account: string;
};

export default function OpeningBalances({
    imports,
    warehouses,
    counterAccounts,
    defaults,
    columns,
}: {
    imports: ImportRow[];
    warehouses: { id: number; label: string }[];
    counterAccounts: { value: string; label: string }[];
    defaults: { balance_date: string; counter_account: string };
    columns: string[];
}) {
    const form = useForm<UploadForm>({
        file: null,
        balance_date: defaults.balance_date,
        warehouse_id: String(warehouses[0]?.id ?? ''),
        counter_account: defaults.counter_account,
    });

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            warehouse_id:
                data.warehouse_id === '' ? null : Number(data.warehouse_id),
        }));
        form.submit(upload(), { forceFormData: true, preserveScroll: true });
    }

    return (
        <SetupShell
            title="Opening balance import"
            breadcrumb="Opening balances"
            current="opening-balances"
            subtitle="Upload quantities, lots and costs as of your cut-off date. Nothing posts until the file is clean."
        >
            <WizardSteps current={1} />

            <Card
                title="File"
                labelledBy="ob-file"
                actions={
                    <Button asChild size="sm" variant="outline">
                        <a href={template().url}>Download template</a>
                    </Button>
                }
                description={
                    <>
                        CSV or Excel .xlsx (first sheet only) with the header
                        row{' '}
                        <span className="font-mono text-xs">
                            {columns.join(', ')}
                        </span>
                        . Location codes are full paths (VAL/RM/A-01); a blank
                        unit means the item&apos;s base unit; unit cost is per
                        unit of the row. Formulas are read as the values Excel
                        saved.
                    </>
                }
            >
                <form onSubmit={submit} noValidate className="grid gap-4">
                    <div className="grid grid-cols-[repeat(auto-fit,minmax(200px,1fr))] gap-3">
                        <div className="grid content-start gap-1.5">
                            <Label htmlFor="ob-upload">CSV or .xlsx file</Label>
                            <Input
                                id="ob-upload"
                                type="file"
                                accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                                aria-invalid={Boolean(form.errors.file)}
                                aria-describedby={
                                    form.errors.file
                                        ? 'ob-upload-error'
                                        : undefined
                                }
                                onChange={(event) =>
                                    form.setData(
                                        'file',
                                        event.target.files?.[0] ?? null,
                                    )
                                }
                                className={fieldStyle}
                            />
                            <FieldError
                                id="ob-upload-error"
                                message={form.errors.file}
                            />
                        </div>
                        <div className="grid content-start gap-1.5">
                            <Label htmlFor="ob-date">Balance date</Label>
                            <Input
                                id="ob-date"
                                type="date"
                                value={form.data.balance_date}
                                aria-invalid={Boolean(form.errors.balance_date)}
                                onChange={(event) =>
                                    form.setData(
                                        'balance_date',
                                        event.target.value,
                                    )
                                }
                                className={fieldStyle}
                            />
                            <FieldError message={form.errors.balance_date} />
                        </div>
                        <div className="grid content-start gap-1.5">
                            <Label htmlFor="ob-warehouse">Warehouse</Label>
                            <SelectBox
                                id="ob-warehouse"
                                value={form.data.warehouse_id}
                                onChange={(value) =>
                                    form.setData('warehouse_id', value)
                                }
                                options={warehouses.map((row) => ({
                                    value: String(row.id),
                                    label: row.label,
                                }))}
                                invalid={Boolean(form.errors.warehouse_id)}
                                className="h-10"
                            />
                            <FieldError message={form.errors.warehouse_id} />
                        </div>
                        <div className="grid content-start gap-1.5">
                            <Label htmlFor="ob-counter">Counter-account</Label>
                            <SelectBox
                                id="ob-counter"
                                value={form.data.counter_account}
                                onChange={(value) =>
                                    form.setData('counter_account', value)
                                }
                                options={counterAccounts}
                                invalid={Boolean(form.errors.counter_account)}
                                className="h-10"
                            />
                            <FieldError message={form.errors.counter_account} />
                        </div>
                    </div>
                    <div className="flex justify-end">
                        <Button
                            type="submit"
                            size="sm"
                            disabled={
                                form.processing || form.data.file === null
                            }
                        >
                            {form.processing
                                ? 'Checking…'
                                : 'Upload and validate'}
                        </Button>
                    </div>
                </form>
            </Card>

            <Card title="Recent imports" labelledBy="ob-recent">
                <div className="rounded-md border border-border">
                    <Table aria-labelledby="ob-recent">
                        <TableHeader className={tableHead}>
                            <TableRow>
                                <TableHead scope="col">File</TableHead>
                                <TableHead scope="col">Balance date</TableHead>
                                <TableHead scope="col">Warehouse</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Rows
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Errors
                                </TableHead>
                                <TableHead scope="col">Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {imports.map((row) => (
                                <TableRow key={row.id}>
                                    <TableCell>
                                        <Link
                                            href={show(row.id).url}
                                            className="font-medium hover:underline"
                                        >
                                            {row.file_name}
                                        </Link>
                                    </TableCell>
                                    <TableCell>{row.balance_date}</TableCell>
                                    <TableCell className={codeCell}>
                                        {row.warehouse}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {row.rows}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {row.errors}
                                    </TableCell>
                                    <TableCell>
                                        {row.document ? (
                                            <Link
                                                href={
                                                    showDocument(
                                                        row.document.id,
                                                    ).url
                                                }
                                                className="hover:underline"
                                            >
                                                <StatusBadge tone="success">
                                                    Posted ·{' '}
                                                    {row.document.number}
                                                </StatusBadge>
                                            </Link>
                                        ) : row.errors > 0 ? (
                                            <StatusBadge tone="danger">
                                                Has errors
                                            </StatusBadge>
                                        ) : (
                                            <StatusBadge tone="info">
                                                Ready to review
                                            </StatusBadge>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                            {imports.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={6}
                                        className="py-6 text-center text-muted-foreground"
                                    >
                                        No imports yet.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>
            </Card>
        </SetupShell>
    );
}
