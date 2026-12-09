import { Form } from '@inertiajs/react';
import { useState } from 'react';
import { PageNav } from '@/components/inventory/shared';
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
import { index, store, update } from '@/routes/hr/employment-classifications';
import type { Paginator } from '@/types/inventory';
import {
    ConfigurationInput,
    ConfigurationSelect,
} from './configuration-fields';

type Classification = {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
};

export default function EmploymentClassifications({
    classifications,
}: {
    classifications: Paginator<Classification>;
}) {
    const canManage = useCan()('hr.settings.manage');
    const [selection, setSelection] = useState<number | 'new' | null>(null);
    const record = classifications.data.find(({ id }) => id === selection);

    return (
        <AppLayout
            title="Employment classifications"
            breadcrumbs={[
                { label: 'Human Resources' },
                { label: 'Employment classifications' },
            ]}
        >
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h1 className="text-2xl font-semibold tracking-tight">
                    Employment classifications
                </h1>
                {canManage && (
                    <Button onClick={() => setSelection('new')}>
                        Add classification
                    </Button>
                )}
            </div>
            <div className="grid items-start gap-6 xl:grid-cols-[minmax(0,2fr)_minmax(20rem,1fr)]">
                <Card>
                    <CardContent className="grid gap-4">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead scope="col">Code</TableHead>
                                    <TableHead scope="col">Name</TableHead>
                                    <TableHead scope="col">Status</TableHead>
                                    <TableHead scope="col">
                                        <span className="sr-only">Actions</span>
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {classifications.data.map((row) => (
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
                                        <TableCell>{row.name}</TableCell>
                                        <TableCell>
                                            <Badge
                                                variant={
                                                    row.is_active
                                                        ? 'secondary'
                                                        : 'outline'
                                                }
                                            >
                                                {row.is_active
                                                    ? 'Active'
                                                    : 'Inactive'}
                                            </Badge>
                                        </TableCell>
                                        <TableCell className="text-right">
                                            {canManage && (
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    onClick={() =>
                                                        setSelection(row.id)
                                                    }
                                                    aria-label={
                                                        'Edit ' + row.name
                                                    }
                                                >
                                                    Edit
                                                </Button>
                                            )}
                                        </TableCell>
                                    </TableRow>
                                ))}
                                {classifications.data.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={4}
                                            className="py-8 text-center text-muted-foreground"
                                        >
                                            No employment classifications yet.
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                        <PageNav
                            data={classifications}
                            noun="classifications"
                            href={(page) => index.url({ query: { page } })}
                        />
                    </CardContent>
                </Card>
                {canManage && (selection === 'new' || record) && (
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {record
                                    ? 'Edit classification'
                                    : 'New classification'}
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <Form
                                key={selection}
                                action={record ? update(record.id) : store()}
                                onSuccess={() => setSelection(null)}
                                options={{ preserveScroll: true }}
                                className="grid gap-4"
                            >
                                {({ errors, processing }) => (
                                    <>
                                        {record ? (
                                            <p className="text-sm text-muted-foreground">
                                                {record.code}
                                            </p>
                                        ) : (
                                            <ConfigurationInput
                                                name="code"
                                                label="Code"
                                                maxLength={20}
                                                required
                                                error={errors.code}
                                            />
                                        )}
                                        <ConfigurationInput
                                            name="name"
                                            label="Name"
                                            defaultValue={record?.name}
                                            maxLength={255}
                                            required
                                            error={errors.name}
                                        />
                                        <ConfigurationSelect
                                            name="is_active"
                                            label="Status"
                                            value={
                                                record?.is_active === false
                                                    ? '0'
                                                    : '1'
                                            }
                                            options={{
                                                '1': 'Active',
                                                '0': 'Inactive',
                                            }}
                                            error={errors.is_active}
                                        />
                                        <div className="flex flex-wrap gap-2">
                                            <Button
                                                type="submit"
                                                disabled={processing}
                                            >
                                                Save classification
                                            </Button>
                                            <Button
                                                type="button"
                                                variant="outline"
                                                onClick={() =>
                                                    setSelection(null)
                                                }
                                            >
                                                Cancel
                                            </Button>
                                        </div>
                                    </>
                                )}
                            </Form>
                        </CardContent>
                    </Card>
                )}
            </div>
        </AppLayout>
    );
}
