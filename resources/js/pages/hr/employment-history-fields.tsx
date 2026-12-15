import { Form } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { ConfigurationInput } from './configuration-fields';

export type EmployeeIdentity = {
    id: number;
    name: string;
    employee_number: string;
};

export type AffectedPeriod = {
    id: number;
    group: string;
    start: string;
    end: string;
};

export function EffectiveDateFilter({
    action,
    date,
    label = 'As of',
}: {
    action: { url: string; method: 'get' };
    date: string;
    label?: string;
}) {
    return (
        <Form
            key={date}
            action={action}
            className="flex flex-wrap items-end gap-3"
        >
            {({ errors, processing }) => (
                <>
                    <ConfigurationInput
                        label={label}
                        name="as_of"
                        type="date"
                        required
                        defaultValue={date}
                        error={errors.as_of}
                    />
                    <Button
                        type="submit"
                        variant="outline"
                        disabled={processing}
                    >
                        View date
                    </Button>
                </>
            )}
        </Form>
    );
}

export function AffectedPeriods({ periods }: { periods: AffectedPeriod[] }) {
    if (periods.length === 0) {
        return null;
    }

    return (
        <Card>
            <CardHeader>
                <CardTitle>Payroll periods to review</CardTitle>
            </CardHeader>
            <CardContent>
                <ul className="grid gap-2 text-sm">
                    {periods.map(({ id, group, start, end }) => (
                        <li key={id}>
                            {group} · {start} to {end}
                        </li>
                    ))}
                </ul>
            </CardContent>
        </Card>
    );
}
