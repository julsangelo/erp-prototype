import { router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { SubmitEvent } from 'react';
import {
    Card,
    CheckboxField,
    codeCell,
    tableHead,
} from '@/components/inventory/settings-nav';
import {
    ConfirmButton,
    FieldError,
    fieldStyle,
    Kpi,
    PageHeader,
    SelectBox,
    TabBar,
} from '@/components/inventory/shared';
import StatusBadge from '@/components/status-badge';
import type { StatusTone } from '@/components/status-badge';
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
import { cn } from '@/lib/utils';
import {
    archive,
    loadDefault,
    review,
    store,
    update,
} from '@/routes/accounting/accounts';
import { index as accountMapping } from '@/routes/accounting/mapping';

type AccountStatus = 'active' | 'needs_review' | 'archived';

type AccountRow = {
    id: number;
    code: string;
    name: string;
    type: string;
    type_label: string;
    normal: string;
    normal_balance: string;
    parent_id: number | null;
    depth: number;
    is_header: boolean;
    is_control: boolean;
    status: AccountStatus;
    status_label: string;
    roles: string[];
    code_locked: boolean;
    prefix_warning: boolean;
};

type ReviewRow = {
    id: number;
    code: string;
    name: string;
    type: string;
    lines: number;
};

type RoleRow = { key: string; note: string | null; code: string | null };

type TypeOption = { value: string; label: string; plural: string };

type StatusFilter = 'current' | 'needs_review' | 'archived';

const ALL = 'all';

function statusBadge(row: AccountRow): { tone: StatusTone; label: string } {
    if (row.status === 'needs_review') {
        return { tone: 'warning', label: 'Needs review' };
    }

    if (row.status === 'archived') {
        return { tone: 'muted', label: 'Archived' };
    }

    if (row.is_header) {
        return { tone: 'draft', label: 'Header' };
    }

    return row.is_control
        ? { tone: 'info', label: 'Control' }
        : { tone: 'success', label: 'Active' };
}

export default function ChartOfAccounts({
    accounts,
    stats,
    review: reviewRows,
    roles,
    profile,
    seeded,
    types,
    can,
}: {
    accounts: AccountRow[];
    stats: {
        accounts: number;
        postable: number;
        headers: number;
        needs_review: number;
        unmapped_roles: number;
    };
    review: ReviewRow[];
    roles: RoleRow[];
    profile: { value: string; label: string };
    seeded: { profile: string | null; at: string | null };
    types: TypeOption[];
    can: { manage: boolean; load: boolean };
}) {
    const { props } = usePage();
    const pageErrors = (props.errors ?? {}) as Record<string, string>;
    const [type, setType] = useState<string>(ALL);
    const [status, setStatus] = useState<StatusFilter>('current');
    const [search, setSearch] = useState('');
    const [editing, setEditing] = useState<AccountRow | 'new' | null>(null);
    const term = search.trim().toLowerCase();
    const inStatus = (row: AccountRow) =>
        status === 'current' ? row.status === 'active' : row.status === status;
    const rows = accounts.filter(
        (row) =>
            inStatus(row) &&
            (type === ALL || row.type === type) &&
            (term === '' ||
                row.code.includes(term) ||
                row.name.toLowerCase().includes(term)),
    );
    const countFor = (key: string) =>
        accounts.filter(
            (row) => inStatus(row) && (key === ALL || row.type === key),
        ).length;
    const loadLabel =
        seeded.profile === null
            ? 'Load default chart for ' + profile.label
            : 'Add missing accounts for ' + profile.label;
    const load = () =>
        router.post(
            loadDefault(),
            { profile: profile.value },
            { preserveScroll: true },
        );

    return (
        <AppLayout
            title="Chart of accounts"
            breadcrumbs={[
                { label: 'Accounting' },
                { label: 'Chart of accounts' },
            ]}
        >
            <PageHeader
                title="Chart of accounts"
                subtitle="Accounts, types and the roles the system posts to."
                actions={
                    <>
                        {can.load && (
                            <Button size="sm" variant="outline" onClick={load}>
                                {loadLabel}
                            </Button>
                        )}
                        {can.manage && (
                            <Button size="sm" onClick={() => setEditing('new')}>
                                Add account
                            </Button>
                        )}
                    </>
                }
            />

            <div className="grid gap-3 sm:grid-cols-3">
                <Kpi
                    label="Accounts"
                    value={stats.accounts}
                    note={
                        stats.postable +
                        ' postable · ' +
                        stats.headers +
                        ' headers'
                    }
                />
                <Kpi
                    label="Needs review"
                    value={stats.needs_review}
                    tone={stats.needs_review > 0 ? 'danger' : undefined}
                    note={
                        stats.needs_review > 0
                            ? 'code found in old journals'
                            : 'all codes reviewed'
                    }
                />
                <Kpi
                    label="Roles without an account"
                    value={stats.unmapped_roles}
                    tone={stats.unmapped_roles > 0 ? 'danger' : undefined}
                    note={
                        stats.unmapped_roles > 0
                            ? 'posting to these roles is blocked'
                            : 'posting is never blocked'
                    }
                />
            </div>

            <p className="text-sm text-muted-foreground">
                {seeded.profile ? (
                    <>
                        Seeded from the <b>{seeded.profile}</b> profile
                        {seeded.at ? ' on ' + seeded.at : ''}, plus every code
                        found in old journals.{' '}
                    </>
                ) : (
                    <>
                        Not seeded from a business profile yet; the profile in
                        Purchasing settings is <b>{profile.label}</b>.{' '}
                    </>
                )}
                Codes lock after the first journal line; names can always
                change.
            </p>

            {pageErrors.account && (
                <p role="alert" className="text-sm text-destructive">
                    {pageErrors.account}
                </p>
            )}

            {editing !== null && (
                <AccountForm
                    key={editing === 'new' ? 'new' : editing.id}
                    account={editing === 'new' ? undefined : editing}
                    accounts={accounts}
                    types={types}
                    onDone={() => setEditing(null)}
                />
            )}

            <div className="flex flex-col items-start gap-5 xl:flex-row">
                <div className="grid w-full min-w-0 gap-3">
                    <TabBar<string>
                        label="Account type"
                        value={type}
                        onChange={setType}
                        tabs={[
                            { key: ALL, label: 'All', count: countFor(ALL) },
                            ...types.map((option) => ({
                                key: option.value,
                                label: option.plural,
                                count: countFor(option.value),
                            })),
                        ]}
                    />
                    <div className="flex flex-wrap items-end gap-3">
                        <div className="grid gap-1.5">
                            <Label
                                htmlFor="coa-search"
                                className="text-xs text-muted-foreground"
                            >
                                Code or account name
                            </Label>
                            <Input
                                id="coa-search"
                                type="search"
                                placeholder="Code or account name"
                                value={search}
                                onChange={(event) =>
                                    setSearch(event.target.value)
                                }
                                className="h-9 w-64"
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label
                                htmlFor="coa-status"
                                className="text-xs text-muted-foreground"
                            >
                                Status
                            </Label>
                            <SelectBox
                                id="coa-status"
                                className="h-9 w-48"
                                value={status}
                                onChange={(value) =>
                                    setStatus(value as StatusFilter)
                                }
                                options={[
                                    {
                                        value: 'current',
                                        label: 'Active and headers',
                                    },
                                    ...(stats.needs_review > 0
                                        ? [
                                              {
                                                  value: 'needs_review',
                                                  label: 'Needs review',
                                              },
                                          ]
                                        : []),
                                    { value: 'archived', label: 'Archived' },
                                ]}
                            />
                        </div>
                    </div>
                    <div
                        id={'panel-' + type}
                        role="tabpanel"
                        className="min-w-0 rounded-md border border-border"
                    >
                        <Table aria-label="Accounts">
                            <TableHeader className={tableHead}>
                                <TableRow>
                                    <TableHead scope="col">Code</TableHead>
                                    <TableHead scope="col">Account</TableHead>
                                    <TableHead scope="col">Type</TableHead>
                                    <TableHead scope="col">Normal</TableHead>
                                    <TableHead scope="col">Role</TableHead>
                                    <TableHead scope="col">Status</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {rows.map((row) => {
                                    const badge = statusBadge(row);

                                    return (
                                        <TableRow
                                            key={row.id}
                                            data-state={
                                                editing !== 'new' &&
                                                editing?.id === row.id
                                                    ? 'selected'
                                                    : undefined
                                            }
                                        >
                                            <TableCell className={codeCell}>
                                                {row.code}
                                                {row.prefix_warning && (
                                                    <span
                                                        className="ml-1 text-amber-700 dark:text-amber-300"
                                                        title="The code does not start with its parent's code."
                                                    >
                                                        ⚠
                                                    </span>
                                                )}
                                            </TableCell>
                                            <TableCell>
                                                <span
                                                    style={{
                                                        paddingLeft:
                                                            row.depth * 16,
                                                    }}
                                                    className={cn(
                                                        'inline-block',
                                                        row.is_header &&
                                                            'font-semibold',
                                                    )}
                                                >
                                                    {can.manage ? (
                                                        <button
                                                            type="button"
                                                            className="text-left hover:underline"
                                                            onClick={() =>
                                                                setEditing(row)
                                                            }
                                                        >
                                                            {row.name}
                                                        </button>
                                                    ) : (
                                                        row.name
                                                    )}
                                                </span>
                                            </TableCell>
                                            <TableCell>
                                                {row.type_label}
                                            </TableCell>
                                            <TableCell>{row.normal}</TableCell>
                                            <TableCell className="font-mono text-xs">
                                                {row.roles.length > 0
                                                    ? row.roles.join(', ')
                                                    : '—'}
                                            </TableCell>
                                            <TableCell>
                                                <StatusBadge tone={badge.tone}>
                                                    {badge.label}
                                                </StatusBadge>
                                            </TableCell>
                                        </TableRow>
                                    );
                                })}
                                {rows.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={6}
                                            className="py-8 text-center text-muted-foreground"
                                        >
                                            {accounts.length === 0 ? (
                                                <span className="grid justify-items-center gap-2">
                                                    No accounts yet. Seed the
                                                    chart from your business
                                                    profile.
                                                    {can.load && (
                                                        <Button
                                                            size="sm"
                                                            onClick={load}
                                                        >
                                                            Seed chart of
                                                            accounts
                                                        </Button>
                                                    )}
                                                </span>
                                            ) : term !== '' ? (
                                                <>
                                                    No accounts match “
                                                    {search.trim()}”.{' '}
                                                    <button
                                                        type="button"
                                                        className="underline underline-offset-4"
                                                        onClick={() =>
                                                            setSearch('')
                                                        }
                                                    >
                                                        Clear search
                                                    </button>
                                                </>
                                            ) : (
                                                'No accounts in this view.'
                                            )}
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                    </div>
                </div>

                <div className="grid w-full gap-5 xl:w-80 xl:shrink-0">
                    <Card
                        title="Account roles"
                        labelledBy="account-roles"
                        description="System roles the code posts to. Never a hard-coded number."
                        actions={
                            <a
                                href={accountMapping().url}
                                className="text-sm underline underline-offset-4"
                            >
                                Account mapping
                            </a>
                        }
                    >
                        <ul className="grid gap-1.5 text-sm">
                            {roles.map((role) => (
                                <li
                                    key={role.key}
                                    className="flex items-start justify-between gap-2"
                                >
                                    <span className="grid">
                                        <span className="font-mono text-xs">
                                            {role.key}
                                        </span>
                                        {role.note && (
                                            <span className="text-xs text-muted-foreground">
                                                {role.note}
                                            </span>
                                        )}
                                    </span>
                                    <span
                                        className={cn(
                                            'font-mono text-xs',
                                            role.code === null &&
                                                'text-destructive',
                                        )}
                                    >
                                        {role.code ?? 'not mapped'}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </Card>

                    {reviewRows.map((row) => (
                        <ReviewCard
                            key={row.id}
                            row={row}
                            types={types}
                            canManage={can.manage}
                        />
                    ))}
                </div>
            </div>
        </AppLayout>
    );
}

function ReviewCard({
    row,
    types,
    canManage,
}: {
    row: ReviewRow;
    types: TypeOption[];
    canManage: boolean;
}) {
    const form = useForm({ name: row.name, type: row.type });
    const errors = form.errors as Record<string, string | undefined>;

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.submit(review(row.id), { preserveScroll: true });
    }

    return (
        <Card
            title={'Needs review · ' + row.code}
            labelledBy={'review-' + row.id}
            description="Found in old journals or settings. Type guessed from the first digit."
        >
            <dl className="grid grid-cols-[7rem_1fr] gap-1 text-sm">
                <dt className="text-muted-foreground">Lines</dt>
                <dd>{row.lines}</dd>
                <dt className="text-muted-foreground">Posting to GL</dt>
                <dd>Waits until reviewed</dd>
            </dl>
            {canManage && (
                <form onSubmit={submit} noValidate className="grid gap-3">
                    <div className="grid gap-1.5">
                        <Label htmlFor={'review-name-' + row.id}>Name</Label>
                        <Input
                            id={'review-name-' + row.id}
                            value={form.data.name}
                            aria-invalid={Boolean(errors.name)}
                            onChange={(event) =>
                                form.setData('name', event.target.value)
                            }
                            className={fieldStyle}
                        />
                        <FieldError message={errors.name} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor={'review-type-' + row.id}>Type</Label>
                        <SelectBox
                            id={'review-type-' + row.id}
                            value={form.data.type}
                            onChange={(value) => form.setData('type', value)}
                            options={types}
                            invalid={Boolean(errors.type)}
                            className="h-10"
                        />
                        <FieldError message={errors.type ?? errors.account} />
                    </div>
                    <div className="flex justify-end">
                        <Button
                            type="submit"
                            size="sm"
                            disabled={form.processing}
                        >
                            Mark reviewed
                        </Button>
                    </div>
                </form>
            )}
        </Card>
    );
}

function AccountForm({
    account,
    accounts,
    types,
    onDone,
}: {
    account?: AccountRow;
    accounts: AccountRow[];
    types: TypeOption[];
    onDone: () => void;
}) {
    const form = useForm({
        code: account?.code ?? '',
        name: account?.name ?? '',
        type: account?.type ?? types[0]?.value ?? 'asset',
        parent_id: account?.parent_id ? String(account.parent_id) : '',
        is_header: account?.is_header ?? false,
        is_control: account?.is_control ?? false,
    });
    const errors = form.errors as Record<string, string | undefined>;
    const headers = accounts.filter(
        (row) =>
            row.is_header &&
            row.status !== 'archived' &&
            row.id !== account?.id,
    );

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            parent_id: data.parent_id === '' ? null : Number(data.parent_id),
        }));
        form.submit(account ? update(account.id) : store(), {
            preserveScroll: true,
            onSuccess: onDone,
        });
    }

    return (
        <Card
            title={
                account ? account.code + ' · ' + account.name : 'Add account'
            }
            labelledBy="account-form"
            description={
                account?.code_locked
                    ? 'Journal lines already use this code, so it is locked. You can still rename the account.'
                    : 'Digits only, up to 10. A sub-account usually starts with its parent’s code.'
            }
        >
            <form onSubmit={submit} noValidate className="grid gap-4">
                <div className="grid grid-cols-[repeat(auto-fit,minmax(180px,1fr))] gap-4">
                    <div className="grid content-start gap-1.5">
                        <Label htmlFor="account-code">Code</Label>
                        <Input
                            id="account-code"
                            inputMode="numeric"
                            value={form.data.code}
                            disabled={account?.code_locked}
                            aria-invalid={Boolean(errors.code)}
                            onChange={(event) =>
                                form.setData('code', event.target.value.trim())
                            }
                            className={cn('font-mono', fieldStyle)}
                        />
                        <FieldError message={errors.code} />
                    </div>
                    <div className="grid content-start gap-1.5">
                        <Label htmlFor="account-name">Name</Label>
                        <Input
                            id="account-name"
                            value={form.data.name}
                            aria-invalid={Boolean(errors.name)}
                            onChange={(event) =>
                                form.setData('name', event.target.value)
                            }
                            className={fieldStyle}
                        />
                        <FieldError message={errors.name} />
                    </div>
                    <div className="grid content-start gap-1.5">
                        <Label htmlFor="account-type">Type</Label>
                        <SelectBox
                            id="account-type"
                            value={form.data.type}
                            onChange={(value) => form.setData('type', value)}
                            options={types}
                            invalid={Boolean(errors.type)}
                            className="h-10"
                        />
                        <FieldError message={errors.type} />
                    </div>
                    <div className="grid content-start gap-1.5">
                        <Label htmlFor="account-parent">Parent (header)</Label>
                        <SelectBox
                            id="account-parent"
                            value={form.data.parent_id || 'none'}
                            onChange={(value) =>
                                form.setData(
                                    'parent_id',
                                    value === 'none' ? '' : value,
                                )
                            }
                            options={[
                                { value: 'none', label: 'None' },
                                ...headers.map((row) => ({
                                    value: String(row.id),
                                    label: row.code + ' · ' + row.name,
                                })),
                            ]}
                            invalid={Boolean(errors.parent_id)}
                            className="h-10"
                        />
                        <FieldError message={errors.parent_id} />
                    </div>
                </div>
                <div className="flex flex-wrap gap-5">
                    {!account && (
                        <CheckboxField
                            id="account-header"
                            label="Header (groups accounts, cannot be posted to)"
                            checked={form.data.is_header}
                            onChange={(checked) =>
                                form.setData('is_header', checked)
                            }
                        />
                    )}
                    <CheckboxField
                        id="account-control"
                        label="Control account (fed by a subledger)"
                        checked={form.data.is_control}
                        onChange={(checked) =>
                            form.setData('is_control', checked)
                        }
                    />
                </div>
                <div className="flex flex-wrap justify-between gap-2">
                    <div>
                        {account && account.status !== 'archived' && (
                            <ConfirmButton
                                variant="outline"
                                label="Archive"
                                title={'Archive account ' + account.code + '?'}
                                description="Archived accounts cannot be mapped or posted to. Only an account with no pending or posted lines and no mapped role can be archived."
                                onConfirm={() =>
                                    router.post(
                                        archive(account.id),
                                        {},
                                        {
                                            preserveScroll: true,
                                            onSuccess: onDone,
                                        },
                                    )
                                }
                            />
                        )}
                    </div>
                    <div className="flex gap-2">
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={onDone}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            size="sm"
                            disabled={form.processing}
                        >
                            {form.processing ? 'Saving…' : 'Save'}
                        </Button>
                    </div>
                </div>
            </form>
        </Card>
    );
}
