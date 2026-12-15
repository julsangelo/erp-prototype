import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Card, tableHead } from '@/components/inventory/settings-nav';
import { PageHeader, SelectBox } from '@/components/inventory/shared';
import { Button } from '@/components/ui/button';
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
import { dismissReview, update } from '@/routes/accounting/mapping';
import { edit as accountingSettings } from '@/routes/accounting/settings';

type Account = {
    id: number;
    code: string;
    name: string;
    type: string;
    status: string;
};

type Role = {
    key: string;
    label: string;
    module: string;
    accepts: string;
    types: string[];
    merged_from: string | null;
    scopes: string[];
    account: Account | null;
    overrides: number;
};

type Category = {
    id: number;
    name: string;
    code: string;
    depth: number;
    overrides: Record<string, Account>;
};

type ReasonRow = {
    id: number;
    code: string;
    name: string;
    role: string;
    account: Account | null;
};

type WarehouseRow = {
    id: number;
    code: string;
    name: string;
    account: Account | null;
};

type ReviewItem = { key: string; role: string; scope: string; message: string };

type Scope = 'company' | 'item_category' | 'reason_code' | 'warehouse';

const NONE = 'none';

const keyOf = (role: string, scope: Scope, scopeId: number) =>
    role + '|' + scope + '|' + scopeId;

export default function AccountMapping({
    roles,
    accounts,
    categoryRoles,
    categories,
    reasonCodes,
    perWarehouse,
    warehouses,
    reviewItems,
    can,
}: {
    roles: Role[];
    accounts: Account[];
    categoryRoles: { key: string; label: string }[];
    categories: Category[];
    reasonCodes: ReasonRow[];
    perWarehouse: boolean;
    warehouses: WarehouseRow[];
    reviewItems: ReviewItem[];
    can: { manage: boolean };
}) {
    const { props } = usePage();
    const errors = (props.errors ?? {}) as Record<string, string>;
    const initial: Record<string, string> = {};

    for (const role of roles) {
        initial[keyOf(role.key, 'company', 0)] = role.account
            ? String(role.account.id)
            : '';
    }

    for (const category of categories) {
        for (const role of categoryRoles) {
            const account = category.overrides[role.key];
            initial[keyOf(role.key, 'item_category', category.id)] = account
                ? String(account.id)
                : '';
        }
    }

    for (const reason of reasonCodes) {
        initial[keyOf(reason.role, 'reason_code', reason.id)] = reason.account
            ? String(reason.account.id)
            : '';
    }

    for (const warehouse of warehouses) {
        initial[keyOf('inventory', 'warehouse', warehouse.id)] =
            warehouse.account ? String(warehouse.account.id) : '';
    }

    const [values, setValues] = useState(initial);
    const [sent, setSent] = useState<string[]>([]);
    const [processing, setProcessing] = useState(false);
    const [editingDefaults, setEditingDefaults] = useState(false);
    const typesOf = Object.fromEntries(
        roles.map((role) => [role.key, role.types]),
    );
    const changed = Object.keys(values).filter(
        (key) => values[key] !== initial[key],
    );
    const errorFor = (key: string) => {
        const index = sent.indexOf(key);

        return index === -1
            ? undefined
            : errors['mappings.' + index + '.gl_account_id'];
    };
    const messages = Object.values(errors);

    function save() {
        const keys = changed;
        setSent(keys);
        router.put(
            update(),
            {
                mappings: keys.map((key) => {
                    const [role, scope, scopeId] = key.split('|');

                    return {
                        role,
                        scope_type: scope,
                        scope_id: Number(scopeId),
                        gl_account_id:
                            values[key] === '' ? null : Number(values[key]),
                    };
                }),
            },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onSuccess: () => setSent([]),
            },
        );
    }

    const picker = (
        key: string,
        role: string,
        noneLabel: string,
        editable = true,
    ) => {
        const types = typesOf[role] ?? [];
        const value = values[key] ?? '';
        const options = accounts.filter((account) =>
            types.includes(account.type),
        );
        const error = errorFor(key);

        if (!can.manage || !editable) {
            const account = accounts.find((row) => String(row.id) === value);

            return account ? (
                <span>
                    <span className="font-mono text-xs">{account.code}</span>{' '}
                    {account.name}
                </span>
            ) : (
                <span className="text-muted-foreground">{noneLabel}</span>
            );
        }

        return (
            <div className="grid gap-1">
                <SelectBox
                    label={role + ' account'}
                    size="sm"
                    className={cn(
                        'h-8 min-w-48 text-xs',
                        value !== initial[key] && 'border-primary',
                    )}
                    value={value === '' ? NONE : value}
                    invalid={Boolean(error)}
                    onChange={(next) =>
                        setValues((current) => ({
                            ...current,
                            [key]: next === NONE ? '' : next,
                        }))
                    }
                    options={[
                        { value: NONE, label: noneLabel },
                        ...options.map((account) => ({
                            value: String(account.id),
                            label:
                                account.code +
                                ' · ' +
                                account.name +
                                (account.status === 'needs_review'
                                    ? ' (needs review)'
                                    : ''),
                        })),
                    ]}
                />
                {error && (
                    <p role="alert" className="text-xs text-destructive">
                        {error}
                    </p>
                )}
            </div>
        );
    };

    return (
        <AppLayout
            title="Account mapping"
            breadcrumbs={[
                { label: 'Accounting' },
                { label: 'Account mapping' },
            ]}
        >
            <PageHeader
                title="Account mapping"
                subtitle="Which account each system role posts to, with overrides per category, reason code or warehouse."
                actions={
                    can.manage && (
                        <Button
                            size="sm"
                            disabled={processing || changed.length === 0}
                            onClick={save}
                        >
                            {processing
                                ? 'Saving…'
                                : changed.length > 0
                                  ? 'Save mapping (' + changed.length + ')'
                                  : 'Save mapping'}
                        </Button>
                    )
                }
            />
            <p className="text-sm text-muted-foreground">
                Resolution order: <b>reason code</b> (adjustment, loss) →{' '}
                <b>item category</b> → parent categories → <b>warehouse</b>{' '}
                (toggle) → <b>company default</b>. A role with no account blocks
                posting.
            </p>
            {messages.length > 0 && (
                <ul
                    role="alert"
                    className="grid gap-1 rounded-md border border-destructive/40 bg-destructive/5 p-3 text-sm text-destructive"
                >
                    {[...new Set(messages)].map((message) => (
                        <li key={message}>{message}</li>
                    ))}
                </ul>
            )}

            {reviewItems.length > 0 && (
                <section
                    aria-labelledby="legacy-review"
                    className="grid gap-2 rounded-md border border-amber-300 bg-amber-50 p-4 text-sm dark:border-amber-500/40 dark:bg-amber-500/10"
                >
                    <h2 id="legacy-review" className="font-semibold">
                        Needs review · {reviewItems.length}{' '}
                        {reviewItems.length === 1
                            ? 'old account'
                            : 'old accounts'}
                    </h2>
                    <p className="text-muted-foreground">
                        These values from before the chart of accounts could not
                        be used. Until they are mapped, postings use the parent
                        category or the company default.
                    </p>
                    <ul className="grid gap-1.5">
                        {reviewItems.map((item) => (
                            <li
                                key={item.key}
                                className="flex flex-wrap items-start justify-between gap-2"
                            >
                                <span>{item.message}</span>
                                {can.manage && (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        className="h-7"
                                        onClick={() =>
                                            router.post(
                                                dismissReview(),
                                                { key: item.key },
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        Keep current mapping
                                    </Button>
                                )}
                            </li>
                        ))}
                    </ul>
                </section>
            )}

            <Card
                title="System roles · company defaults"
                labelledBy="company-roles"
                actions={
                    can.manage && (
                        <Button
                            size="sm"
                            variant="outline"
                            aria-pressed={editingDefaults}
                            onClick={() => setEditingDefaults((on) => !on)}
                        >
                            {editingDefaults ? 'Done editing' : 'Edit defaults'}
                        </Button>
                    )
                }
                description="Each role accepts accounts of its type only. Merged roles: ppv (was in 3 places), accrued_landed_cost (was freight and accrued_import)."
            >
                <div className="rounded-md border border-border">
                    <Table aria-labelledby="company-roles">
                        <TableHeader className={tableHead}>
                            <TableRow>
                                <TableHead scope="col">Module</TableHead>
                                <TableHead scope="col">Role</TableHead>
                                <TableHead scope="col">Account</TableHead>
                                <TableHead scope="col">Accepts</TableHead>
                                <TableHead scope="col">Overrides</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {roles.map((role) => (
                                <TableRow key={role.key}>
                                    <TableCell>{role.module}</TableCell>
                                    <TableCell>
                                        <span className="grid">
                                            <span className="font-mono text-xs">
                                                {role.key}
                                            </span>
                                            <span className="text-xs text-muted-foreground">
                                                {role.label}
                                                {role.merged_from
                                                    ? ' · ' + role.merged_from
                                                    : ''}
                                            </span>
                                        </span>
                                    </TableCell>
                                    <TableCell>
                                        {picker(
                                            keyOf(role.key, 'company', 0),
                                            role.key,
                                            'No account (posting blocked)',
                                            editingDefaults ||
                                                values[
                                                    keyOf(
                                                        role.key,
                                                        'company',
                                                        0,
                                                    )
                                                ] !==
                                                    initial[
                                                        keyOf(
                                                            role.key,
                                                            'company',
                                                            0,
                                                        )
                                                    ] ||
                                                Boolean(
                                                    errorFor(
                                                        keyOf(
                                                            role.key,
                                                            'company',
                                                            0,
                                                        ),
                                                    ),
                                                ),
                                        )}
                                    </TableCell>
                                    <TableCell className="text-xs">
                                        {role.accepts}
                                    </TableCell>
                                    <TableCell className="text-xs text-muted-foreground">
                                        {role.overrides > 0
                                            ? role.overrides +
                                              (role.overrides === 1
                                                  ? ' override'
                                                  : ' overrides')
                                            : role.scopes.length > 1
                                              ? '—'
                                              : 'Company only'}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </Card>

            <Card
                title="Overrides by item category"
                labelledBy="category-overrides"
                description="Also shown on the item category Accounts tab. Children inherit from their parent."
            >
                {categories.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No overrides. Every posting uses the default account for
                        its role.
                    </p>
                ) : (
                    <div className="overflow-x-auto rounded-md border border-border">
                        <Table aria-labelledby="category-overrides">
                            <TableHeader className={tableHead}>
                                <TableRow>
                                    <TableHead scope="col">Category</TableHead>
                                    {categoryRoles.map((role) => (
                                        <TableHead scope="col" key={role.key}>
                                            {role.label}
                                        </TableHead>
                                    ))}
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {categories.map((category) => (
                                    <TableRow key={category.id}>
                                        <TableCell>
                                            <span
                                                style={{
                                                    paddingLeft:
                                                        category.depth * 16,
                                                }}
                                                className="inline-block"
                                            >
                                                {category.name}
                                            </span>
                                        </TableCell>
                                        {categoryRoles.map((role) => (
                                            <TableCell key={role.key}>
                                                {picker(
                                                    keyOf(
                                                        role.key,
                                                        'item_category',
                                                        category.id,
                                                    ),
                                                    role.key,
                                                    category.depth > 0
                                                        ? 'parent'
                                                        : 'inherit',
                                                )}
                                            </TableCell>
                                        ))}
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                )}
            </Card>

            <div className="grid gap-5 lg:grid-cols-2">
                <Card
                    title="Overrides by reason code"
                    labelledBy="reason-overrides"
                    description="Also shown as the GL account on each reason code. Scrap codes override loss; the others override adjustment."
                >
                    {reasonCodes.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No active reason codes.
                        </p>
                    ) : (
                        <div className="rounded-md border border-border">
                            <Table aria-labelledby="reason-overrides">
                                <TableHeader className={tableHead}>
                                    <TableRow>
                                        <TableHead scope="col">
                                            Reason code
                                        </TableHead>
                                        <TableHead scope="col">Role</TableHead>
                                        <TableHead scope="col">
                                            Account
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {reasonCodes.map((reason) => (
                                        <TableRow key={reason.id}>
                                            <TableCell>
                                                <span className="font-mono text-xs">
                                                    {reason.code}
                                                </span>{' '}
                                                {reason.name}
                                            </TableCell>
                                            <TableCell className="font-mono text-xs">
                                                {reason.role}
                                            </TableCell>
                                            <TableCell>
                                                {picker(
                                                    keyOf(
                                                        reason.role,
                                                        'reason_code',
                                                        reason.id,
                                                    ),
                                                    reason.role,
                                                    'Default ' +
                                                        reason.role +
                                                        ' account',
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                </Card>

                <div className="grid content-start gap-5">
                    <Card
                        title="Overrides by warehouse"
                        labelledBy="warehouse-overrides"
                        description="One inventory account per warehouse or branch. Off for Manufacturing; optional for Retail and Distribution."
                    >
                        {!perWarehouse ? (
                            <p className="text-sm text-muted-foreground">
                                Shown only when <b>Accounts per warehouse</b> is
                                on in{' '}
                                <Link
                                    href={accountingSettings().url}
                                    className="underline underline-offset-4"
                                >
                                    Accounting settings
                                </Link>
                                .
                            </p>
                        ) : warehouses.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                No overrides. Every posting uses the default
                                account for its role.
                            </p>
                        ) : (
                            <div className="rounded-md border border-border">
                                <Table aria-labelledby="warehouse-overrides">
                                    <TableHeader className={tableHead}>
                                        <TableRow>
                                            <TableHead scope="col">
                                                Warehouse
                                            </TableHead>
                                            <TableHead scope="col">
                                                Inventory account
                                            </TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {warehouses.map((warehouse) => (
                                            <TableRow key={warehouse.id}>
                                                <TableCell>
                                                    <span className="font-mono text-xs">
                                                        {warehouse.code}
                                                    </span>{' '}
                                                    {warehouse.name}
                                                </TableCell>
                                                <TableCell>
                                                    {picker(
                                                        keyOf(
                                                            'inventory',
                                                            'warehouse',
                                                            warehouse.id,
                                                        ),
                                                        'inventory',
                                                        'inherit',
                                                    )}
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            </div>
                        )}
                    </Card>

                    <Card title="Rules" labelledBy="mapping-rules">
                        <ul className="grid list-disc gap-1 pl-5 text-sm text-muted-foreground">
                            <li>
                                Saving refuses a wrong type: “ap needs a
                                postable Liability account.”
                            </li>
                            <li>
                                Header and archived accounts cannot be mapped.
                            </li>
                            <li>
                                A change applies to postings from now on. Posted
                                lines never change.
                            </li>
                            <li>Every change is in the Activity log.</li>
                        </ul>
                    </Card>
                </div>
            </div>
        </AppLayout>
    );
}
