import { Form, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import {
    ConfirmButton,
    FieldError,
    PageNav,
} from '@/components/inventory/shared';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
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
import * as departments from '@/routes/hr/departments';
import * as worksites from '@/routes/hr/worksites';
import type { Paginator } from '@/types/inventory';

type OrganizationRecord = {
    id: number;
    code: string;
    name: string;
    status: 'active' | 'inactive' | 'archived';
    address?: string;
    timezone?: string;
};

type Props = {
    section: 'worksites' | 'departments';
    filters: { search: string; status: string };
    records: Paginator<OrganizationRecord>;
};

export default function Organization(props: Props) {
    const { section, filters, records } = props;
    const title = section === 'worksites' ? 'Worksites' : 'Departments';

    return (
        <AppLayout
            title={title}
            breadcrumbs={[{ label: 'Human Resources' }, { label: title }]}
        >
            <header className="flex flex-wrap items-center justify-between gap-3">
                <h1 className="text-2xl font-semibold tracking-tight">
                    {title}
                </h1>
                <nav aria-label="HR organization" className="flex gap-2">
                    <Button
                        asChild
                        variant={
                            section === 'worksites' ? 'secondary' : 'ghost'
                        }
                    >
                        <Link
                            href={worksites.index()}
                            aria-current={
                                section === 'worksites' ? 'page' : undefined
                            }
                        >
                            Worksites
                        </Link>
                    </Button>
                    <Button
                        asChild
                        variant={
                            section === 'departments' ? 'secondary' : 'ghost'
                        }
                    >
                        <Link
                            href={departments.index()}
                            aria-current={
                                section === 'departments' ? 'page' : undefined
                            }
                        >
                            Departments
                        </Link>
                    </Button>
                </nav>
            </header>
            <Directory
                key={JSON.stringify([section, filters, records.current_page])}
                {...props}
            />
        </AppLayout>
    );
}

function Directory({ section, filters, records }: Props) {
    const canManage = useCan()('hr.organization.manage');
    const isWorksite = section === 'worksites';
    const noun = isWorksite ? 'worksite' : 'department';
    const routes = isWorksite ? worksites : departments;
    const [selection, setSelection] = useState<number | 'new' | null>(null);
    const record = records.data.find(({ id }) => id === selection);

    return (
        <div className="grid items-start gap-6 xl:grid-cols-[minmax(0,2fr)_minmax(20rem,1fr)]">
            <Card>
                <CardContent className="flex flex-col gap-4">
                    <div className="flex flex-wrap items-end justify-between gap-3">
                        <Form
                            action={routes.index()}
                            className="flex flex-wrap items-end gap-2"
                        >
                            <div className="grid gap-2">
                                <Label htmlFor="search">Search</Label>
                                <Input
                                    id="search"
                                    name="search"
                                    defaultValue={filters.search}
                                    placeholder="Code or name"
                                    maxLength={100}
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="status-filter">Status</Label>
                                <Select
                                    name="status"
                                    defaultValue={filters.status}
                                >
                                    <SelectTrigger id="status-filter">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="all">
                                            All statuses
                                        </SelectItem>
                                        <SelectItem value="active">
                                            Active
                                        </SelectItem>
                                        <SelectItem value="inactive">
                                            Inactive
                                        </SelectItem>
                                    </SelectContent>
                                </Select>
                            </div>
                            <Button type="submit" variant="outline">
                                Apply
                            </Button>
                        </Form>
                        {canManage && (
                            <Button onClick={() => setSelection('new')}>
                                Add {noun}
                            </Button>
                        )}
                    </div>
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Code</TableHead>
                                <TableHead>Name</TableHead>
                                <TableHead>Status</TableHead>
                                <TableHead>
                                    <span className="sr-only">Actions</span>
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {records.data.map((row) => (
                                <TableRow
                                    key={row.id}
                                    data-state={
                                        selection === row.id
                                            ? 'selected'
                                            : undefined
                                    }
                                >
                                    <TableCell className="font-medium">
                                        {row.code}
                                    </TableCell>
                                    <TableCell className="whitespace-normal">
                                        {row.name}
                                    </TableCell>
                                    <TableCell>
                                        <StatusBadge status={row.status} />
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            onClick={() => setSelection(row.id)}
                                            aria-label={`View details for ${row.name}`}
                                        >
                                            Details
                                        </Button>
                                    </TableCell>
                                </TableRow>
                            ))}
                            {records.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={4}
                                        className="py-6 text-center text-muted-foreground"
                                    >
                                        No {section} found.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                    <PageNav
                        data={records}
                        noun={section}
                        href={(page) =>
                            routes.index.url({ query: { ...filters, page } })
                        }
                    />
                </CardContent>
            </Card>
            {(record || (selection === 'new' && canManage)) && (
                <Card>
                    <CardHeader>
                        <CardTitle>{record?.name ?? `Add ${noun}`}</CardTitle>
                        {record && <StatusBadge status={record.status} />}
                    </CardHeader>
                    <CardContent className="flex flex-col gap-4">
                        {canManage ? (
                            <RecordForm
                                key={JSON.stringify([selection, record])}
                                record={record}
                                isWorksite={isWorksite}
                                onSaved={() => setSelection(null)}
                            />
                        ) : (
                            record && (
                                <dl className="grid gap-2 text-sm">
                                    <dt className="font-medium">Code</dt>
                                    <dd>{record.code}</dd>
                                    {isWorksite && (
                                        <>
                                            <dt className="font-medium">
                                                Address
                                            </dt>
                                            <dd className="whitespace-pre-wrap">
                                                {record.address}
                                            </dd>
                                            <dt className="font-medium">
                                                Time zone
                                            </dt>
                                            <dd>{record.timezone}</dd>
                                        </>
                                    )}
                                </dl>
                            )
                        )}
                    </CardContent>
                </Card>
            )}
        </div>
    );
}

function StatusBadge({ status }: { status: OrganizationRecord['status'] }) {
    return (
        <Badge variant={status === 'active' ? 'default' : 'secondary'}>
            {status === 'active' ? 'Active' : 'Inactive'}
        </Badge>
    );
}

function RecordForm({
    record,
    isWorksite,
    onSaved,
}: {
    record: OrganizationRecord | undefined;
    isWorksite: boolean;
    onSaved: () => void;
}) {
    const action = record
        ? isWorksite
            ? worksites.update(record.id)
            : departments.update(record.id)
        : isWorksite
          ? worksites.store()
          : departments.store();
    const fields = [
        { name: 'code', label: 'Code', value: record?.code, maxLength: 20 },
        { name: 'name', label: 'Name', value: record?.name, maxLength: 255 },
        ...(isWorksite
            ? [
                  {
                      name: 'address',
                      label: 'Address',
                      value: record?.address,
                      maxLength: 2000,
                  },
                  {
                      name: 'timezone',
                      label: 'Time zone',
                      value: record?.timezone ?? 'Asia/Manila',
                      maxLength: 255,
                  },
              ]
            : []),
    ];

    return (
        <Form action={action} onSuccess={onSaved} className="grid gap-4">
            {({ errors, processing }) => (
                <>
                    {fields.map(({ name, label, value, maxLength }) => (
                        <div key={name} className="grid gap-2">
                            <Label htmlFor={name}>{label}</Label>
                            <Input
                                id={name}
                                name={name}
                                defaultValue={value}
                                required
                                maxLength={maxLength}
                                aria-invalid={!!errors[name]}
                                aria-describedby={
                                    errors[name] ? `${name}-error` : undefined
                                }
                            />
                            <FieldError
                                id={`${name}-error`}
                                message={errors[name]}
                            />
                        </div>
                    ))}
                    {record && record.status !== 'active' && (
                        <div className="grid gap-2">
                            <Label htmlFor="record-status">Status</Label>
                            <Select
                                name={isWorksite ? 'is_active' : 'status'}
                                defaultValue={isWorksite ? '0' : 'archived'}
                            >
                                <SelectTrigger id="record-status">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem
                                        value={isWorksite ? '0' : 'archived'}
                                    >
                                        Inactive
                                    </SelectItem>
                                    <SelectItem
                                        value={isWorksite ? '1' : 'active'}
                                    >
                                        Active
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                            <FieldError
                                message={
                                    errors[isWorksite ? 'is_active' : 'status']
                                }
                            />
                        </div>
                    )}
                    <div className="flex flex-wrap gap-2">
                        <Button type="submit" disabled={processing}>
                            {record ? 'Save changes' : 'Add record'}
                        </Button>
                        {record?.status === 'active' && (
                            <ConfirmButton
                                label="Deactivate"
                                title={`Deactivate ${record.name}?`}
                                description="This record will remain available in history."
                                variant="destructive"
                                disabled={processing}
                                onConfirm={() =>
                                    router.visit(
                                        isWorksite
                                            ? worksites.deactivate(record.id)
                                            : departments.deactivate(record.id),
                                        { onSuccess: onSaved },
                                    )
                                }
                            />
                        )}
                    </div>
                </>
            )}
        </Form>
    );
}
