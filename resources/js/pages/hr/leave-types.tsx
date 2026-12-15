import { Form, Link } from '@inertiajs/react';
import { useState } from 'react';
import { PageHeader, PageNav } from '@/components/inventory/shared';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { useCan } from '@/lib/permissions';
import { index as balances } from '@/routes/hr/leave-balances';
import { index, show, store, update } from '@/routes/hr/leave-types';
import type { Paginator } from '@/types/inventory';
import {
    ConfigurationInput,
    ConfigurationSelect,
} from './configuration-fields';

type LeaveType = {
    id: number;
    code: string;
    name: string;
    treatment: 'paid' | 'unpaid';
    is_active: boolean;
};
type Policy = LeaveType & {
    employment_classification_id: number | null;
    minimum_service_days: number | null;
    accrual_frequency: 'none' | 'monthly' | 'annually';
    accrual_units: number | null;
    carryover_month: number | null;
    carryover_limit_units: number | null;
    carryover_expiry_days: number | null;
};
type Classification = { id: number; name: string };

const frequencies = {
    none: 'Manual credits only',
    monthly: 'First day of each month',
    annually: 'January 1 each year',
};
const treatments = { paid: 'Paid', unpaid: 'Unpaid' };
const statuses = { '1': 'Active', '0': 'Inactive' };

export default function LeaveTypes({
    types,
    selected,
    policyStartsOn,
    classifications,
}: {
    types: Paginator<LeaveType>;
    selected: Policy | null;
    policyStartsOn: string | null;
    classifications: Classification[];
}) {
    const [adding, setAdding] = useState(false);
    const canManage = useCan()('hr.leave.manage');
    const policy = adding ? null : selected;

    return (
        <AppLayout
            title="Leave types"
            breadcrumbs={[
                { label: 'Human Resources' },
                { label: 'Leave types' },
            ]}
        >
            <PageHeader
                title="Leave types"
                actions={
                    <div className="flex flex-wrap gap-2">
                        <Button asChild variant="outline">
                            <Link href={balances()}>Leave balances</Link>
                        </Button>
                        {canManage && (
                            <Button onClick={() => setAdding(true)}>
                                Add leave type
                            </Button>
                        )}
                    </div>
                }
            />
            <div className="grid items-start gap-6 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                <Card>
                    <CardContent className="grid gap-4">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Code</TableHead>
                                    <TableHead>Leave type</TableHead>
                                    <TableHead>Treatment</TableHead>
                                    <TableHead>Status</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {types.data.map((type) => (
                                    <TableRow
                                        key={type.id}
                                        data-state={
                                            policy?.id === type.id
                                                ? 'selected'
                                                : undefined
                                        }
                                    >
                                        <TableCell>{type.code}</TableCell>
                                        <TableCell>
                                            <Button
                                                asChild
                                                variant="link"
                                                className="h-auto p-0"
                                            >
                                                <Link
                                                    href={show(type.id, {
                                                        query: {
                                                            page: types.current_page,
                                                        },
                                                    })}
                                                    onClick={() =>
                                                        setAdding(false)
                                                    }
                                                >
                                                    {type.name}
                                                </Link>
                                            </Button>
                                        </TableCell>
                                        <TableCell>
                                            {treatments[type.treatment]}
                                        </TableCell>
                                        <TableCell>
                                            <Badge
                                                variant={
                                                    type.is_active
                                                        ? 'default'
                                                        : 'secondary'
                                                }
                                            >
                                                {type.is_active
                                                    ? 'Active'
                                                    : 'Inactive'}
                                            </Badge>
                                        </TableCell>
                                    </TableRow>
                                ))}
                                {types.data.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={4}
                                            className="py-6 text-center text-muted-foreground"
                                        >
                                            No leave types configured.
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                        <PageNav
                            data={types}
                            noun="leave types"
                            href={(page) =>
                                policy
                                    ? show.url(policy.id, { query: { page } })
                                    : index.url({ query: { page } })
                            }
                        />
                    </CardContent>
                </Card>
                {(policy || adding) && (
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {policy?.name ?? 'New leave type'}
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <PolicyPanel
                                key={policy?.id ?? 'new'}
                                policy={policy}
                                startsOn={policy ? policyStartsOn : null}
                                classifications={classifications}
                                canManage={canManage}
                                close={
                                    adding ? () => setAdding(false) : undefined
                                }
                            />
                        </CardContent>
                    </Card>
                )}
            </div>
        </AppLayout>
    );
}

type PolicyField = {
    name: string;
    label: string;
    value?: string | number | null;
    options?: Record<string, string>;
    allowUnset?: boolean;
    type?: string;
    required?: boolean;
    min?: number;
    max?: number;
    step?: number;
};

function PolicyPanel({
    policy,
    startsOn,
    classifications,
    canManage,
    close,
}: {
    policy: Policy | null;
    startsOn: string | null;
    classifications: Classification[];
    canManage: boolean;
    close?: () => void;
}) {
    const fields: PolicyField[] = [
        { name: 'code', label: 'Code', value: policy?.code, required: true },
        { name: 'name', label: 'Name', value: policy?.name, required: true },
        {
            name: 'treatment',
            label: 'Treatment',
            value: policy?.treatment,
            options: treatments,
        },
        {
            name: 'unit',
            label: 'Unit',
            value: 'working_days',
            options: { working_days: 'Whole or half working days' },
        },
        {
            name: 'employment_classification_id',
            label: 'Employment classification',
            value: policy?.employment_classification_id?.toString(),
            options: Object.fromEntries(
                classifications.map(({ id, name }) => [id, name]),
            ),
            allowUnset: true,
        },
        {
            name: 'minimum_service_days',
            label: 'Minimum days of service',
            value: policy?.minimum_service_days,
            type: 'number',
            min: 0,
        },
        {
            name: 'accrual_frequency',
            label: 'Accrual',
            value: policy?.accrual_frequency ?? 'none',
            options: frequencies,
        },
        {
            name: 'accrual_days',
            label: 'Days per accrual',
            value:
                policy?.accrual_units == null ? null : policy.accrual_units / 2,
            type: 'number',
            min: 0.5,
            step: 0.5,
        },
        {
            name: 'carryover_month',
            label: 'Rollover month (1–12)',
            value: policy?.carryover_month,
            type: 'number',
            min: 1,
            max: 12,
        },
        {
            name: 'carryover_limit_days',
            label: 'Maximum days to carry over',
            value:
                policy?.carryover_limit_units == null
                    ? null
                    : policy.carryover_limit_units / 2,
            type: 'number',
            min: 0,
            step: 0.5,
        },
        {
            name: 'carryover_expiry_days',
            label: 'Days until carried leave expires',
            value: policy?.carryover_expiry_days,
            type: 'number',
            min: 0,
            max: 365,
        },
        {
            name: 'policy_starts_on',
            label: 'Automation start date',
            value: startsOn,
            type: 'date',
        },
        {
            name: 'is_active',
            label: 'Status',
            value: policy?.is_active === false ? '0' : '1',
            options: statuses,
        },
    ];

    if (!canManage) {
        return (
            <dl className="grid gap-3">
                {fields.map(({ name, label, value, options, allowUnset }) => (
                    <div key={name} className="grid gap-1 text-sm">
                        <dt className="text-muted-foreground">{label}</dt>
                        <dd>
                            {value == null
                                ? allowUnset
                                    ? 'All classifications'
                                    : '—'
                                : (options?.[String(value)] ?? value)}
                        </dd>
                    </div>
                ))}
            </dl>
        );
    }

    return (
        <Form
            {...(policy ? update.form(policy.id) : store.form())}
            className="grid gap-4"
            options={{ preserveScroll: true }}
            onSuccess={close}
            transform={(data) => ({
                ...data,
                employment_classification_id:
                    data.employment_classification_id === 'unset'
                        ? null
                        : data.employment_classification_id,
            })}
        >
            {({ errors, processing }) => (
                <>
                    <div className="grid gap-4 sm:grid-cols-2">
                        {fields.map(
                            ({
                                name,
                                label,
                                value,
                                options,
                                allowUnset,
                                ...input
                            }) =>
                                options ? (
                                    <ConfigurationSelect
                                        key={name}
                                        name={name}
                                        label={label}
                                        options={options}
                                        value={
                                            value == null ? null : String(value)
                                        }
                                        allowUnset={allowUnset}
                                        unsetLabel="All classifications"
                                        error={errors[name]}
                                    />
                                ) : (
                                    <ConfigurationInput
                                        key={name}
                                        name={name}
                                        label={label}
                                        defaultValue={value ?? ''}
                                        error={errors[name]}
                                        {...input}
                                    />
                                ),
                        )}
                    </div>
                    <p className="text-sm text-muted-foreground">
                        Rollover occurs on the first of the selected month. Use
                        a limit of 0 to expire the prior period’s unused leave.
                        Use an expiry of 0 to keep carried leave until the next
                        rollover.
                    </p>
                    <div className="flex flex-wrap gap-2">
                        <Button disabled={processing}>
                            {policy ? 'Save changes' : 'Create leave type'}
                        </Button>
                        {close && (
                            <Button
                                type="button"
                                variant="outline"
                                onClick={close}
                            >
                                Cancel
                            </Button>
                        )}
                    </div>
                </>
            )}
        </Form>
    );
}
