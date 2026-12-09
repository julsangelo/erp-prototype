import { Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { SubmitEvent } from 'react';
import { Card } from '@/components/inventory/settings-nav';
import {
    FieldError,
    fieldStyle,
    SelectBox,
} from '@/components/inventory/shared';
import StatusBadge from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { index as chartOfAccounts } from '@/routes/accounting/accounts';
import { store, update } from '@/routes/accounting/bank-accounts';

export type BankAccountRow = {
    id: number;
    code: string;
    name: string;
    bank_name: string;
    account_number: string;
    masked_number: string;
    currency: string;
    gl_account_id: number;
    gl_account: string;
    next_check_no: number | null;
    status: 'active' | 'archived';
    status_label: string;
    is_default: boolean;
};

type GlOption = { id: number; code: string; name: string };

const NONE = '__none';

function BankForm({
    bank,
    glOptions,
    onDone,
}: {
    bank: BankAccountRow | null;
    glOptions: GlOption[];
    onDone: () => void;
}) {
    const form = useForm({
        code: bank?.code ?? '',
        name: bank?.name ?? '',
        bank_name: bank?.bank_name ?? '',
        account_number: bank?.account_number ?? '',
        currency: bank?.currency ?? 'PHP',
        gl_account_id: bank ? String(bank.gl_account_id) : '',
        next_check_no: bank?.next_check_no ? String(bank.next_check_no) : '',
        status: bank?.status ?? 'active',
        is_default: bank?.is_default ?? false,
    });
    const errors = form.errors as Record<string, string | undefined>;
    const prefix = bank ? 'bank-' + bank.id : 'bank-new';

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: onDone };

        if (bank) {
            form.submit(update(bank.id), options);
        } else {
            form.submit(store(), options);
        }
    }

    const text = (
        field:
            | 'code'
            | 'name'
            | 'bank_name'
            | 'account_number'
            | 'currency'
            | 'next_check_no',
        label: string,
        extra: { inputMode?: 'numeric'; maxLength?: number } = {},
    ) => (
        <div className="grid content-start gap-1.5">
            <Label htmlFor={prefix + '-' + field}>{label}</Label>
            <Input
                id={prefix + '-' + field}
                value={form.data[field]}
                aria-invalid={Boolean(errors[field])}
                className={fieldStyle}
                onChange={(event) => form.setData(field, event.target.value)}
                {...extra}
            />
            <FieldError message={errors[field]} />
        </div>
    );

    return (
        <form
            onSubmit={submit}
            noValidate
            aria-label={
                bank ? 'Edit bank account ' + bank.code : 'Add bank account'
            }
            className="grid gap-4 rounded-md border border-border bg-muted/20 p-4"
        >
            <div className="grid grid-cols-[repeat(auto-fit,minmax(180px,1fr))] gap-4">
                {text('code', 'Code', { maxLength: 20 })}
                {text('bank_name', 'Bank', { maxLength: 120 })}
                {text('name', 'Account name', { maxLength: 120 })}
                {text('account_number', 'Account number', { maxLength: 40 })}
                {text('currency', 'Currency', { maxLength: 3 })}
                <div className="grid content-start gap-1.5">
                    <Label htmlFor={prefix + '-gl'}>GL account</Label>
                    <SelectBox
                        id={prefix + '-gl'}
                        value={form.data.gl_account_id || NONE}
                        onChange={(value) =>
                            form.setData(
                                'gl_account_id',
                                value === NONE ? '' : value,
                            )
                        }
                        invalid={Boolean(errors.gl_account_id)}
                        className="h-10"
                        options={[
                            {
                                value: NONE,
                                label: 'Choose a Cash in bank sub-account',
                            },
                            ...glOptions.map((option) => ({
                                value: String(option.id),
                                label: option.code + ' · ' + option.name,
                            })),
                        ]}
                    />
                    <FieldError message={errors.gl_account_id} />
                </div>
                {text('next_check_no', 'Next check no.', {
                    inputMode: 'numeric',
                })}
                <div className="grid content-start gap-1.5">
                    <Label htmlFor={prefix + '-status'}>Status</Label>
                    <SelectBox
                        id={prefix + '-status'}
                        value={form.data.status}
                        onChange={(value) =>
                            form.setData(
                                'status',
                                value as 'active' | 'archived',
                            )
                        }
                        invalid={Boolean(errors.status)}
                        className="h-10"
                        options={[
                            { value: 'active', label: 'Active' },
                            { value: 'archived', label: 'Archived' },
                        ]}
                    />
                    <FieldError message={errors.status} />
                </div>
            </div>
            {glOptions.length === 0 && (
                <p className="text-sm text-muted-foreground">
                    There is no sub-account under 1010 Cash in bank yet. Add one
                    (e.g. 1011) in the{' '}
                    <Link
                        href={chartOfAccounts().url}
                        className="underline underline-offset-4"
                    >
                        chart of accounts
                    </Link>{' '}
                    first.
                </p>
            )}
            <div className="flex flex-wrap items-center justify-between gap-3">
                <label
                    className="flex items-center gap-2 text-sm"
                    htmlFor={prefix + '-default'}
                >
                    <Switch
                        id={prefix + '-default'}
                        checked={form.data.is_default}
                        onCheckedChange={(checked) =>
                            form.setData('is_default', checked)
                        }
                    />
                    Default bank account
                </label>
                <div className="flex gap-2">
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={onDone}
                    >
                        Cancel
                    </Button>
                    <Button type="submit" size="sm" disabled={form.processing}>
                        {form.processing
                            ? 'Saving…'
                            : bank
                              ? 'Save bank account'
                              : 'Add bank account'}
                    </Button>
                </div>
            </div>
        </form>
    );
}

export default function BankAccountsSection({
    banks,
    glOptions,
}: {
    banks: BankAccountRow[];
    glOptions: GlOption[];
}) {
    const [editing, setEditing] = useState<number | 'new' | null>(null);
    const current =
        typeof editing === 'number'
            ? (banks.find((bank) => bank.id === editing) ?? null)
            : null;

    return (
        <Card
            title="Bank accounts"
            labelledBy="bank-accounts"
            description="Each bank account posts to its own Cash in bank sub-account."
            actions={
                editing === null && (
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => setEditing('new')}
                    >
                        Add bank account
                    </Button>
                )
            }
        >
            <Table>
                <TableHeader className="bg-muted/60">
                    <TableRow>
                        <TableHead scope="col">Code</TableHead>
                        <TableHead scope="col">Bank</TableHead>
                        <TableHead scope="col">Account</TableHead>
                        <TableHead scope="col">GL account</TableHead>
                        <TableHead scope="col">Next check no.</TableHead>
                        <TableHead scope="col">Default</TableHead>
                        <TableHead scope="col">Status</TableHead>
                        <TableHead scope="col">
                            <span className="sr-only">Actions</span>
                        </TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {banks.map((bank) => (
                        <TableRow key={bank.id}>
                            <TableCell className="font-mono text-xs">
                                {bank.code}
                            </TableCell>
                            <TableCell>{bank.bank_name}</TableCell>
                            <TableCell>
                                {bank.name} {bank.masked_number}
                            </TableCell>
                            <TableCell className="font-mono text-xs">
                                {bank.gl_account}
                            </TableCell>
                            <TableCell className="font-mono text-xs">
                                {bank.next_check_no ?? '—'}
                            </TableCell>
                            <TableCell>
                                {bank.is_default ? 'Default' : ''}
                            </TableCell>
                            <TableCell>
                                <StatusBadge
                                    tone={
                                        bank.status === 'active'
                                            ? 'success'
                                            : 'draft'
                                    }
                                >
                                    {bank.status_label}
                                </StatusBadge>
                            </TableCell>
                            <TableCell className="text-right">
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    aria-label={
                                        'Edit bank account ' + bank.code
                                    }
                                    onClick={() => setEditing(bank.id)}
                                >
                                    Edit
                                </Button>
                            </TableCell>
                        </TableRow>
                    ))}
                    {banks.length === 0 && (
                        <TableRow>
                            <TableCell
                                colSpan={8}
                                className="py-6 text-center text-muted-foreground"
                            >
                                No bank accounts yet.
                            </TableCell>
                        </TableRow>
                    )}
                </TableBody>
            </Table>
            {editing !== null && (
                <BankForm
                    key={String(editing)}
                    bank={current}
                    glOptions={glOptions}
                    onDone={() => setEditing(null)}
                />
            )}
        </Card>
    );
}
