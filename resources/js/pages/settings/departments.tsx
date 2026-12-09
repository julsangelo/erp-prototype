import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { SubmitEvent } from 'react';
import StatusBadge from '@/components/status-badge';
import { Button } from '@/components/ui/button';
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
import FieldError from '@/pages/purchasing/field-error';
import { fieldStyle, invalidLabel } from '@/pages/purchasing/format';
import { store, update } from '@/routes/settings/departments';

type Person = { id: number; name: string };

type Department = {
    id: number;
    code: string;
    name: string;
    status: string;
    head: Person | null;
    deputy: Person | null;
    cost_centre_code: string | null;
    members: Person[];
};

type UserOption = {
    id: number;
    name: string;
    department_id: number | null;
    department_code: string | null;
};

type DepartmentForm = {
    code: string;
    name: string;
    status: string;
    head_user_id: string;
    deputy_user_id: string;
    cost_centre_code: string;
    user_ids: number[];
};

const NONE = 'none';

function toForm(department: Department | null): DepartmentForm {
    return {
        code: department?.code ?? '',
        name: department?.name ?? '',
        status: department?.status ?? 'active',
        head_user_id: department?.head ? String(department.head.id) : NONE,
        deputy_user_id: department?.deputy
            ? String(department.deputy.id)
            : NONE,
        cost_centre_code: department?.cost_centre_code ?? '',
        user_ids: department?.members.map((member) => member.id) ?? [],
    };
}

export default function Departments({
    departments,
    approvers,
    users,
}: {
    departments: Department[];
    approvers: Person[];
    users: UserOption[];
}) {
    // null = list only, 0 = adding, otherwise the id being edited.
    const [editing, setEditing] = useState<number | null>(null);
    const current =
        departments.find((department) => department.id === editing) ?? null;

    return (
        <AppLayout
            title="Departments"
            breadcrumbs={[{ label: 'Settings' }, { label: 'Departments' }]}
        >
            <div className="grid max-w-5xl gap-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="grid gap-1">
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Departments
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            Each department has a head and a deputy who approve
                            &quot;Head of requesting department&quot; steps, a
                            cost centre and the people who work in it.
                        </p>
                    </div>
                    {editing === null && (
                        <Button
                            type="button"
                            size="sm"
                            onClick={() => setEditing(0)}
                        >
                            Add department
                        </Button>
                    )}
                </div>

                {editing !== null && (
                    <DepartmentEditor
                        key={editing}
                        department={current}
                        approvers={approvers}
                        users={users}
                        onDone={() => setEditing(null)}
                    />
                )}

                <div className="min-w-0 overflow-x-auto rounded-lg border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Code</TableHead>
                                <TableHead scope="col">Name</TableHead>
                                <TableHead scope="col">Head</TableHead>
                                <TableHead scope="col">Deputy</TableHead>
                                <TableHead scope="col">Cost centre</TableHead>
                                <TableHead scope="col">People</TableHead>
                                <TableHead scope="col">Status</TableHead>
                                <TableHead scope="col">
                                    <span className="sr-only">Actions</span>
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {departments.map((department) => (
                                <TableRow key={department.id}>
                                    <TableCell className="font-medium">
                                        {department.code}
                                    </TableCell>
                                    <TableCell>{department.name}</TableCell>
                                    <TableCell>
                                        {department.head?.name ?? (
                                            <span className="text-muted-foreground">
                                                Not set
                                            </span>
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        {department.deputy?.name ?? (
                                            <span className="text-muted-foreground">
                                                Not set
                                            </span>
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        {department.cost_centre_code ?? '—'}
                                    </TableCell>
                                    <TableCell>
                                        {department.members.length}
                                    </TableCell>
                                    <TableCell>
                                        <StatusBadge
                                            tone={
                                                department.status === 'active'
                                                    ? 'success'
                                                    : 'muted'
                                            }
                                        >
                                            {department.status === 'active'
                                                ? 'Active'
                                                : 'Archived'}
                                        </StatusBadge>
                                    </TableCell>
                                    <TableCell>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            onClick={() =>
                                                setEditing(department.id)
                                            }
                                            aria-label={
                                                'Edit ' + department.name
                                            }
                                        >
                                            Edit
                                        </Button>
                                    </TableCell>
                                </TableRow>
                            ))}
                            {departments.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={8}
                                        className="py-6 text-center text-muted-foreground"
                                    >
                                        No departments yet.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>
            </div>
        </AppLayout>
    );
}

function DepartmentEditor({
    department,
    approvers,
    users,
    onDone,
}: {
    department: Department | null;
    approvers: Person[];
    users: UserOption[];
    onDone: () => void;
}) {
    const form = useForm<DepartmentForm>(toForm(department));
    const errors = form.errors as Record<string, string | undefined>;
    const [filter, setFilter] = useState('');
    // Inactive or set-up-pending heads stay selectable so the current value shows.
    const people = [
        ...approvers,
        ...[department?.head, department?.deputy].filter(
            (person): person is Person =>
                person !== null &&
                person !== undefined &&
                !approvers.some((approver) => approver.id === person.id),
        ),
    ];
    const visibleUsers = users.filter((user) =>
        user.name.toLowerCase().includes(filter.trim().toLowerCase()),
    );

    function set<K extends keyof DepartmentForm>(
        key: K,
        value: DepartmentForm[K],
    ) {
        form.setData((data) => ({ ...data, [key]: value }));
        form.clearErrors(key);
    }

    function toggleUser(id: number, checked: boolean) {
        set(
            'user_ids',
            checked
                ? [...form.data.user_ids, id]
                : form.data.user_ids.filter((userId) => userId !== id),
        );
    }

    function save(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.clearErrors();
        form.transform((data) => ({
            ...data,
            head_user_id:
                data.head_user_id === NONE ? null : Number(data.head_user_id),
            deputy_user_id:
                data.deputy_user_id === NONE
                    ? null
                    : Number(data.deputy_user_id),
            cost_centre_code:
                data.cost_centre_code.trim() === ''
                    ? null
                    : data.cost_centre_code,
        }));
        form.submit(department ? update(department.id) : store(), {
            preserveScroll: true,
            onSuccess: () => onDone(),
        });
    }

    return (
        <form
            onSubmit={save}
            noValidate
            className="grid gap-4 rounded-lg border border-border p-4"
            aria-label={
                department ? 'Edit ' + department.name : 'Add department'
            }
        >
            <h2 className="text-[15px] font-semibold">
                {department ? 'Edit ' + department.name : 'Add department'}
            </h2>
            <div className="grid grid-cols-[repeat(auto-fit,minmax(180px,1fr))] gap-4">
                <TextField
                    id="department-code"
                    label="Code"
                    value={form.data.code}
                    maxLength={20}
                    placeholder="PROD"
                    error={errors.code}
                    onChange={(value) => set('code', value)}
                />
                <TextField
                    id="department-name"
                    label="Name"
                    value={form.data.name}
                    maxLength={255}
                    placeholder="Production"
                    error={errors.name}
                    onChange={(value) => set('name', value)}
                />
                <TextField
                    id="department-cost-centre"
                    label="Cost centre"
                    value={form.data.cost_centre_code}
                    maxLength={30}
                    placeholder="CC-100"
                    error={errors.cost_centre_code}
                    onChange={(value) => set('cost_centre_code', value)}
                />
                {department && (
                    <div className="grid content-start gap-1.5">
                        <Label htmlFor="department-status">Status</Label>
                        <Select
                            value={form.data.status}
                            onValueChange={(value) => set('status', value)}
                        >
                            <SelectTrigger
                                id="department-status"
                                className="w-full"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent position="popper">
                                <SelectItem value="active">Active</SelectItem>
                                <SelectItem value="archived">
                                    Archived
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <FieldError
                            id="department-status-error"
                            message={errors.status}
                        />
                    </div>
                )}
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
                <PersonField
                    id="department-head"
                    label="Head"
                    value={form.data.head_user_id}
                    people={people}
                    error={errors.head_user_id}
                    onChange={(value) => set('head_user_id', value)}
                />
                <PersonField
                    id="department-deputy"
                    label="Deputy"
                    value={form.data.deputy_user_id}
                    people={people}
                    error={errors.deputy_user_id}
                    onChange={(value) => set('deputy_user_id', value)}
                />
            </div>
            <p className="-mt-2 text-xs text-muted-foreground">
                Only active people who can approve purchase requests or orders
                are listed. The deputy approves when the head raised the
                document or cannot approve it.
            </p>

            <fieldset className="grid gap-2">
                <legend className="text-sm font-medium">
                    People in this department
                </legend>
                <p className="text-xs text-muted-foreground">
                    A person belongs to one department; ticking someone from
                    another department moves them here. Their new purchase
                    requests default to this department. The head and deputy
                    always belong to it.
                </p>
                <Input
                    aria-label="Filter people"
                    placeholder="Filter by name"
                    value={filter}
                    className={fieldStyle + ' max-w-xs'}
                    onChange={(event) => setFilter(event.target.value)}
                />
                <div className="grid max-h-56 gap-1 overflow-y-auto rounded-md border border-border p-2 sm:grid-cols-2">
                    {visibleUsers.map((user) => {
                        const checked = form.data.user_ids.includes(user.id);
                        const elsewhere =
                            user.department_id !== null &&
                            user.department_id !== department?.id;

                        return (
                            <label
                                key={user.id}
                                className="flex items-center gap-2 rounded px-1 py-0.5 text-sm hover:bg-muted/60"
                            >
                                <input
                                    type="checkbox"
                                    className="size-4 accent-primary"
                                    checked={checked}
                                    onChange={(event) =>
                                        toggleUser(
                                            user.id,
                                            event.target.checked,
                                        )
                                    }
                                />
                                <span>{user.name}</span>
                                {elsewhere && (
                                    <span className="text-xs text-muted-foreground">
                                        (now in {user.department_code})
                                    </span>
                                )}
                            </label>
                        );
                    })}
                    {visibleUsers.length === 0 && (
                        <p className="text-sm text-muted-foreground">
                            No people match.
                        </p>
                    )}
                </div>
                <FieldError
                    id="department-users-error"
                    message={
                        errors.user_ids ??
                        Object.entries(errors).find(([key]) =>
                            key.startsWith('user_ids.'),
                        )?.[1]
                    }
                />
            </fieldset>

            <div className="flex justify-end gap-2">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => {
                        form.clearErrors();
                        onDone();
                    }}
                >
                    Cancel
                </Button>
                <Button type="submit" size="sm" disabled={form.processing}>
                    {form.processing
                        ? 'Saving…'
                        : department
                          ? 'Save'
                          : 'Add department'}
                </Button>
            </div>
        </form>
    );
}

function TextField({
    id,
    label,
    value,
    maxLength,
    placeholder,
    error,
    onChange,
}: {
    id: string;
    label: string;
    value: string;
    maxLength: number;
    placeholder?: string;
    error?: string;
    onChange: (value: string) => void;
}) {
    return (
        <div className="grid content-start gap-1.5">
            <Label
                htmlFor={id}
                data-invalid={Boolean(error) || undefined}
                className={invalidLabel}
            >
                {label}
            </Label>
            <Input
                id={id}
                value={value}
                maxLength={maxLength}
                placeholder={placeholder}
                className={fieldStyle}
                onChange={(event) => onChange(event.target.value)}
                aria-invalid={Boolean(error)}
                aria-describedby={error ? id + '-error' : undefined}
            />
            <FieldError id={id + '-error'} message={error} />
        </div>
    );
}

function PersonField({
    id,
    label,
    value,
    people,
    error,
    onChange,
}: {
    id: string;
    label: string;
    value: string;
    people: Person[];
    error?: string;
    onChange: (value: string) => void;
}) {
    return (
        <div className="grid content-start gap-1.5">
            <Label
                htmlFor={id}
                data-invalid={Boolean(error) || undefined}
                className={invalidLabel}
            >
                {label}
            </Label>
            <Select value={value} onValueChange={onChange}>
                <SelectTrigger
                    id={id}
                    className="w-full"
                    aria-invalid={Boolean(error)}
                    aria-describedby={error ? id + '-error' : undefined}
                >
                    <SelectValue />
                </SelectTrigger>
                <SelectContent position="popper">
                    <SelectItem value={NONE}>Not set</SelectItem>
                    {people.map((person) => (
                        <SelectItem key={person.id} value={String(person.id)}>
                            {person.name}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
            <FieldError id={id + '-error'} message={error} />
        </div>
    );
}
