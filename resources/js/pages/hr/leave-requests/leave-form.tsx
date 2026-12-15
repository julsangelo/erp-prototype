import { Form } from '@inertiajs/react';
import { useState } from 'react';
import { FieldError } from '@/components/inventory/shared';
import { Button } from '@/components/ui/button';
import { store, update } from '@/routes/hr/leave-requests';
import {
    ConfigurationInput,
    ConfigurationSelect,
} from '../configuration-fields';

export type Option = { id: number; label: string };
export type HalfDay = { date: string; portion: 'first' | 'second' };
export type LeaveStatus =
    | 'draft'
    | 'submitted'
    | 'approved'
    | 'rejected'
    | 'cancelled';

export const statuses: Record<LeaveStatus, string> = {
    draft: 'Draft',
    submitted: 'Submitted',
    approved: 'Approved',
    rejected: 'Rejected',
    cancelled: 'Cancelled',
};

export type LeaveSummary = {
    id: number;
    employee_name: string;
    leave_type: string;
    starts_on: string;
    ends_on: string;
    status: LeaveStatus;
    duration_units: number | null;
};

export type LeaveDetail = LeaveSummary & {
    employee_id: number;
    leave_type_id: number;
    revision: number;
    half_days: HalfDay[];
};

function optionsById(options: Option[]) {
    return Object.fromEntries(options.map(({ id, label }) => [id, label]));
}

export const halfDayPortions = { first: 'First half', second: 'Second half' };

export default function LeaveForm({
    types,
    employees = [],
    leave,
}: {
    types: Option[];
    employees?: Option[];
    leave?: LeaveDetail;
}) {
    const [halfDayRows, setHalfDayRows] = useState(
        () => leave?.half_days.map((_, index) => index) ?? [],
    );
    const [nextRow, setNextRow] = useState(halfDayRows.length);

    return (
        <Form
            action={leave ? update(leave.id) : store()}
            errorBag="leaveDraft"
            className="grid gap-4"
        >
            {({ errors, processing }) => (
                <>
                    {leave ? (
                        <input
                            type="hidden"
                            name="revision"
                            value={leave.revision}
                        />
                    ) : (
                        <ConfigurationSelect
                            name="employee_id"
                            label="Employee"
                            options={optionsById(employees)}
                            error={errors.employee_id}
                        />
                    )}
                    <ConfigurationSelect
                        name="leave_type_id"
                        label="Leave type"
                        value={leave ? String(leave.leave_type_id) : undefined}
                        options={optionsById(types)}
                        error={errors.leave_type_id}
                    />
                    <div className="grid gap-4 sm:grid-cols-2">
                        <ConfigurationInput
                            name="starts_on"
                            label="First leave date"
                            type="date"
                            required
                            defaultValue={leave?.starts_on}
                            error={errors.starts_on}
                        />
                        <ConfigurationInput
                            name="ends_on"
                            label="Last leave date"
                            type="date"
                            required
                            defaultValue={leave?.ends_on}
                            error={errors.ends_on}
                        />
                    </div>
                    <fieldset className="grid gap-3">
                        <legend className="pb-2 text-sm font-medium">
                            Half-days
                        </legend>
                        {halfDayRows.map((row, index) => (
                            <div
                                key={row}
                                className="grid items-start gap-2 sm:grid-cols-[1fr_1fr_auto]"
                            >
                                <ConfigurationInput
                                    name={`half_days[${index}][date]`}
                                    label="Working date"
                                    type="date"
                                    required
                                    defaultValue={leave?.half_days[row]?.date}
                                    error={errors[`half_days.${index}.date`]}
                                />
                                <ConfigurationSelect
                                    name={`half_days[${index}][portion]`}
                                    label="Portion of shift"
                                    value={leave?.half_days[row]?.portion}
                                    options={halfDayPortions}
                                    error={errors[`half_days.${index}.portion`]}
                                />
                                <Button
                                    type="button"
                                    variant="outline"
                                    className="sm:mt-6"
                                    onClick={() =>
                                        setHalfDayRows(
                                            halfDayRows.filter(
                                                (id) => id !== row,
                                            ),
                                        )
                                    }
                                >
                                    Remove
                                </Button>
                            </div>
                        ))}
                        <FieldError message={errors.half_days} />
                        <Button
                            type="button"
                            variant="outline"
                            className="justify-self-start"
                            onClick={() => {
                                setHalfDayRows([...halfDayRows, nextRow]);
                                setNextRow(nextRow + 1);
                            }}
                        >
                            Add half-day
                        </Button>
                    </fieldset>
                    <FieldError
                        message={
                            errors.revision ??
                            errors.payroll ??
                            errors.status ??
                            errors.effective_on
                        }
                    />
                    <Button
                        type="submit"
                        disabled={processing}
                        className="justify-self-start"
                    >
                        {leave?.status === 'submitted'
                            ? 'Withdraw and save new revision'
                            : 'Save draft'}
                    </Button>
                </>
            )}
        </Form>
    );
}
