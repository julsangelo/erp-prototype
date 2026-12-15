import { Link } from '@inertiajs/react';
import { PageHeader, PageNav } from '@/components/inventory/shared';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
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
import { create, index, show } from '@/routes/hr/payroll-runs';
import type { Paginator } from '@/types/inventory';
import type { PayrollRun } from './types';

export default function PayrollRuns({
    runs,
    types,
}: {
    runs: Paginator<PayrollRun>;
    types: Record<string, string>;
}) {
    const can = useCan();

    return (
        <AppLayout
            title="Payroll runs"
            breadcrumbs={[
                { label: 'Human Resources' },
                { label: 'Payroll runs' },
            ]}
        >
            <PageHeader
                title="Payroll runs"
                actions={
                    can('hr.payroll.runs.manage') && (
                        <Button asChild>
                            <Link href={create()}>New payroll run</Link>
                        </Button>
                    )
                }
            />
            <Card>
                <CardContent className="grid gap-4">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                {[
                                    'Run',
                                    'Payroll group',
                                    'Cutoff',
                                    'Pay date',
                                    'Type',
                                    'State',
                                ].map((label) => (
                                    <TableHead key={label} scope="col">
                                        {label}
                                    </TableHead>
                                ))}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {runs.data.map((run) => (
                                <TableRow key={run.id}>
                                    <TableCell>
                                        <Link
                                            className="font-medium underline-offset-4 hover:underline"
                                            href={show(run.id)}
                                        >
                                            Run #{run.id}
                                        </Link>
                                    </TableCell>
                                    <TableCell>{run.group.name}</TableCell>
                                    <TableCell>
                                        {run.cutoff_start} to {run.cutoff_end}
                                    </TableCell>
                                    <TableCell>{run.pay_date}</TableCell>
                                    <TableCell>{types[run.run_type]}</TableCell>
                                    <TableCell>
                                        <Badge
                                            variant={
                                                run.state === 'draft'
                                                    ? 'outline'
                                                    : 'secondary'
                                            }
                                        >
                                            {run.state === 'draft'
                                                ? 'Draft'
                                                : 'Calculated'}
                                        </Badge>
                                    </TableCell>
                                </TableRow>
                            ))}
                            {runs.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={6}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        No payroll runs yet.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                    <PageNav
                        data={runs}
                        noun="payroll runs"
                        href={(page) => index.url({ query: { page } })}
                    />
                </CardContent>
            </Card>
        </AppLayout>
    );
}
