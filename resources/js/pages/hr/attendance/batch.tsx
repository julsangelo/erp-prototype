import { Form, Link } from '@inertiajs/react';
import { PageHeader } from '@/components/inventory/shared';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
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
import { confirm, create, index } from '@/routes/hr/attendance';

type Row = {
    line: number;
    status: 'valid' | 'duplicate' | 'rejected';
    reason: string | null;
    source: {
        employee_no: string;
        work_date: string;
        clock_in: string;
        clock_out: string;
    } | null;
    clock_in_at: string | null;
    clock_out_at: string | null;
};

export default function AttendanceBatch({
    batch,
    summary,
    rows,
}: {
    batch: {
        id: number;
        source_name: string;
        timezone: string;
        confirmed_at: string | null;
    };
    summary: Record<Row['status'], number>;
    rows: Row[];
}) {
    const can = useCan();
    const excluded = summary.duplicate + summary.rejected;
    const title = batch.confirmed_at
        ? 'Attendance import results'
        : 'Review attendance import';

    return (
        <AppLayout
            title={title}
            breadcrumbs={[{ label: 'Human Resources' }, { label: title }]}
        >
            <PageHeader title={title} />
            <Card>
                <CardContent className="grid gap-4">
                    <div className="grid gap-2">
                        <p className="font-medium break-all">
                            {batch.source_name}
                        </p>
                        <p className="text-sm text-muted-foreground">
                            Import timezone {batch.timezone}
                        </p>
                        <div className="flex flex-wrap gap-2">
                            <Badge>
                                {summary.valid}{' '}
                                {batch.confirmed_at ? 'imported' : 'valid'}
                            </Badge>
                            <Badge variant="secondary">
                                {summary.duplicate} duplicate
                            </Badge>
                            <Badge variant="outline">
                                {summary.rejected} rejected
                            </Badge>
                        </div>
                    </div>
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Line</TableHead>
                                <TableHead>Employee no.</TableHead>
                                <TableHead>Work date</TableHead>
                                <TableHead>Source clock-in</TableHead>
                                <TableHead>Source clock-out</TableHead>
                                <TableHead>Clock-in / out (UTC)</TableHead>
                                <TableHead>Result</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.map((row) => (
                                <TableRow key={row.line}>
                                    <TableCell>{row.line}</TableCell>
                                    <TableCell className="max-w-48 truncate">
                                        {row.source?.employee_no}
                                    </TableCell>
                                    <TableCell className="max-w-40 truncate">
                                        {row.source?.work_date}
                                    </TableCell>
                                    <TableCell className="max-w-52 truncate">
                                        {row.source?.clock_in}
                                    </TableCell>
                                    <TableCell className="max-w-52 truncate">
                                        {row.source?.clock_out}
                                    </TableCell>
                                    <TableCell>
                                        <div>{row.clock_in_at}</div>
                                        <div>{row.clock_out_at}</div>
                                    </TableCell>
                                    <TableCell className="min-w-48 whitespace-normal">
                                        <span className="capitalize">
                                            {row.status === 'valid' &&
                                            batch.confirmed_at
                                                ? 'imported'
                                                : row.status}
                                        </span>
                                        {row.reason && (
                                            <p className="text-sm text-muted-foreground">
                                                {row.reason}
                                            </p>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                    {!batch.confirmed_at && summary.valid > 0 && (
                        <Form
                            action={confirm(batch.id)}
                            className="grid justify-items-start gap-3"
                        >
                            {({ errors, processing }) => (
                                <>
                                    {excluded > 0 && (
                                        <div className="flex items-center gap-3">
                                            <Switch
                                                id="acknowledge-excluded"
                                                name="acknowledge_excluded"
                                            />
                                            <Label htmlFor="acknowledge-excluded">
                                                I reviewed the {excluded}{' '}
                                                excluded rows and want to import
                                                only the valid rows.
                                            </Label>
                                        </div>
                                    )}
                                    {(errors.batch ??
                                        errors.acknowledge_excluded) && (
                                        <p
                                            role="alert"
                                            className="text-sm text-destructive"
                                        >
                                            {errors.batch ??
                                                errors.acknowledge_excluded}
                                        </p>
                                    )}
                                    <Button type="submit" disabled={processing}>
                                        {processing
                                            ? 'Importing…'
                                            : 'Confirm import'}
                                    </Button>
                                </>
                            )}
                        </Form>
                    )}
                    {batch.confirmed_at && (
                        <p role="status" className="text-sm">
                            Raw punches recorded for {summary.valid} rows.
                        </p>
                    )}
                    <div className="flex flex-wrap gap-2">
                        <Button asChild variant="outline">
                            <Link href={create()}>Validate another CSV</Link>
                        </Button>
                        {can('hr.timekeeping.view') && (
                            <Button asChild variant="outline">
                                <Link href={index()}>Attendance records</Link>
                            </Button>
                        )}
                    </div>
                </CardContent>
            </Card>
        </AppLayout>
    );
}
