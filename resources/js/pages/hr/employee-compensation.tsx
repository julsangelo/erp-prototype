import { Form, Link } from '@inertiajs/react';
import { PageHeader } from '@/components/inventory/shared';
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
import { formatDecimal, parseDecimal } from '@/lib/decimal';
import { useCan } from '@/lib/permissions';
import { index } from '@/routes/hr/compensation';
import { show, store } from '@/routes/hr/employees/compensation';
import {
    ConfigurationInput,
    ConfigurationSelect,
} from './configuration-fields';
import {
    AffectedPeriods,
    EffectiveDateFilter,
} from './employment-history-fields';
import type {
    AffectedPeriod,
    EmployeeIdentity,
} from './employment-history-fields';

type CompensationRevision = {
    id: number;
    effective_from: string;
    pay_basis: string;
    basic_rate: string;
    currency: string;
    change_reason: string;
    created_by: number | null;
    recorded_at: string | null;
};

export default function EmployeeCompensation({
    record: employee,
    asOf,
    currentId,
    history,
    payBases,
    affectedPeriods,
}: {
    record: EmployeeIdentity;
    asOf: string;
    currentId?: number | null;
    history?: CompensationRevision[];
    payBases: Record<string, string>;
    affectedPeriods: AffectedPeriod[];
}) {
    const can = useCan();

    return (
        <AppLayout
            title="Compensation"
            breadcrumbs={[
                { label: 'Human Resources' },
                { label: 'Compensation', href: index.url() },
                { label: employee.name },
            ]}
        >
            <PageHeader
                title="Compensation"
                subtitle={employee.name}
                actions={
                    <Button asChild variant="outline">
                        <Link href={index()}>Employee compensation</Link>
                    </Button>
                }
            />
            <AffectedPeriods periods={affectedPeriods} />
            {history && (
                <Card>
                    <CardHeader>
                        <CardTitle>Compensation history</CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-4">
                        <EffectiveDateFilter
                            action={show(employee.id)}
                            date={asOf}
                        />
                        {!currentId && (
                            <p className="text-sm text-muted-foreground">
                                No rate applies on {asOf}.
                            </p>
                        )}
                        {history.length > 0 && (
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead scope="col">
                                            Effective from
                                        </TableHead>
                                        <TableHead scope="col">
                                            Pay basis
                                        </TableHead>
                                        <TableHead scope="col">
                                            Basic rate
                                        </TableHead>
                                        <TableHead scope="col">
                                            Reason
                                        </TableHead>
                                        <TableHead scope="col">
                                            Recorded
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {history.map((row) => {
                                        const rate = parseDecimal(
                                            row.basic_rate,
                                        );

                                        return (
                                            <TableRow key={row.id}>
                                                <TableCell>
                                                    {row.effective_from}
                                                    {row.id === currentId && (
                                                        <Badge
                                                            className="ml-2"
                                                            variant="secondary"
                                                        >
                                                            Applies on {asOf}
                                                        </Badge>
                                                    )}
                                                </TableCell>
                                                <TableCell>
                                                    {payBases[row.pay_basis]}
                                                </TableCell>
                                                <TableCell className="tabular-nums">
                                                    {row.currency}{' '}
                                                    {rate
                                                        ? formatDecimal(rate)
                                                        : row.basic_rate}
                                                </TableCell>
                                                <TableCell className="max-w-sm break-words whitespace-normal">
                                                    {row.change_reason}
                                                </TableCell>
                                                <TableCell>
                                                    {row.recorded_at?.slice(
                                                        0,
                                                        10,
                                                    ) ?? '—'}
                                                    {row.created_by !==
                                                        null && (
                                                        <div className="text-xs text-muted-foreground">
                                                            User #
                                                            {row.created_by}
                                                        </div>
                                                    )}
                                                </TableCell>
                                            </TableRow>
                                        );
                                    })}
                                </TableBody>
                            </Table>
                        )}
                    </CardContent>
                </Card>
            )}
            {can('hr.payroll.compensation.manage') && (
                <Card className="max-w-3xl">
                    <CardHeader>
                        <CardTitle>Record a compensation change</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <Form
                            key={asOf}
                            action={store(employee.id)}
                            resetOnSuccess
                            className="grid gap-4 sm:grid-cols-2"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <ConfigurationInput
                                        name="effective_from"
                                        label="Effective from"
                                        type="date"
                                        required
                                        defaultValue={asOf}
                                        error={errors.effective_from}
                                    />
                                    <ConfigurationSelect
                                        name="pay_basis"
                                        label="Pay basis"
                                        options={payBases}
                                        error={errors.pay_basis}
                                    />
                                    <ConfigurationInput
                                        name="basic_rate"
                                        label="Basic rate (PHP)"
                                        inputMode="decimal"
                                        maxLength={19}
                                        required
                                        error={errors.basic_rate}
                                    />
                                    <ConfigurationInput
                                        name="change_reason"
                                        label="Change reason"
                                        maxLength={500}
                                        required
                                        error={errors.change_reason}
                                    />
                                    <div className="sm:col-span-2">
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            Record compensation
                                        </Button>
                                    </div>
                                </>
                            )}
                        </Form>
                    </CardContent>
                </Card>
            )}
        </AppLayout>
    );
}
