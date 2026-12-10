import { Link } from '@inertiajs/react';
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
import { index, show } from '@/routes/hr/leave-requests';
import type { Paginator } from '@/types/inventory';
import LeaveForm, { statuses } from './leave-form';
import type { LeaveSummary, Option } from './leave-form';

export default function LeaveRequests({
    requests,
    employees,
    types,
    tab,
}: {
    requests: Paginator<LeaveSummary>;
    employees: Option[];
    types: Option[];
    tab: 'all' | 'assigned';
}) {
    const can = useCan();
    const canRequest = can('hr.leave.request');

    return (
        <AppLayout
            title="Leave requests"
            breadcrumbs={[
                { label: 'Human Resources' },
                { label: 'Leave requests' },
            ]}
        >
            <PageHeader title="Leave requests" />
            <div
                className={
                    canRequest
                        ? 'grid items-start gap-6 xl:grid-cols-[minmax(0,2fr)_minmax(20rem,1fr)]'
                        : 'grid gap-6'
                }
            >
                <Card>
                    <CardContent className="grid gap-4">
                        {can('hr.leave.approve') && (
                            <nav
                                aria-label="Leave request views"
                                className="flex flex-wrap gap-2"
                            >
                                <Button
                                    asChild
                                    variant={
                                        tab === 'all' ? 'default' : 'outline'
                                    }
                                    size="sm"
                                >
                                    <Link
                                        href={index()}
                                        aria-current={
                                            tab === 'all' ? 'page' : undefined
                                        }
                                    >
                                        All visible requests
                                    </Link>
                                </Button>
                                <Button
                                    asChild
                                    variant={
                                        tab === 'assigned'
                                            ? 'default'
                                            : 'outline'
                                    }
                                    size="sm"
                                >
                                    <Link
                                        href={index({
                                            query: { tab: 'assigned' },
                                        })}
                                        aria-current={
                                            tab === 'assigned'
                                                ? 'page'
                                                : undefined
                                        }
                                    >
                                        Assigned to me
                                    </Link>
                                </Button>
                            </nav>
                        )}
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Employee</TableHead>
                                    <TableHead>Leave type</TableHead>
                                    <TableHead>Dates</TableHead>
                                    <TableHead>Status</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {requests.data.map((leave) => (
                                    <TableRow key={leave.id}>
                                        <TableCell>
                                            <Button
                                                asChild
                                                variant="link"
                                                className="h-auto p-0 text-left whitespace-normal"
                                            >
                                                <Link href={show(leave.id)}>
                                                    {leave.employee_name} · #
                                                    {leave.id}
                                                </Link>
                                            </Button>
                                        </TableCell>
                                        <TableCell>
                                            {leave.leave_type}
                                        </TableCell>
                                        <TableCell>
                                            {leave.starts_on} – {leave.ends_on}
                                        </TableCell>
                                        <TableCell>
                                            <Badge variant="outline">
                                                {statuses[leave.status]}
                                            </Badge>
                                        </TableCell>
                                    </TableRow>
                                ))}
                                {requests.data.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={4}
                                            className="py-8 text-center text-muted-foreground"
                                        >
                                            No leave requests to show.
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                        <PageNav
                            data={requests}
                            noun="requests"
                            href={(page) => index.url({ query: { page, tab } })}
                        />
                    </CardContent>
                </Card>
                {canRequest && (
                    <Card>
                        <CardHeader>
                            <CardTitle>New leave request</CardTitle>
                        </CardHeader>
                        <CardContent>
                            {employees.length > 0 && types.length > 0 ? (
                                <LeaveForm
                                    employees={employees}
                                    types={types}
                                />
                            ) : (
                                <p className="text-sm text-muted-foreground">
                                    An active employee and an active leave type
                                    are required.
                                </p>
                            )}
                        </CardContent>
                    </Card>
                )}
            </div>
        </AppLayout>
    );
}
