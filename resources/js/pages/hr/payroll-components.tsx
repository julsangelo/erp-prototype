import { Form, Link } from '@inertiajs/react';
import { PageHeader, PageNav } from '@/components/inventory/shared';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { index, show, store, update } from '@/routes/hr/payroll-components';
import type { Paginator } from '@/types/inventory';
import {
    ConfigurationInput,
    ConfigurationSelect,
} from './configuration-fields';

type Component = {
    id: number;
    code: string;
    label: string;
    category: string;
    classification: string;
    calculation_mode: string;
    value: string | null;
    tax_treatment: string;
    contribution_treatment: string;
    contribution_scheme: string | null;
    effective_from: string;
    effective_until: string | null;
    is_active: boolean;
};

type Options = Record<
    | 'category'
    | 'classification'
    | 'calculation_mode'
    | 'tax_treatment'
    | 'contribution_treatment'
    | 'contribution_scheme',
    Record<string, string>
>;

export default function PayrollComponents({
    components,
    component,
    options,
}: {
    components: Paginator<Component>;
    component: Component | null;
    options: Options;
}) {
    return (
        <AppLayout
            title="Payroll components"
            breadcrumbs={[
                { label: 'Human Resources' },
                { label: 'Payroll components', href: index.url() },
            ]}
        >
            <PageHeader
                title="Payroll components"
                actions={
                    component && (
                        <Button asChild variant="outline">
                            <Link href={index()}>New component version</Link>
                        </Button>
                    )
                }
            />
            <div className="grid items-start gap-6 xl:grid-cols-[minmax(0,3fr)_minmax(22rem,2fr)]">
                <Card>
                    <CardContent className="grid gap-4">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    {[
                                        'Component',
                                        'Classification',
                                        'Effective interval',
                                        'Status',
                                    ].map((label) => (
                                        <TableHead key={label} scope="col">
                                            {label}
                                        </TableHead>
                                    ))}
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {components.data.map((row) => (
                                    <TableRow key={row.id}>
                                        <TableCell>
                                            <Link
                                                href={show(row.id, {
                                                    query: {
                                                        page: components.current_page,
                                                    },
                                                })}
                                                aria-current={
                                                    component?.id === row.id
                                                        ? 'page'
                                                        : undefined
                                                }
                                                className="font-medium underline-offset-4 hover:underline"
                                            >
                                                {row.label}
                                            </Link>
                                            <div className="text-xs text-muted-foreground">
                                                {row.code}
                                            </div>
                                        </TableCell>
                                        <TableCell>
                                            {
                                                options.classification[
                                                    row.classification
                                                ]
                                            }
                                        </TableCell>
                                        <TableCell>
                                            {row.effective_from} to{' '}
                                            {row.effective_until ?? 'open'}
                                        </TableCell>
                                        <TableCell>
                                            <Badge variant="outline">
                                                {row.is_active
                                                    ? 'Active'
                                                    : 'Inactive'}
                                            </Badge>
                                        </TableCell>
                                    </TableRow>
                                ))}
                                {components.data.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={4}
                                            className="py-8 text-center text-muted-foreground"
                                        >
                                            No payroll components configured.
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                        <PageNav
                            data={components}
                            noun="component versions"
                            href={(page) =>
                                component
                                    ? show.url(component.id, {
                                          query: { page },
                                      })
                                    : index.url({ query: { page } })
                            }
                        />
                    </CardContent>
                </Card>
                <ComponentForm
                    key={component?.id ?? 'new'}
                    component={component}
                    options={options}
                />
            </div>
        </AppLayout>
    );
}

function ComponentForm({
    component,
    options,
}: {
    component: Component | null;
    options: Options;
}) {
    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    {component
                        ? 'Edit component version'
                        : 'New component version'}
                </CardTitle>
                <CardDescription>
                    {component
                        ? component.code +
                          ' · ' +
                          options.category[component.category] +
                          ' · ' +
                          options.classification[component.classification]
                        : 'Reuse a code for a new effective interval. Versions of the same code must use the same category.'}
                </CardDescription>
            </CardHeader>
            <CardContent>
                <Form
                    action={component ? update(component.id) : store()}
                    className="grid gap-4"
                    options={{ preserveScroll: true }}
                    transform={(data) => ({
                        ...data,
                        contribution_scheme:
                            data.contribution_scheme === 'unset'
                                ? null
                                : data.contribution_scheme,
                    })}
                >
                    {({ errors, processing }) => (
                        <>
                            {!component && (
                                <>
                                    <ConfigurationInput
                                        name="code"
                                        label="Code"
                                        required
                                        maxLength={32}
                                        error={errors.code}
                                    />
                                    <ConfigurationSelect
                                        name="category"
                                        label="Category"
                                        options={options.category}
                                        error={errors.category}
                                    />
                                </>
                            )}
                            <ConfigurationInput
                                name="label"
                                label="Label"
                                defaultValue={component?.label}
                                required
                                maxLength={255}
                                error={errors.label}
                            />
                            <div className="grid gap-4 sm:grid-cols-2">
                                <ConfigurationSelect
                                    name="calculation_mode"
                                    label="Calculation mode"
                                    options={options.calculation_mode}
                                    value={component?.calculation_mode}
                                    error={errors.calculation_mode}
                                />
                                <ConfigurationInput
                                    name="value"
                                    label="Configured amount or rate"
                                    inputMode="decimal"
                                    maxLength={19}
                                    defaultValue={component?.value ?? ''}
                                    error={errors.value}
                                />
                            </div>
                            <p className="text-sm text-muted-foreground">
                                Statutory contribution components use the
                                applicable rule version. Leave their configured
                                amount or rate blank.
                            </p>
                            <ConfigurationSelect
                                name="tax_treatment"
                                label="Tax treatment"
                                value={component?.tax_treatment ?? 'unknown'}
                                options={options.tax_treatment}
                                error={errors.tax_treatment}
                            />
                            <ConfigurationSelect
                                name="contribution_treatment"
                                label="Contribution-basis treatment"
                                value={
                                    component?.contribution_treatment ??
                                    'unknown'
                                }
                                options={options.contribution_treatment}
                                error={errors.contribution_treatment}
                            />
                            <ConfigurationSelect
                                name="contribution_scheme"
                                label="Contribution scheme"
                                allowUnset
                                unsetLabel="No scheme"
                                value={component?.contribution_scheme}
                                options={options.contribution_scheme}
                                error={errors.contribution_scheme}
                            />
                            <div className="grid gap-4 sm:grid-cols-2">
                                <ConfigurationInput
                                    name="effective_from"
                                    label="Effective from"
                                    type="date"
                                    required
                                    defaultValue={component?.effective_from}
                                    error={errors.effective_from}
                                />
                                <ConfigurationInput
                                    name="effective_until"
                                    label="Effective through"
                                    type="date"
                                    defaultValue={
                                        component?.effective_until ?? ''
                                    }
                                    error={errors.effective_until}
                                />
                            </div>
                            <ConfigurationSelect
                                name="is_active"
                                label="Status"
                                options={{ '1': 'Active', '0': 'Inactive' }}
                                value={
                                    component?.is_active === false ? '0' : '1'
                                }
                                error={errors.is_active}
                            />
                            <Button
                                type="submit"
                                disabled={processing}
                                className="w-fit"
                            >
                                Save component
                            </Button>
                        </>
                    )}
                </Form>
            </CardContent>
        </Card>
    );
}
