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
import { index as departmentsIndex } from '@/routes/hr/departments';
import { deactivate, index, store, update } from '@/routes/hr/positions';
import type { Paginator } from '@/types/inventory';

type Department = { id: number; code: string; name: string; status: string };

type Position = {
    id: number;
    code: string;
    title: string;
    description: string | null;
    department: Department;
    is_active: boolean;
};

type Props = {
    filters: { search: string; status: string; department_id: number | null };
    positions: Paginator<Position>;
    departments: Department[];
    activeDepartments: Department[];
};

export default function Positions(props: Props) {
    return (
        <AppLayout
            title="Job positions"
            breadcrumbs={[
                { label: 'Human Resources' },
                { label: 'Job positions' },
            ]}
        >
            <h1 className="text-2xl font-semibold tracking-tight">
                Job positions
            </h1>
            <PositionDirectory
                key={JSON.stringify([
                    props.filters,
                    props.positions.current_page,
                ])}
                {...props}
            />
        </AppLayout>
    );
}

function PositionDirectory({
    filters,
    positions,
    departments,
    activeDepartments,
}: Props) {
    const can = useCan();
    const canManage = can('hr.positions.manage');
    const [selection, setSelection] = useState<number | 'new' | null>(null);
    const position = positions.data.find(({ id }) => id === selection);
    const close = () => setSelection(null);

    return (
        <div className="grid items-start gap-6 xl:grid-cols-[minmax(0,2fr)_minmax(20rem,1fr)]">
            <Card>
                <CardContent className="flex flex-col gap-4">
                    <div className="flex flex-wrap items-end justify-between gap-3">
                        <Form
                            action={index()}
                            className="flex flex-wrap items-end gap-2"
                        >
                            <div className="grid gap-2">
                                <Label htmlFor="position-search">Search</Label>
                                <Input
                                    id="position-search"
                                    name="search"
                                    defaultValue={filters.search}
                                    placeholder="Code or title"
                                    maxLength={100}
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="position-department-filter">
                                    Department
                                </Label>
                                <DepartmentSelect
                                    id="position-department-filter"
                                    value={
                                        filters.department_id === null
                                            ? 'all'
                                            : String(filters.department_id)
                                    }
                                    departments={departments}
                                    filter
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="position-status-filter">
                                    Status
                                </Label>
                                <Select
                                    name="status"
                                    defaultValue={filters.status}
                                >
                                    <SelectTrigger id="position-status-filter">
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
                                Add position
                            </Button>
                        )}
                    </div>
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead scope="col">Code</TableHead>
                                <TableHead scope="col">Title</TableHead>
                                <TableHead scope="col">Department</TableHead>
                                <TableHead scope="col">Status</TableHead>
                                <TableHead scope="col">
                                    <span className="sr-only">Actions</span>
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {positions.data.map((row) => (
                                <TableRow
                                    key={row.id}
                                    data-state={
                                        row.id === selection
                                            ? 'selected'
                                            : undefined
                                    }
                                >
                                    <TableCell className="font-medium">
                                        {row.code}
                                    </TableCell>
                                    <TableCell>{row.title}</TableCell>
                                    <TableCell>{row.department.name}</TableCell>
                                    <TableCell>
                                        <PositionStatus
                                            active={row.is_active}
                                        />
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            onClick={() => setSelection(row.id)}
                                            aria-label={`View details for ${row.title}`}
                                        >
                                            Details
                                        </Button>
                                    </TableCell>
                                </TableRow>
                            ))}
                            {positions.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={5}
                                        className="py-6 text-center text-muted-foreground"
                                    >
                                        No positions found.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                    <PageNav
                        data={positions}
                        noun="positions"
                        href={(page) =>
                            index.url({ query: { ...filters, page } })
                        }
                    />
                </CardContent>
            </Card>
            {(position || (canManage && selection === 'new')) && (
                <Card>
                    <CardHeader>
                        <CardTitle>
                            {position?.title ?? 'Add position'}
                        </CardTitle>
                        {position && (
                            <PositionStatus active={position.is_active} />
                        )}
                    </CardHeader>
                    <CardContent>
                        {canManage ? (
                            <PositionForm
                                key={position?.id ?? 'new'}
                                position={position}
                                departments={activeDepartments}
                                canViewDepartments={can('hr.departments.view')}
                                onSaved={close}
                            />
                        ) : (
                            position && (
                                <dl className="grid gap-2 text-sm">
                                    <dt className="font-medium">Code</dt>
                                    <dd>{position.code}</dd>
                                    <dt className="font-medium">Department</dt>
                                    <dd>{position.department.name}</dd>
                                    {position.description && (
                                        <>
                                            <dt className="font-medium">
                                                Description
                                            </dt>
                                            <dd className="whitespace-pre-wrap">
                                                {position.description}
                                            </dd>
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

function PositionStatus({ active }: { active: boolean }) {
    return (
        <Badge variant={active ? 'default' : 'secondary'}>
            {active ? 'Active' : 'Inactive'}
        </Badge>
    );
}

function DepartmentSelect({
    id,
    value,
    departments,
    filter = false,
}: {
    id: string;
    value?: string;
    departments: Department[];
    filter?: boolean;
}) {
    return (
        <Select name="department_id" defaultValue={value} required={!filter}>
            <SelectTrigger id={id}>
                <SelectValue placeholder="Select a department" />
            </SelectTrigger>
            <SelectContent>
                {filter && <SelectItem value="all">All departments</SelectItem>}
                {departments.map((department) => (
                    <SelectItem
                        key={department.id}
                        value={String(department.id)}
                    >
                        {department.code} · {department.name}
                        {department.status !== 'active' ? ' (inactive)' : ''}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

function PositionForm({
    position,
    departments,
    canViewDepartments,
    onSaved,
}: {
    position?: Position;
    departments: Department[];
    canViewDepartments: boolean;
    onSaved: () => void;
}) {
    const options =
        position && position.department.status !== 'active'
            ? [position.department, ...departments]
            : departments;

    if (!position && departments.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">
                An active department is required.
                {canViewDepartments && (
                    <>
                        {' '}
                        <Link
                            className="underline underline-offset-4"
                            href={departmentsIndex()}
                        >
                            View departments
                        </Link>
                    </>
                )}
            </p>
        );
    }

    return (
        <Form
            action={position ? update(position.id) : store()}
            onSuccess={onSaved}
            className="grid gap-4"
        >
            {({ errors, processing }) => (
                <>
                    <div className="grid gap-2">
                        <Label htmlFor="position-code">Code</Label>
                        <Input
                            id="position-code"
                            name={position ? undefined : 'code'}
                            defaultValue={position?.code}
                            readOnly={!!position}
                            required={!position}
                            maxLength={20}
                        />
                        <FieldError message={errors.code} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="position-title">Title</Label>
                        <Input
                            id="position-title"
                            name="title"
                            defaultValue={position?.title}
                            required
                            maxLength={255}
                        />
                        <FieldError message={errors.title} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="position-department">Department</Label>
                        <DepartmentSelect
                            id="position-department"
                            departments={options}
                            value={
                                position
                                    ? String(position.department.id)
                                    : undefined
                            }
                        />
                        <FieldError message={errors.department_id} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="position-description">
                            Description
                        </Label>
                        <Input
                            id="position-description"
                            name="description"
                            defaultValue={position?.description ?? ''}
                            maxLength={2000}
                        />
                        <FieldError message={errors.description} />
                    </div>
                    {position && !position.is_active && (
                        <div className="grid gap-2">
                            <Label htmlFor="position-status">Status</Label>
                            <Select name="is_active" defaultValue="0">
                                <SelectTrigger id="position-status">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="0">Inactive</SelectItem>
                                    <SelectItem value="1">Active</SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                    )}
                    <div className="flex flex-wrap gap-2">
                        <Button type="submit" disabled={processing}>
                            {position ? 'Save changes' : 'Add position'}
                        </Button>
                        {position?.is_active && (
                            <ConfirmButton
                                label="Deactivate"
                                title={`Deactivate ${position.title}?`}
                                description="The position will remain in the directory for historical reference."
                                variant="destructive"
                                disabled={processing}
                                onConfirm={() =>
                                    router.visit(deactivate(position.id), {
                                        onSuccess: onSaved,
                                    })
                                }
                            />
                        )}
                    </div>
                </>
            )}
        </Form>
    );
}
