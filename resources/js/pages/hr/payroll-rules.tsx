import { Form, Link } from '@inertiajs/react';
import { useState } from 'react';
import { FieldError, PageHeader, PageNav } from '@/components/inventory/shared';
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
import {
    index,
    retire,
    show,
    store,
    update,
    verify,
} from '@/routes/hr/payroll-rules';
import type { Paginator } from '@/types/inventory';
import {
    ConfigurationInput,
    ConfigurationSelect,
} from './configuration-fields';

type VersionSummary = {
    id: number;
    agency: string;
    table_frequency: string;
    effective_from: string;
    effective_until: string;
    status: 'draft' | 'verified' | 'retired';
};

type Bracket = Record<string, string | null>;
type Treatment = {
    component_id: number;
    treatment: string;
    exemption_group?: string;
    annual_cap?: string;
};
type Version = VersionSummary & {
    revision: number;
    distribution: string;
    rounding_mode: string;
    rounding_scale: number;
    source_url: string | null;
    source_reference: string | null;
    source_published_on: string | null;
    source_effective_on: string | null;
    source_coverage_until: string | null;
    verified_at: string | null;
    verified_by: number | null;
    verification_notes: string | null;
    retired_at: string | null;
    retired_by: number | null;
    replaces_version_id: number | null;
    brackets: Bracket[];
    earning_treatments: Treatment[];
};
type Options = Record<
    'agencies' | 'basis' | 'frequencies' | 'distributions' | 'rounding',
    Record<string, string>
>;
type Earning = { id: number; label: string };

const statuses = { draft: 'Draft', verified: 'Verified', retired: 'Retired' };
const treatments = { included: 'Included', excluded: 'Excluded' };
const taxTreatments = {
    ...treatments,
    annual_exemption: 'Annual exemption with a shared cap',
};
const sourceFields = {
    source_url: ['Official source URL', 'url'],
    source_reference: ['Publication reference', 'text'],
    source_published_on: ['Publication date', 'date'],
    source_effective_on: ['Source effective date', 'date'],
    source_coverage_until: ['Source coverage confirmed through', 'date'],
} as const;

function bracketColumns(agency: string): Record<string, string> {
    const bounds = { lower: 'From (inclusive)', upper: 'To (exclusive)' };
    switch (agency) {
        case 'sss':
            return {
                ...bounds,
                employee_amount: 'Employee regular SS',
                employer_amount: 'Employer regular SS',
                ec_amount: 'Employer EC',
                employee_mpf: 'Employee MPF',
                employer_mpf: 'Employer MPF',
            };
        case 'bir':
            return {
                ...bounds,
                employee_amount: 'Base tax',
                employee_rate: 'Marginal rate',
            };
        case 'philhealth':
            return {
                ...bounds,
                basis_floor: 'Salary floor',
                basis_cap: 'Salary cap',
                employee_rate: 'Employee rate',
                employer_rate: 'Employer rate',
            };
        default:
            return {
                ...bounds,
                basis_cap: 'Fund salary cap',
                employee_rate: 'Employee rate',
                employer_rate: 'Employer rate',
            };
    }
}

export default function PayrollRules({
    versions,
    version,
    options,
    earnings,
    replacement,
}: {
    versions: Paginator<VersionSummary>;
    version: Version | null;
    options: Options;
    earnings: Earning[];
    replacement: number | null;
}) {
    const canManage = useCan()('hr.payroll.rules.manage');
    return (
        <AppLayout
            title="Statutory payroll rules"
            breadcrumbs={[
                { label: 'Human Resources' },
                { label: 'Statutory payroll rules', href: index.url() },
            ]}
        >
            <PageHeader
                title="Statutory payroll rules"
                actions={
                    canManage &&
                    version && (
                        <Button asChild variant="outline">
                            <Link href={index()}>New draft</Link>
                        </Button>
                    )
                }
            />
            <Card>
                <CardContent className="grid gap-4">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Agency</TableHead>
                                <TableHead>Table frequency</TableHead>
                                <TableHead>Effective interval</TableHead>
                                <TableHead>Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {versions.data.map((row) => (
                                <TableRow key={row.id}>
                                    <TableCell>
                                        <Link
                                            href={show(row.id, {
                                                query: {
                                                    page: versions.current_page,
                                                },
                                            })}
                                            aria-current={
                                                version?.id === row.id
                                                    ? 'page'
                                                    : undefined
                                            }
                                            className="font-medium underline underline-offset-4"
                                        >
                                            {options.agencies[row.agency]} #
                                            {row.id}
                                        </Link>
                                    </TableCell>
                                    <TableCell>
                                        {
                                            options.frequencies[
                                                row.table_frequency
                                            ]
                                        }
                                    </TableCell>
                                    <TableCell>
                                        {row.effective_from} to{' '}
                                        {row.effective_until}
                                    </TableCell>
                                    <TableCell>
                                        <Badge variant="outline">
                                            {statuses[row.status]}
                                        </Badge>
                                    </TableCell>
                                </TableRow>
                            ))}
                            {versions.data.length === 0 && (
                                <TableRow>
                                    <TableCell colSpan={4}>
                                        No rule versions yet.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                    <PageNav
                        data={versions}
                        noun="versions"
                        href={(page) => {
                            const options = { query: { page } };
                            return version
                                ? show.url(version.id, options)
                                : index.url(options);
                        }}
                    />
                </CardContent>
            </Card>
            {version && (
                <RuleDetail
                    version={version}
                    options={options}
                    earnings={earnings}
                />
            )}
            {canManage && (!version || version.status === 'draft') && (
                <RuleEditor
                    key={
                        version
                            ? String(version.id) + '-' + version.revision
                            : 'new'
                    }
                    version={version}
                    options={options}
                    earnings={earnings}
                />
            )}
            {canManage && version && version.status !== 'retired' && (
                <Review version={version} replacement={replacement} />
            )}
        </AppLayout>
    );
}

function RuleDetail({
    version,
    options,
    earnings,
}: {
    version: Version;
    options: Options;
    earnings: Earning[];
}) {
    const columns = bracketColumns(version.agency);
    const details = {
        'Earnings basis': options.basis[version.agency],
        Distribution: options.distributions[version.distribution],
        Rounding:
            options.rounding[version.rounding_mode] +
            ', ' +
            version.rounding_scale +
            ' decimal places',
        'Publication reference': version.source_reference,
        'Published on': version.source_published_on,
        'Source effective from': version.source_effective_on,
        'Coverage confirmed through': version.source_coverage_until,
        'Verified at': version.verified_at,
        'Verifier user ID': version.verified_by,
        'Verification notes': version.verification_notes,
        'Retired at': version.retired_at,
        'Retired by user ID': version.retired_by,
    };
    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    {options.agencies[version.agency]} version #{version.id}
                </CardTitle>
            </CardHeader>
            <CardContent className="grid gap-5">
                <dl className="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-3">
                    {Object.entries(details).map(
                        ([label, value]) =>
                            value !== null && (
                                <div key={label}>
                                    <dt className="text-muted-foreground">
                                        {label}
                                    </dt>
                                    <dd className="wrap-break-word whitespace-pre-wrap">
                                        {value}
                                    </dd>
                                </div>
                            ),
                    )}
                    {version.replaces_version_id !== null && (
                        <div>
                            <dt className="text-muted-foreground">
                                Corrects version
                            </dt>
                            <dd>
                                <Link
                                    href={show(version.replaces_version_id)}
                                    className="underline underline-offset-4"
                                >
                                    Version #{version.replaces_version_id}
                                </Link>
                            </dd>
                        </div>
                    )}
                    {version.source_url && (
                        <div>
                            <dt className="text-muted-foreground">Source</dt>
                            <dd>
                                <Button
                                    asChild
                                    variant="link"
                                    className="h-auto p-0"
                                >
                                    <a
                                        href={version.source_url}
                                        target="_blank"
                                        rel="noreferrer"
                                    >
                                        Open official publication
                                    </a>
                                </Button>
                            </dd>
                        </div>
                    )}
                </dl>
                {version.brackets.length > 0 && (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                {Object.values(columns).map((label) => (
                                    <TableHead key={label}>{label}</TableHead>
                                ))}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {version.brackets.map((row) => (
                                <TableRow key={row.lower}>
                                    {Object.keys(columns).map((key) => (
                                        <TableCell key={key}>
                                            {row[key] ?? '—'}
                                        </TableCell>
                                    ))}
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
                {version.earning_treatments.length > 0 && (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Earning version</TableHead>
                                <TableHead>Statutory treatment</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {version.earning_treatments.map((row) => (
                                <TableRow key={row.component_id}>
                                    <TableCell>
                                        {earnings.find(
                                            (earning) =>
                                                earning.id === row.component_id,
                                        )?.label ??
                                            'Component #' + row.component_id}
                                    </TableCell>
                                    <TableCell>
                                        {
                                            taxTreatments[
                                                row.treatment as keyof typeof taxTreatments
                                            ]
                                        }
                                        {row.annual_cap && (
                                            <p className="text-muted-foreground">
                                                {row.exemption_group}: ₱
                                                {row.annual_cap}
                                            </p>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
            </CardContent>
        </Card>
    );
}

function RuleEditor({
    version,
    options,
    earnings,
}: {
    version: Version | null;
    options: Options;
    earnings: Earning[];
}) {
    const [agency, setAgency] = useState(version?.agency ?? 'sss');
    return (
        <Card>
            <CardHeader>
                <CardTitle>{version ? 'Edit draft' : 'New draft'}</CardTitle>
            </CardHeader>
            <CardContent>
                <Form
                    action={version ? update(version.id) : store()}
                    className="grid gap-5"
                >
                    {({ errors, processing }) => (
                        <>
                            {version && (
                                <input
                                    type="hidden"
                                    name="revision"
                                    value={version.revision}
                                />
                            )}
                            <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                                <ConfigurationSelect
                                    name="agency"
                                    label="Agency"
                                    value={agency}
                                    options={options.agencies}
                                    onValueChange={setAgency}
                                    error={errors.agency}
                                />
                                <ConfigurationInput
                                    name="effective_from"
                                    label="Effective from"
                                    type="date"
                                    defaultValue={version?.effective_from}
                                    error={errors.effective_from}
                                    required
                                />
                                <ConfigurationInput
                                    name="effective_until"
                                    label="Effective through"
                                    type="date"
                                    defaultValue={version?.effective_until}
                                    error={errors.effective_until}
                                    required
                                />
                                <ConfigurationSelect
                                    name="rounding_mode"
                                    label="Rounding mode"
                                    value={version?.rounding_mode ?? null}
                                    options={options.rounding}
                                    error={errors.rounding_mode}
                                />
                                <ConfigurationSelect
                                    name="rounding_scale"
                                    label="Decimal places"
                                    value={String(version?.rounding_scale ?? 2)}
                                    options={{ 0: '0', 1: '1', 2: '2' }}
                                    error={errors.rounding_scale}
                                />
                                {Object.entries(sourceFields).map(
                                    ([key, [label, type]]) => {
                                        const field =
                                            key as keyof typeof sourceFields;
                                        return (
                                            <ConfigurationInput
                                                key={field}
                                                name={field}
                                                label={label}
                                                type={type}
                                                defaultValue={
                                                    version?.[field] ?? ''
                                                }
                                                error={errors[field]}
                                            />
                                        );
                                    },
                                )}
                            </div>
                            <RuleTerms
                                key={agency}
                                agency={agency}
                                version={
                                    version?.agency === agency ? version : null
                                }
                                errors={errors}
                                options={options}
                                earnings={earnings}
                            />
                            <FieldError message={errors.revision} />
                            <Button
                                className="w-fit"
                                type="submit"
                                disabled={processing}
                            >
                                Save draft
                            </Button>
                        </>
                    )}
                </Form>
            </CardContent>
        </Card>
    );
}

function RuleTerms({
    agency,
    version,
    errors,
    options,
    earnings,
}: {
    agency: string;
    version: Version | null;
    errors: Record<string, string | undefined>;
    options: Options;
    earnings: Earning[];
}) {
    const [brackets, setBrackets] = useState(() =>
        (version?.brackets ?? []).map((row, id) => ({ id, row })),
    );
    const [earningRows, setEarningRows] = useState(() =>
        (version?.earning_treatments ?? []).map((row, id) => ({ id, row })),
    );
    const [nextBracket, setNextBracket] = useState(brackets.length);
    const [nextEarning, setNextEarning] = useState(earningRows.length);
    const columns = bracketColumns(agency);
    const bir = agency === 'bir';
    const earningOptions = Object.fromEntries(
        earnings.map((earning) => [earning.id, earning.label]),
    );
    return (
        <>
            <p className="text-sm text-muted-foreground">
                {options.basis[agency]}.{' '}
                {bir
                    ? 'Uses the payment date.'
                    : 'Uses the month the earnings belong to.'}
            </p>
            <div className="grid gap-4 sm:grid-cols-2">
                <ConfigurationSelect
                    name="table_frequency"
                    label="Table frequency"
                    value={version?.table_frequency ?? (bir ? null : 'monthly')}
                    options={
                        bir
                            ? options.frequencies
                            : { monthly: options.frequencies.monthly }
                    }
                    error={errors.table_frequency}
                />
                <ConfigurationSelect
                    name="distribution"
                    label="Distribution policy"
                    value={version?.distribution ?? (bir ? 'per_period' : null)}
                    options={
                        bir
                            ? { per_period: options.distributions.per_period }
                            : {
                                  month_end: options.distributions.month_end,
                                  month_to_date:
                                      options.distributions.month_to_date,
                              }
                    }
                    error={errors.distribution}
                />
            </div>
            <fieldset className="grid gap-3">
                <legend className="mb-2 text-sm font-medium">Brackets</legend>
                <p className="text-sm text-muted-foreground">
                    Enter rates as decimal multipliers. Leave the final upper
                    bound blank.
                </p>
                <FieldError message={errors.brackets} />
                {brackets.map(({ id, row }, position) => (
                    <div
                        key={id}
                        className="grid gap-3 rounded-md border p-3 sm:grid-cols-2 lg:grid-cols-4"
                    >
                        {Object.entries(columns).map(([key, label]) => (
                            <ConfigurationInput
                                key={key}
                                name={'brackets[' + position + '][' + key + ']'}
                                label={label}
                                defaultValue={row[key] ?? ''}
                                inputMode="decimal"
                                required={key !== 'upper'}
                                error={
                                    errors['brackets.' + position + '.' + key]
                                }
                            />
                        ))}
                        <Button
                            type="button"
                            variant="outline"
                            className="w-fit self-end"
                            onClick={() =>
                                setBrackets(
                                    brackets.filter((entry) => entry.id !== id),
                                )
                            }
                        >
                            Remove bracket
                        </Button>
                    </div>
                ))}
                <Button
                    type="button"
                    variant="outline"
                    className="w-fit"
                    disabled={brackets.length >= 150}
                    onClick={() => {
                        setBrackets([
                            ...brackets,
                            { id: nextBracket, row: {} },
                        ]);
                        setNextBracket(nextBracket + 1);
                    }}
                >
                    Add bracket
                </Button>
            </fieldset>
            <fieldset className="grid gap-3">
                <legend className="mb-2 text-sm font-medium">
                    Earning treatment
                </legend>
                <FieldError message={errors.earning_treatments} />
                {earningRows.map(({ id, row }, position) => (
                    <div
                        key={id}
                        className="grid gap-3 rounded-md border p-3 sm:grid-cols-[1fr_1fr_auto]"
                    >
                        <ConfigurationSelect
                            name={
                                'earning_treatments[' +
                                position +
                                '][component_id]'
                            }
                            label="Earning version"
                            value={
                                row.component_id
                                    ? String(row.component_id)
                                    : null
                            }
                            options={earningOptions}
                            error={
                                errors[
                                    'earning_treatments.' +
                                        position +
                                        '.component_id'
                                ]
                            }
                        />
                        <TreatmentFields
                            row={row}
                            position={position}
                            bir={bir}
                            errors={errors}
                        />
                        <Button
                            type="button"
                            variant="outline"
                            className="w-fit self-end"
                            onClick={() =>
                                setEarningRows(
                                    earningRows.filter(
                                        (entry) => entry.id !== id,
                                    ),
                                )
                            }
                        >
                            Remove earning
                        </Button>
                    </div>
                ))}
                <Button
                    type="button"
                    variant="outline"
                    className="w-fit"
                    disabled={
                        earningRows.length >= Math.min(earnings.length, 500)
                    }
                    onClick={() => {
                        setEarningRows([
                            ...earningRows,
                            {
                                id: nextEarning,
                                row: { component_id: 0, treatment: '' },
                            },
                        ]);
                        setNextEarning(nextEarning + 1);
                    }}
                >
                    Add earning treatment
                </Button>
            </fieldset>
        </>
    );
}

function TreatmentFields({
    row,
    position,
    bir,
    errors,
}: {
    row: Treatment;
    position: number;
    bir: boolean;
    errors: Record<string, string | undefined>;
}) {
    const [treatment, setTreatment] = useState(row.treatment);
    const field = 'earning_treatments[' + position + ']';
    const error = 'earning_treatments.' + position + '.';

    return (
        <div className="grid gap-3">
            <ConfigurationSelect
                name={field + '[treatment]'}
                label="Treatment"
                value={row.treatment || null}
                options={bir ? taxTreatments : treatments}
                onValueChange={setTreatment}
                error={errors[error + 'treatment']}
            />
            {treatment === 'annual_exemption' && (
                <>
                    <ConfigurationInput
                        name={field + '[exemption_group]'}
                        label="Shared exemption group"
                        defaultValue={row.exemption_group}
                        placeholder="OTHER_BENEFITS"
                        maxLength={32}
                        required
                        error={errors[error + 'exemption_group']}
                    />
                    <ConfigurationInput
                        name={field + '[annual_cap]'}
                        label="Annual cap (₱)"
                        defaultValue={row.annual_cap}
                        inputMode="decimal"
                        required
                        error={errors[error + 'annual_cap']}
                    />
                </>
            )}
        </div>
    );
}

function Review({
    version,
    replacement,
}: {
    version: Version;
    replacement: number | null;
}) {
    const draft = version.status === 'draft';
    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    {draft ? 'Verify version' : 'Retire version'}
                </CardTitle>
            </CardHeader>
            <CardContent>
                <Form
                    action={draft ? verify(version.id) : retire(version.id)}
                    className="grid gap-3"
                    options={{ preserveScroll: true }}
                >
                    {({ errors, processing }) => (
                        <>
                            {draft ? (
                                <>
                                    <input
                                        type="hidden"
                                        name="revision"
                                        value={version.revision}
                                    />
                                    <p className="text-sm text-muted-foreground">
                                        Verification records your review of the
                                        source, interval, values, rounding and
                                        earning treatment. Verified content is
                                        locked.
                                    </p>
                                    <ConfigurationInput
                                        name="verification_notes"
                                        label="Verification notes"
                                        required
                                        maxLength={2000}
                                    />
                                    {replacement !== null && (
                                        <ConfigurationSelect
                                            name="replace_version_id"
                                            label="Correction"
                                            value="0"
                                            options={{
                                                0: 'Verify as a separate version',
                                                [replacement]:
                                                    'Replace verified version #' +
                                                    replacement,
                                            }}
                                        />
                                    )}
                                </>
                            ) : (
                                <p className="text-sm text-muted-foreground">
                                    Retirement preserves the version and removes
                                    it from new payroll readiness checks.
                                </p>
                            )}
                            {Object.entries(errors).map(([field, message]) => (
                                <FieldError key={field} message={message} />
                            ))}
                            <Button
                                type="submit"
                                variant={draft ? 'default' : 'outline'}
                                className="w-fit"
                                disabled={processing}
                            >
                                {draft
                                    ? 'Record verification'
                                    : 'Retire version'}
                            </Button>
                        </>
                    )}
                </Form>
            </CardContent>
        </Card>
    );
}
