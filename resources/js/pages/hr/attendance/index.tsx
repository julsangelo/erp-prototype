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
import { create, index, show } from '@/routes/hr/attendance';
import type { Paginator } from '@/types/inventory';

type Punch = {
    id: number;
    employee_number: string;
    work_date: string;
    clock_in_at: string;
    clock_out_at: string | null;
    exception: 'missing_clock_out' | null;
    correction_count: number;
};

export default function AttendanceIndex({
    punches,
}: {
    punches: Paginator<Punch>;
}) {
    const can = useCan();

    return (
        <AppLayout
            title="Attendance"
            breadcrumbs={[
                { label: 'Human Resources' },
                { label: 'Attendance' },
            ]}
        >
            <PageHeader title="Attendance" />
            <Card>
                <CardContent className="grid gap-4">
                    {can('hr.timekeeping.import') && (
                        <Button asChild className="justify-self-start">
                            <Link href={create()}>Import CSV</Link>
                        </Button>
                    )}
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Employee no.</TableHead>
                                <TableHead>Work date</TableHead>
                                <TableHead>Clock-in (UTC)</TableHead>
                                <TableHead>Clock-out (UTC)</TableHead>
                                <TableHead>Exception</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {punches.data.map((punch) => (
                                <TableRow key={punch.id}>
                                    <TableCell>
                                        <Button
                                            asChild
                                            variant="link"
                                            className="h-auto p-0"
                                        >
                                            <Link
                                                href={show(punch.id)}
                                                aria-label={
                                                    punch.employee_number +
                                                    ' on ' +
                                                    punch.work_date
                                                }
                                            >
                                                {punch.employee_number}
                                            </Link>
                                        </Button>
                                    </TableCell>
                                    <TableCell>{punch.work_date}</TableCell>
                                    <TableCell>{punch.clock_in_at}</TableCell>
                                    <TableCell>
                                        {punch.clock_out_at ?? 'Missing'}
                                    </TableCell>
                                    <TableCell>
                                        {punch.exception && (
                                            <Badge
                                                variant={
                                                    punch.correction_count
                                                        ? 'secondary'
                                                        : 'outline'
                                                }
                                            >
                                                {punch.correction_count
                                                    ? 'Resolved'
                                                    : 'Missing clock-out'}
                                            </Badge>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                            {punches.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={5}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        No attendance punches have been
                                        imported.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                    <PageNav
                        data={punches}
                        noun="punch records"
                        href={(page) => index.url({ query: { page } })}
                    />
                </CardContent>
            </Card>
        </AppLayout>
    );
}
