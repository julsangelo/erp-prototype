import { Form, Link } from '@inertiajs/react';
import { useState } from 'react';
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
import { index, show, store, update } from '@/routes/hr/holiday-calendars';
import { index as schedules } from '@/routes/hr/work-schedules';
import type { Paginator } from '@/types/inventory';
import {
    ConfigurationInput,
    ConfigurationSelect,
} from './configuration-fields';

type Worksite = { id: number; code: string; name: string };
type HolidayRow = {
    id: number;
    worksite_id: number | null;
    worksite: Worksite | null;
    date: string;
    label: string;
    classification: string;
    is_active: boolean;
};
type Holiday = HolidayRow & { source: string; reference: string | null };

export default function HolidayCalendars({
    entries,
    entry,
    worksites,
}: {
    entries: Paginator<HolidayRow>;
    entry: Holiday | null;
    worksites: Worksite[];
}) {
    const canManage = useCan()('hr.schedules.manage');
    const [adding, setAdding] = useState(false);

    return (
        <AppLayout
            title="Holiday calendars"
            breadcrumbs={[
                { label: 'Human Resources' },
                { label: 'Holiday calendars' },
            ]}
        >
            <PageHeader
                title="Holiday calendars"
                actions={
                    <div className="flex flex-wrap gap-2">
                        <Button asChild variant="outline">
                            <Link href={schedules()}>Work schedules</Link>
                        </Button>
                        {canManage && (
                            <Button onClick={() => setAdding(true)}>
                                Add holiday
                            </Button>
                        )}
                    </div>
                }
            />
            <div className="grid items-start gap-6 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                <Card>
                    <CardContent className="grid gap-4">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Date</TableHead>
                                    <TableHead>Holiday</TableHead>
                                    <TableHead>Calendar</TableHead>
                                    <TableHead>Status</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {entries.data.map((row) => (
                                    <TableRow
                                        key={row.id}
                                        data-state={
                                            entry?.id === row.id && !adding
                                                ? 'selected'
                                                : undefined
                                        }
                                    >
                                        <TableCell>{row.date}</TableCell>
                                        <TableCell>
                                            <Button
                                                variant="link"
                                                className="h-auto p-0"
                                                asChild
                                            >
                                                <Link
                                                    href={show(row.id, {
                                                        query: {
                                                            page: entries.current_page,
                                                        },
                                                    })}
                                                    onClick={() =>
                                                        setAdding(false)
                                                    }
                                                >
                                                    {row.label}
                                                </Link>
                                            </Button>
                                            <div className="text-xs text-muted-foreground">
                                                {row.classification}
                                            </div>
                                        </TableCell>
                                        <TableCell>
                                            {calendarLabel(row)}
                                        </TableCell>
                                        <TableCell>
                                            <Badge
                                                variant={
                                                    row.is_active
                                                        ? 'default'
                                                        : 'secondary'
                                                }
                                            >
                                                {row.is_active
                                                    ? 'Active'
                                                    : 'Inactive'}
                                            </Badge>
                                        </TableCell>
                                    </TableRow>
                                ))}
                                {!entries.data.length && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={4}
                                            className="py-6 text-center text-muted-foreground"
                                        >
                                            No holidays configured.
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                        <PageNav
                            data={entries}
                            noun="holidays"
                            href={(page) =>
                                entry
                                    ? show.url(entry.id, { query: { page } })
                                    : index.url({ query: { page } })
                            }
                        />
                    </CardContent>
                </Card>
                {(adding || entry) && (
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {adding ? 'Add holiday' : entry?.label}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="grid gap-4">
                            {canManage ? (
                                <HolidayForm
                                    key={adding ? 'new' : entry?.id}
                                    entry={adding ? null : entry}
                                    worksites={worksites}
                                    onSaved={() => setAdding(false)}
                                />
                            ) : (
                                entry && (
                                    <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 text-sm">
                                        <dt className="font-medium">Date</dt>
                                        <dd>{entry.date}</dd>
                                        <dt className="font-medium">
                                            Calendar
                                        </dt>
                                        <dd>{calendarLabel(entry)}</dd>
                                        <dt className="font-medium">
                                            Classification
                                        </dt>
                                        <dd>{entry.classification}</dd>
                                        <dt className="font-medium">Source</dt>
                                        <dd>{entry.source}</dd>
                                        <dt className="font-medium">
                                            Reference
                                        </dt>
                                        <dd className="wrap-anywhere">
                                            {entry.reference || '—'}
                                        </dd>
                                    </dl>
                                )
                            )}
                            {adding && (
                                <Button
                                    variant="outline"
                                    className="justify-self-start"
                                    onClick={() => setAdding(false)}
                                >
                                    Cancel
                                </Button>
                            )}
                        </CardContent>
                    </Card>
                )}
            </div>
        </AppLayout>
    );
}

function calendarLabel(entry: HolidayRow) {
    return entry.worksite_id === null
        ? 'Company-wide'
        : (entry.worksite?.name ?? 'Worksite');
}

function HolidayForm({
    entry,
    worksites,
    onSaved,
}: {
    entry: Holiday | null;
    worksites: Worksite[];
    onSaved: () => void;
}) {
    return (
        <Form
            className="grid gap-4"
            action={entry ? update(entry.id) : store()}
            transform={(data) => ({
                ...data,
                worksite_id:
                    data.worksite_id === 'unset' ? null : data.worksite_id,
            })}
            onSuccess={onSaved}
        >
            {({ errors, processing }) => (
                <>
                    <ConfigurationSelect
                        name="worksite_id"
                        label="Calendar"
                        value={entry?.worksite_id?.toString()}
                        allowUnset
                        unsetLabel="Company-wide"
                        options={Object.fromEntries(
                            worksites.map((site) => [
                                site.id,
                                site.code + ' · ' + site.name,
                            ]),
                        )}
                        error={errors.worksite_id}
                    />
                    <ConfigurationInput
                        name="date"
                        label="Holiday date"
                        type="date"
                        defaultValue={entry?.date}
                        error={errors.date}
                        required
                    />
                    <ConfigurationInput
                        name="label"
                        label="Holiday name"
                        defaultValue={entry?.label}
                        error={errors.label}
                        maxLength={255}
                        required
                    />
                    <ConfigurationInput
                        name="classification"
                        label="Classification"
                        defaultValue={entry?.classification}
                        error={errors.classification}
                        maxLength={255}
                        required
                    />
                    <ConfigurationInput
                        name="source"
                        label="Source"
                        defaultValue={entry?.source}
                        error={errors.source}
                        maxLength={255}
                        required
                    />
                    <ConfigurationInput
                        name="reference"
                        label="Reference number or URL"
                        defaultValue={entry?.reference ?? ''}
                        error={errors.reference}
                        maxLength={1000}
                    />
                    <ConfigurationSelect
                        name="is_active"
                        label="Status"
                        options={{ '1': 'Active', '0': 'Inactive' }}
                        value={entry?.is_active === false ? '0' : '1'}
                        error={errors.is_active}
                    />
                    <Button
                        type="submit"
                        className="justify-self-start"
                        disabled={processing}
                    >
                        Save holiday
                    </Button>
                </>
            )}
        </Form>
    );
}
