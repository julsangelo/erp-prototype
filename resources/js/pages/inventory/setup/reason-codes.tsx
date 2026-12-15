import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { SubmitEvent } from 'react';
import {
    Card,
    CheckboxField,
    codeCell,
    ErrorNotice,
    SetupShell,
    tableHead,
} from '@/components/inventory/settings-nav';
import {
    FieldError,
    fieldStyle,
    SelectBox,
} from '@/components/inventory/shared';
import AccountPicker from '@/components/accounting/account-picker';
import type { ChartOption } from '@/components/accounting/account-picker';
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
import { cn } from '@/lib/utils';
import { store, update } from '@/routes/inventory/reason-codes';

type ReasonCodeRow = {
    id: number;
    code: string;
    name: string;
    affects: string;
    affects_label: string;
    gl_account: string | null;
    requires_approval: boolean;
    required_attachments: string[];
    is_system: boolean;
    status: string;
    in_use: boolean;
};

type Filter = 'all' | 'active' | 'inactive' | 'system';

export default function ReasonCodes({
    reasonCodes,
    affectsOptions,
    glAccounts,
}: {
    reasonCodes: ReasonCodeRow[];
    affectsOptions: { value: string; label: string }[];
    glAccounts: ChartOption[];
}) {
    const [search, setSearch] = useState('');
    const [filter, setFilter] = useState<Filter>('all');
    const [editing, setEditing] = useState<ReasonCodeRow | 'new' | null>(null);
    const term = search.trim().toLowerCase();
    const inFilter = (row: ReasonCodeRow, key: Filter) =>
        key === 'all' ||
        (key === 'system' && row.is_system) ||
        (key === 'active' && row.status === 'active') ||
        (key === 'inactive' && row.status !== 'active');
    const rows = reasonCodes.filter(
        (row) =>
            inFilter(row, filter) &&
            (term === '' ||
                row.code.toLowerCase().includes(term) ||
                row.name.toLowerCase().includes(term)),
    );
    const filters: { key: Filter; label: string }[] = [
        { key: 'all', label: 'All' },
        { key: 'active', label: 'Active' },
        { key: 'inactive', label: 'Inactive' },
        { key: 'system', label: 'System' },
    ];

    return (
        <SetupShell
            title="Reason codes"
            current="reason-codes"
            subtitle="Why stock left or came back. Each code can override the GL account and force an attachment."
            actions={
                <Button size="sm" onClick={() => setEditing('new')}>
                    New reason code
                </Button>
            }
        >
            <ErrorNotice fields={['reason_code']} />
            <div className="flex flex-wrap items-center gap-2">
                <Label htmlFor="reason-search" className="sr-only">
                    Search code or name
                </Label>
                <Input
                    id="reason-search"
                    type="search"
                    placeholder="Search code or name…"
                    value={search}
                    onChange={(event) => setSearch(event.target.value)}
                    className="h-10 max-w-sm flex-1"
                />
                <div
                    role="group"
                    aria-label="Filter by status"
                    className="flex flex-wrap gap-1"
                >
                    {filters.map((item) => (
                        <button
                            key={item.key}
                            type="button"
                            aria-pressed={filter === item.key}
                            onClick={() => setFilter(item.key)}
                            className={cn(
                                'h-8 rounded-full border px-3 text-sm',
                                filter === item.key
                                    ? 'border-primary bg-primary text-primary-foreground'
                                    : 'border-border hover:bg-muted',
                            )}
                        >
                            {item.label}{' '}
                            <span className="tabular-nums opacity-70">
                                {
                                    reasonCodes.filter((row) =>
                                        inFilter(row, item.key),
                                    ).length
                                }
                            </span>
                        </button>
                    ))}
                </div>
            </div>

            <div className="rounded-md border border-border">
                <Table aria-label="Reason codes">
                    <TableHeader className={tableHead}>
                        <TableRow>
                            <TableHead scope="col">Code</TableHead>
                            <TableHead scope="col">Name</TableHead>
                            <TableHead scope="col">Used on</TableHead>
                            <TableHead scope="col">GL account</TableHead>
                            <TableHead scope="col">Needs approval</TableHead>
                            <TableHead scope="col">
                                Attachment required
                            </TableHead>
                            <TableHead scope="col">Status</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {rows.map((row) => (
                            <TableRow
                                key={row.id}
                                data-state={
                                    editing !== 'new' && editing?.id === row.id
                                        ? 'selected'
                                        : undefined
                                }
                            >
                                <TableCell className={codeCell}>
                                    {row.code}
                                </TableCell>
                                <TableCell>
                                    <button
                                        type="button"
                                        className="text-left font-medium hover:underline"
                                        onClick={() => setEditing(row)}
                                    >
                                        {row.name}
                                    </button>
                                </TableCell>
                                <TableCell>{row.affects_label}</TableCell>
                                <TableCell className={codeCell}>
                                    {row.gl_account ?? '—'}
                                </TableCell>
                                <TableCell>
                                    {row.requires_approval ? 'Yes' : 'No'}
                                </TableCell>
                                <TableCell>
                                    {row.required_attachments.length > 0
                                        ? row.required_attachments.join(', ')
                                        : '–'}
                                </TableCell>
                                <TableCell>
                                    {row.is_system ? (
                                        <StatusBadge tone="info">
                                            System
                                        </StatusBadge>
                                    ) : row.status === 'active' ? (
                                        <StatusBadge tone="success">
                                            Active
                                        </StatusBadge>
                                    ) : (
                                        <StatusBadge tone="muted">
                                            Inactive
                                        </StatusBadge>
                                    )}
                                </TableCell>
                            </TableRow>
                        ))}
                        {rows.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={7}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    No reason codes match.
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>
            <p className="text-xs text-muted-foreground">
                Reason codes are required on adjustments, scrap and returns. A
                code in use can be deactivated but not deleted. System codes
                cannot be edited.
            </p>

            {editing !== null && (
                <ReasonCodeForm
                    key={editing === 'new' ? 'new' : editing.id}
                    reason={editing === 'new' ? undefined : editing}
                    affectsOptions={affectsOptions}
                    glAccounts={glAccounts}
                    onDone={() => setEditing(null)}
                />
            )}
        </SetupShell>
    );
}

function ReasonCodeForm({
    reason,
    affectsOptions,
    glAccounts,
    onDone,
}: {
    reason?: ReasonCodeRow;
    affectsOptions: { value: string; label: string }[];
    glAccounts: ChartOption[];
    onDone: () => void;
}) {
    const readOnly = reason?.is_system ?? false;
    const statusOnly = !readOnly && (reason?.in_use ?? false);
    const form = useForm({
        code: reason?.code ?? '',
        name: reason?.name ?? '',
        affects: reason?.affects ?? affectsOptions[0]?.value ?? '',
        gl_account: reason?.gl_account ?? '',
        requires_approval: reason?.requires_approval ?? false,
        attachments: (reason?.required_attachments ?? []).join(', '),
        status: reason?.status ?? 'active',
    });
    const errors = form.errors as Record<string, string | undefined>;
    const locked = readOnly || statusOnly;

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform(({ attachments, ...data }) => ({
            ...data,
            required_attachments: attachments
                .split(',')
                .map((label) => label.trim())
                .filter((label) => label !== ''),
        }));
        form.submit(reason ? update(reason.id) : store(), {
            preserveScroll: true,
            onSuccess: onDone,
        });
    }

    return (
        <Card
            title={
                reason ? reason.code + ' · ' + reason.name : 'New reason code'
            }
            labelledBy="reason-form"
            description={
                readOnly
                    ? 'System code: it cannot be edited.'
                    : statusOnly
                      ? 'Used on stock documents: it can only be deactivated.'
                      : undefined
            }
        >
            <form onSubmit={submit} noValidate className="grid gap-4">
                <div className="grid grid-cols-[repeat(auto-fit,minmax(180px,1fr))] gap-4">
                    <TextInput
                        id="reason-code"
                        label="Code"
                        value={form.data.code}
                        disabled={locked}
                        error={errors.code}
                        onChange={(value) =>
                            form.setData('code', value.toUpperCase())
                        }
                    />
                    <TextInput
                        id="reason-name"
                        label="Name"
                        value={form.data.name}
                        disabled={locked}
                        error={errors.name}
                        onChange={(value) => form.setData('name', value)}
                    />
                    <div className="grid content-start gap-1.5">
                        <Label htmlFor="reason-affects">Used on</Label>
                        <SelectBox
                            id="reason-affects"
                            value={form.data.affects}
                            disabled={locked}
                            onChange={(value) => form.setData('affects', value)}
                            options={affectsOptions}
                            invalid={Boolean(errors.affects)}
                            className="h-10"
                        />
                        <FieldError message={errors.affects} />
                    </div>
                    <div className="grid content-start gap-1.5">
                        <Label htmlFor="reason-gl">GL account override</Label>
                        <AccountPicker
                            id="reason-gl"
                            value={form.data.gl_account}
                            options={glAccounts}
                            disabled={locked}
                            invalid={Boolean(errors.gl_account)}
                            noneLabel="None (adjustment or loss account)"
                            onChange={(value) =>
                                form.setData('gl_account', value)
                            }
                        />
                        <FieldError message={errors.gl_account} />
                    </div>
                    <TextInput
                        id="reason-attachments"
                        label="Required attachments (comma separated)"
                        value={form.data.attachments}
                        disabled={locked}
                        error={
                            errors.required_attachments ??
                            errors['required_attachments.0']
                        }
                        onChange={(value) => form.setData('attachments', value)}
                    />
                    {reason && (
                        <div className="grid content-start gap-1.5">
                            <Label htmlFor="reason-status">Status</Label>
                            <SelectBox
                                id="reason-status"
                                value={form.data.status}
                                disabled={readOnly}
                                onChange={(value) =>
                                    form.setData('status', value)
                                }
                                options={[
                                    { value: 'active', label: 'Active' },
                                    { value: 'archived', label: 'Inactive' },
                                ]}
                                invalid={Boolean(errors.status)}
                                className="h-10"
                            />
                            <FieldError message={errors.status} />
                        </div>
                    )}
                </div>
                <CheckboxField
                    id="reason-approval"
                    label="Needs approval"
                    checked={form.data.requires_approval}
                    disabled={locked}
                    onChange={(checked) =>
                        form.setData('requires_approval', checked)
                    }
                />
                <div className="flex justify-end gap-2">
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={onDone}
                    >
                        {readOnly ? 'Close' : 'Cancel'}
                    </Button>
                    {!readOnly && (
                        <Button
                            type="submit"
                            size="sm"
                            disabled={form.processing}
                        >
                            {form.processing ? 'Saving…' : 'Save'}
                        </Button>
                    )}
                </div>
            </form>
        </Card>
    );
}

function TextInput({
    id,
    label,
    value,
    onChange,
    error,
    disabled,
}: {
    id: string;
    label: string;
    value: string;
    onChange: (value: string) => void;
    error?: string;
    disabled?: boolean;
}) {
    return (
        <div className="grid content-start gap-1.5">
            <Label htmlFor={id}>{label}</Label>
            <Input
                id={id}
                value={value}
                disabled={disabled}
                aria-invalid={Boolean(error)}
                aria-describedby={error ? id + '-error' : undefined}
                onChange={(event) => onChange(event.target.value)}
                className={fieldStyle}
            />
            <FieldError id={id + '-error'} message={error} />
        </div>
    );
}
