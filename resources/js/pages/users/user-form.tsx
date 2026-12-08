import { Link, useForm } from '@inertiajs/react';
import type { SubmitEvent } from 'react';
import { z } from 'zod';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { showUserActionToast } from '@/components/user-action-notice';
import { userActionErrors } from '@/lib/user-action-errors';
import { index, show, store, update } from '@/routes/users';
import { statusLabels } from './directory';
import type { DirectoryFilters, RoleOption, UserDetails } from './directory';

const userSchema = z.object({
    name: z
        .string()
        .trim()
        .min(1, 'Enter the user’s full name.')
        .max(255, 'Use a name with 255 characters or fewer.'),
    email: z
        .string()
        .trim()
        .min(1, 'Enter the user’s email address.')
        .max(254, 'Use an email address with 254 characters or fewer.')
        .pipe(z.email('Enter a valid email address.')),
    role_id: z.string().min(1, 'Select a role.'),
    status: z
        .string()
        .refine(
            (status) => Object.hasOwn(statusLabels, status),
            'Select a status.',
        ),
});

const invalidLabel = 'data-invalid:text-xs data-invalid:text-destructive';
const fieldStyle =
    'h-10 shadow-none aria-invalid:text-xs aria-invalid:text-destructive aria-invalid:focus-visible:border-destructive dark:bg-muted/50';

export default function UserForm({
    user,
    filters,
    roles,
}: {
    user?: UserDetails;
    filters: DirectoryFilters;
    roles: RoleOption[];
}) {
    const roleOptions = Object.fromEntries(
        roles.map((role) => [String(role.id), role.name]),
    );
    const form = useForm<z.input<typeof userSchema> & { user?: string }>({
        name: user?.name ?? '',
        email: user?.email ?? '',
        role_id: user ? String(user.role_id) : '',
        status: user?.status ?? 'active',
    });
    const query = { query: filters };
    const action = user ? 'update' : 'create';

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.clearErrors();

        const result = userSchema.safeParse(form.data);

        if (!result.success) {
            const { name, email, role_id, status } = z.flattenError(
                result.error,
            ).fieldErrors;
            form.setError({
                ...(name && { name: name[0] }),
                ...(email && { email: email[0] }),
                ...(role_id && { role_id: role_id[0] }),
                ...(status && { status: status[0] }),
            });
            return;
        }

        form.transform(() => ({
            ...result.data,
            role_id: Number(result.data.role_id),
        }));
        form.submit(
            user ? update(user.id, query) : store(query),
            userActionErrors(action, (message) =>
                showUserActionToast({ type: 'error', message }),
            ),
        );
    }

    return (
        <Card className="w-full shadow-none">
            <CardHeader className="text-center">
                <CardTitle>Account information</CardTitle>
                <CardDescription>
                    Enter the user’s profile details and choose their access.
                </CardDescription>
            </CardHeader>
            <CardContent>
                <form onSubmit={submit} noValidate className="grid gap-5">
                    <div className="grid gap-2">
                        <Label
                            htmlFor="full-name"
                            data-invalid={
                                Boolean(form.errors.name) || undefined
                            }
                            className={invalidLabel}
                        >
                            Full name
                        </Label>
                        <Input
                            id="full-name"
                            name="name"
                            autoComplete="off"
                            placeholder="e.g. Maya Chen"
                            value={form.data.name}
                            maxLength={255}
                            required
                            className={fieldStyle}
                            onChange={(event) => {
                                form.setData('name', event.target.value);
                                form.clearErrors('name');
                            }}
                            aria-invalid={Boolean(form.errors.name)}
                            aria-describedby={
                                form.errors.name ? 'name-error' : undefined
                            }
                        />
                        <FieldError
                            id="name-error"
                            message={form.errors.name}
                        />
                    </div>
                    <div className="grid gap-2">
                        <Label
                            htmlFor="user-email"
                            data-invalid={
                                Boolean(form.errors.email) || undefined
                            }
                            className={invalidLabel}
                        >
                            Email
                        </Label>
                        <Input
                            id="user-email"
                            name="email"
                            type="email"
                            autoComplete="off"
                            placeholder="name@example.com"
                            value={form.data.email}
                            maxLength={254}
                            required
                            className={fieldStyle}
                            onChange={(event) => {
                                form.setData('email', event.target.value);
                                form.clearErrors('email');
                            }}
                            aria-invalid={Boolean(form.errors.email)}
                            aria-describedby={
                                form.errors.email ? 'email-error' : undefined
                            }
                        />
                        <FieldError
                            id="email-error"
                            message={form.errors.email}
                        />
                    </div>
                    <AccountSelect
                        field="role_id"
                        label="Role"
                        options={roleOptions}
                        value={form.data.role_id}
                        error={form.errors.role_id}
                        onChange={(value) => {
                            form.setData('role_id', value);
                            form.clearErrors('role_id');
                        }}
                    />
                    <AccountSelect
                        field="status"
                        label="Status"
                        options={statusLabels}
                        value={form.data.status}
                        error={form.errors.status}
                        onChange={(value) => {
                            form.setData('status', value);
                            form.clearErrors('status');
                        }}
                    />
                    <FieldError id="user-error" message={form.errors.user} />
                    <div className="flex justify-end gap-2 border-t pt-4">
                        <Button asChild variant="outline" size="sm">
                            <Link
                                href={
                                    user ? show(user.id, query) : index(query)
                                }
                            >
                                Cancel
                            </Link>
                        </Button>
                        <Button
                            type="submit"
                            size="sm"
                            disabled={form.processing}
                        >
                            {form.processing
                                ? 'Saving…'
                                : user
                                  ? 'Save changes'
                                  : 'Create user'}
                        </Button>
                    </div>
                </form>
            </CardContent>
        </Card>
    );
}

function FieldError({ id, message }: { id: string; message?: string }) {
    return message ? (
        <p id={id} role="alert" className="text-xs text-destructive">
            {message}
        </p>
    ) : null;
}

function AccountSelect({
    field,
    label,
    options,
    value,
    error,
    onChange,
}: {
    field: string;
    label: string;
    options: Record<string, string>;
    value: string;
    error?: string;
    onChange: (value: string) => void;
}) {
    const errorId = field + '-error';

    return (
        <div className="grid gap-2">
            <Label
                htmlFor={field}
                data-invalid={Boolean(error) || undefined}
                className={invalidLabel}
            >
                {label}
            </Label>
            <Select
                name={field}
                value={value}
                onValueChange={onChange}
                required
            >
                <SelectTrigger
                    id={field}
                    className={'w-full data-[size=default]:h-10 ' + fieldStyle}
                    aria-invalid={Boolean(error)}
                    aria-describedby={error ? errorId : undefined}
                >
                    <SelectValue
                        placeholder={'Select a ' + label.toLowerCase()}
                    />
                </SelectTrigger>
                <SelectContent position="popper">
                    {Object.entries(options).map(([key, text]) => (
                        <SelectItem key={key} value={key}>
                            {text}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
            <FieldError id={errorId} message={error} />
        </div>
    );
}
