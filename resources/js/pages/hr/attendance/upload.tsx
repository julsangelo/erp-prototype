import { Form, Link } from '@inertiajs/react';
import { PageHeader } from '@/components/inventory/shared';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { useCan } from '@/lib/permissions';
import { index, preview } from '@/routes/hr/attendance';

export default function AttendanceUpload({
    defaultTimezone,
}: {
    defaultTimezone: string;
}) {
    const can = useCan();

    return (
        <AppLayout
            title="Import attendance"
            breadcrumbs={[
                { label: 'Human Resources' },
                { label: 'Import attendance' },
            ]}
        >
            <PageHeader title="Import attendance" />
            <Card className="max-w-3xl">
                <CardContent>
                    <Form action={preview()} className="grid gap-4">
                        {({ errors, processing }) => (
                            <>
                                <p className="text-sm text-muted-foreground">
                                    Upload a UTF-8 CSV with employee_no,
                                    work_date, clock_in, and clock_out columns.
                                    Limit 500 data rows and 512 KB.
                                </p>
                                <div className="grid gap-2">
                                    <Label htmlFor="attendance-file">
                                        Attendance CSV
                                    </Label>
                                    <Input
                                        id="attendance-file"
                                        type="file"
                                        name="file"
                                        accept=".csv,text/csv"
                                        required
                                        aria-invalid={!!errors.file}
                                    />
                                    {errors.file && (
                                        <p
                                            role="alert"
                                            className="text-sm text-destructive"
                                        >
                                            {errors.file}
                                        </p>
                                    )}
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="attendance-timezone">
                                        Import timezone
                                    </Label>
                                    <Input
                                        id="attendance-timezone"
                                        name="timezone"
                                        defaultValue={defaultTimezone}
                                        maxLength={64}
                                        required
                                        aria-invalid={!!errors.timezone}
                                        aria-describedby="timezone-hint"
                                    />
                                    <p
                                        id="timezone-hint"
                                        className="text-sm text-muted-foreground"
                                    >
                                        Use an IANA timezone such as
                                        Asia/Manila. It defines the work date
                                        and interprets punches without an
                                        offset. Use YYYY-MM-DD HH:MM[:SS] and
                                        include the next date for an overnight
                                        clock-out.
                                    </p>
                                    {errors.timezone && (
                                        <p
                                            role="alert"
                                            className="text-sm text-destructive"
                                        >
                                            {errors.timezone}
                                        </p>
                                    )}
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    <Button type="submit" disabled={processing}>
                                        {processing
                                            ? 'Validating…'
                                            : 'Validate and preview'}
                                    </Button>
                                    {can('hr.timekeeping.view') && (
                                        <Button asChild variant="outline">
                                            <Link href={index()}>
                                                Attendance records
                                            </Link>
                                        </Button>
                                    )}
                                </div>
                            </>
                        )}
                    </Form>
                </CardContent>
            </Card>
        </AppLayout>
    );
}
