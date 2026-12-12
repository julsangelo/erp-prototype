import { Form, Link } from '@inertiajs/react';
import { PageHeader } from '@/components/inventory/shared';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
    AlertDialogTrigger,
} from '@/components/ui/alert-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { show as payrollGroup } from '@/routes/hr/payroll-groups';
import { lock, prepare } from '@/routes/hr/payroll-groups/periods';
import { index as timekeeping } from '@/routes/hr/timekeeping';
import type { DayInput } from './index';

type CutoffProps = {
    group: { id: number; name: string };
    period: {
        id: number;
        cutoff_start: string;
        cutoff_end: string;
        locked_at: string | null;
        night_starts_at: string | null;
        night_ends_at: string | null;
    };
    checklist: {
        ready: boolean;
        legacy?: boolean;
        revision: string;
        days: {
            employee_id: number;
            employee_number: string;
            name: string;
            work_date: string;
            input: DayInput;
            blockers: string[];
        }[];
    };
};

export default function Cutoff({ group, period, checklist }: CutoffProps) {
    const parameters = { payrollGroup: group.id, period: period.id };

    return (
        <AppLayout
            title="Cutoff review"
            breadcrumbs={[
                { label: 'Human Resources' },
                { label: group.name, href: payrollGroup.url(group.id) },
                { label: 'Cutoff review' },
            ]}
        >
            <PageHeader title="Cutoff review" />
            <Card>
                <CardHeader>
                    <CardTitle>
                        {group.name} · {period.cutoff_start} to{' '}
                        {period.cutoff_end}
                    </CardTitle>
                </CardHeader>
                <CardContent className="grid gap-4">
                    <div className="flex flex-wrap items-center gap-2">
                        <Badge variant="outline">
                            {period.locked_at
                                ? 'Locked'
                                : checklist.ready
                                  ? 'Ready to lock'
                                  : 'Review required'}
                        </Badge>
                        <Button asChild variant="outline" size="sm">
                            <Link href={timekeeping()}>Daily review</Link>
                        </Button>
                    </div>
                    {!period.locked_at && (
                        <Form
                            action={prepare(parameters)}
                            options={{ preserveScroll: true }}
                            className="grid gap-3"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <div className="flex flex-wrap items-end gap-3">
                                        <div className="grid gap-2">
                                            <Label htmlFor="night-start">
                                                Night starts (optional)
                                            </Label>
                                            <Input
                                                id="night-start"
                                                name="night_starts_at"
                                                type="time"
                                                defaultValue={period.night_starts_at?.slice(
                                                    0,
                                                    5,
                                                )}
                                            />
                                        </div>
                                        <div className="grid gap-2">
                                            <Label htmlFor="night-end">
                                                Night ends (optional)
                                            </Label>
                                            <Input
                                                id="night-end"
                                                name="night_ends_at"
                                                type="time"
                                                defaultValue={period.night_ends_at?.slice(
                                                    0,
                                                    5,
                                                )}
                                            />
                                        </div>
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            Refresh daily records
                                        </Button>
                                    </div>
                                    {Object.values(errors).map((error) => (
                                        <p
                                            key={error}
                                            role="alert"
                                            className="text-sm text-destructive"
                                        >
                                            {error}
                                        </p>
                                    ))}
                                </>
                            )}
                        </Form>
                    )}
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Employee</TableHead>
                                <TableHead>Work date</TableHead>
                                <TableHead>Credited</TableHead>
                                <TableHead>Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {checklist.days.map((day) => (
                                <TableRow
                                    key={day.employee_id + '/' + day.work_date}
                                >
                                    <TableCell>
                                        {day.employee_number} · {day.name}
                                    </TableCell>
                                    <TableCell>{day.work_date}</TableCell>
                                    <TableCell>
                                        {day.input.summary.credited_minutes} min
                                    </TableCell>
                                    <TableCell>
                                        <div className="flex flex-wrap gap-1">
                                            {day.blockers.length > 0 ? (
                                                day.blockers.map((blocker) => (
                                                    <Badge
                                                        key={blocker}
                                                        variant="outline"
                                                    >
                                                        {blocker}
                                                    </Badge>
                                                ))
                                            ) : (
                                                <Badge>Reviewed</Badge>
                                            )}
                                        </div>
                                    </TableCell>
                                </TableRow>
                            ))}
                            {checklist.days.length === 0 && (
                                <TableRow>
                                    <TableCell colSpan={4}>
                                        {checklist.legacy
                                            ? 'This cutoff was locked before timekeeping snapshots were introduced.'
                                            : 'No employee inputs in this cutoff.'}
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                    {!period.locked_at && checklist.ready && (
                        <AlertDialog>
                            <AlertDialogTrigger asChild>
                                <Button className="justify-self-start">
                                    Lock cutoff
                                </Button>
                            </AlertDialogTrigger>
                            <AlertDialogContent>
                                <AlertDialogHeader>
                                    <AlertDialogTitle>
                                        Lock payroll cutoff?
                                    </AlertDialogTitle>
                                    <AlertDialogDescription>
                                        Reviewed inputs will be saved. Later
                                        corrections will be recorded as
                                        supplemental adjustments.
                                    </AlertDialogDescription>
                                </AlertDialogHeader>
                                <Form action={lock(parameters)}>
                                    {({ errors, processing }) => (
                                        <>
                                            <input
                                                type="hidden"
                                                name="revision"
                                                value={checklist.revision}
                                            />
                                            {errors.revision && (
                                                <p
                                                    role="alert"
                                                    className="text-sm text-destructive"
                                                >
                                                    {errors.revision}
                                                </p>
                                            )}
                                            <AlertDialogFooter>
                                                <AlertDialogCancel>
                                                    Cancel
                                                </AlertDialogCancel>
                                                <Button
                                                    type="submit"
                                                    disabled={processing}
                                                >
                                                    Lock cutoff
                                                </Button>
                                            </AlertDialogFooter>
                                        </>
                                    )}
                                </Form>
                            </AlertDialogContent>
                        </AlertDialog>
                    )}
                </CardContent>
            </Card>
        </AppLayout>
    );
}
