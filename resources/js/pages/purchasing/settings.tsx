import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { SubmitEvent } from 'react';
import RoleAccountsSection from '@/components/accounting/role-accounts-section';
import type { RoleAccount } from '@/components/accounting/role-accounts-section';
import StatusBadge from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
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
import { update as updateApprovalRules } from '@/routes/purchasing/approval-rules';
import {
    store as storeDepartment,
    update as updateDepartment,
} from '@/routes/purchasing/departments';
import { update } from '@/routes/purchasing/settings';
import FieldError from './field-error';
import { fieldStyle, invalidLabel, peso } from './format';

type Level = 'on' | 'opt' | 'off';

type Profile = {
    value: string;
    label: string;
    features: string[];
    levels: Record<string, Level>;
    default_match_mode: string;
};

type Feature = { key: string; label: string; help: string };

type MatchModeOption = { value: string; label: string; short_label: string };

type Approver = { role_id: number; role_name: string };

type Band = {
    department_id: number | null;
    department_name: string | null;
    min_amount: string;
    max_amount: string | null;
    approvers: Approver[];
};

type Matrix = { document_type: string; label: string; bands: Band[] };

type RoleOption = { id: number; name: string };

type Department = { id: number; code: string; name: string; status: string };

type Settings = {
    business_profile: string;
    features: Record<string, boolean>;
    default_match_mode: string;
    qty_tolerance_pct: string;
    price_tolerance_pct: string;
    price_tolerance_amount: string;
    prices_include_vat: boolean;
    ewt_enabled: boolean;
};

const levelLabels: Record<Level, string> = { on: 'On', opt: 'Opt', off: 'Off' };

const shortProfileLabels: Record<string, string> = {
    manufacturing: 'Mfg',
    retail: 'Retail',
    distribution: 'Distrib.',
    food_pharma: 'Food/Pharma',
    services: 'Services',
};

export default function PurchasingSettings({
    settings,
    profiles,
    features,
    matchModes,
    approvalMatrix,
    roles,
    departments,
    accounts,
}: {
    settings: Settings;
    profiles: Profile[];
    features: Feature[];
    matchModes: MatchModeOption[];
    approvalMatrix: Matrix[];
    roles: RoleOption[];
    departments: Department[];
    accounts: RoleAccount[];
}) {
    const form = useForm<Settings>(settings);
    const errors = form.errors as Record<string, string | undefined>;

    function pickProfile(profile: Profile) {
        const next: Record<string, boolean> = {};

        for (const feature of features) {
            next[feature.key] = profile.features.includes(feature.key);
        }

        form.setData((data) => ({
            ...data,
            business_profile: profile.value,
            features: next,
            default_match_mode: profile.default_match_mode,
        }));
        form.clearErrors();
    }

    function submit(event?: SubmitEvent<HTMLFormElement>) {
        event?.preventDefault();
        form.clearErrors();
        form.transform((data) => ({
            ...data,
            features: Object.keys(data.features).filter(
                (key) => data.features[key],
            ),
        }));
        form.submit(update(), { preserveScroll: true });
    }

    return (
        <AppLayout
            title="Purchasing settings"
            breadcrumbs={[
                { label: 'Settings' },
                { label: 'Purchasing settings' },
            ]}
        >
            <div className="grid max-w-5xl gap-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="grid gap-1">
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Purchasing settings
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            Business profile presets, feature switches,
                            approvals and matching rules.
                        </p>
                    </div>
                    <Button
                        type="button"
                        size="sm"
                        disabled={form.processing}
                        onClick={() => submit()}
                    >
                        {form.processing ? 'Saving…' : 'Save'}
                    </Button>
                </div>

                <form
                    onSubmit={submit}
                    noValidate
                    className="grid gap-6"
                    aria-label="Purchasing settings"
                >
                    <section
                        aria-labelledby="business-profile"
                        className="grid gap-3"
                    >
                        <h2
                            id="business-profile"
                            className="text-[15px] font-semibold"
                        >
                            Business profile
                        </h2>
                        <div
                            role="radiogroup"
                            aria-labelledby="business-profile"
                            className="flex flex-wrap gap-2"
                        >
                            {profiles.map((profile) => {
                                const selected =
                                    profile.value ===
                                    form.data.business_profile;

                                return (
                                    <button
                                        key={profile.value}
                                        type="button"
                                        role="radio"
                                        aria-checked={selected}
                                        onClick={() => pickProfile(profile)}
                                        className={
                                            'rounded-md border px-3 py-1.5 text-sm transition-colors focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none ' +
                                            (selected
                                                ? 'border-primary bg-primary text-primary-foreground'
                                                : 'border-border hover:bg-muted/60')
                                        }
                                    >
                                        {profile.label}
                                    </button>
                                );
                            })}
                        </div>
                        <p className="text-xs text-muted-foreground">
                            A profile only pre-sets the switches. Anything can
                            change later; a feature turned off hides its menus,
                            fields and columns.
                        </p>
                        <FieldError
                            id="business-profile-error"
                            message={errors.business_profile}
                        />
                    </section>

                    <FieldError id="features-error" message={errors.features} />
                    <div className="min-w-0 overflow-x-auto rounded-lg border border-border">
                        <Table>
                            <TableHeader className="bg-muted/60">
                                <TableRow>
                                    <TableHead scope="col">Feature</TableHead>
                                    {profiles.map((profile) => (
                                        <TableHead
                                            key={profile.value}
                                            scope="col"
                                            className={
                                                profile.value ===
                                                form.data.business_profile
                                                    ? 'text-foreground'
                                                    : ''
                                            }
                                        >
                                            {shortProfileLabels[
                                                profile.value
                                            ] ?? profile.label}
                                        </TableHead>
                                    ))}
                                    <TableHead scope="col">
                                        This company
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {features.map((feature) => (
                                    <TableRow key={feature.key}>
                                        <TableCell className="min-w-56 whitespace-normal">
                                            <Label
                                                htmlFor={
                                                    'feature-' + feature.key
                                                }
                                                className="font-medium"
                                            >
                                                {feature.label}
                                            </Label>
                                            <p
                                                id={
                                                    'feature-help-' +
                                                    feature.key
                                                }
                                                className="mt-0.5 text-xs text-muted-foreground"
                                            >
                                                {feature.help}
                                            </p>
                                        </TableCell>
                                        {profiles.map((profile) => (
                                            <PresetCell
                                                key={profile.value}
                                                level={
                                                    profile.levels[
                                                        feature.key
                                                    ] ?? 'off'
                                                }
                                                selected={
                                                    profile.value ===
                                                    form.data.business_profile
                                                }
                                            />
                                        ))}
                                        <TableCell>
                                            <Switch
                                                id={'feature-' + feature.key}
                                                checked={Boolean(
                                                    form.data.features[
                                                        feature.key
                                                    ],
                                                )}
                                                onCheckedChange={(checked) => {
                                                    form.setData('features', {
                                                        ...form.data.features,
                                                        [feature.key]: checked,
                                                    });
                                                    form.clearErrors();
                                                }}
                                                aria-describedby={
                                                    'feature-help-' +
                                                    feature.key
                                                }
                                            />
                                        </TableCell>
                                    </TableRow>
                                ))}
                                <TableRow>
                                    <TableCell className="font-medium">
                                        <Label htmlFor="default_match_mode">
                                            Default matching
                                        </Label>
                                    </TableCell>
                                    {profiles.map((profile) => (
                                        <TableCell
                                            key={profile.value}
                                            className={
                                                profile.value ===
                                                form.data.business_profile
                                                    ? 'bg-muted/50 font-medium'
                                                    : 'text-muted-foreground'
                                            }
                                        >
                                            {matchModes.find(
                                                (mode) =>
                                                    mode.value ===
                                                    profile.default_match_mode,
                                            )?.short_label ?? '—'}
                                        </TableCell>
                                    ))}
                                    <TableCell>
                                        <Select
                                            value={form.data.default_match_mode}
                                            onValueChange={(value) => {
                                                form.setData(
                                                    'default_match_mode',
                                                    value,
                                                );
                                                form.clearErrors(
                                                    'default_match_mode',
                                                );
                                            }}
                                        >
                                            <SelectTrigger
                                                id="default_match_mode"
                                                size="sm"
                                                aria-invalid={Boolean(
                                                    errors.default_match_mode,
                                                )}
                                            >
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent position="popper">
                                                {matchModes.map((mode) => (
                                                    <SelectItem
                                                        key={mode.value}
                                                        value={mode.value}
                                                    >
                                                        {mode.short_label}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                        <FieldError
                                            id="default_match_mode-error"
                                            message={errors.default_match_mode}
                                        />
                                    </TableCell>
                                </TableRow>
                            </TableBody>
                        </Table>
                    </div>
                </form>

                {/* Saved state, not the unsaved toggle: the matrix only applies once the feature is on. */}
                {settings.features.approval_matrix && (
                    <ApprovalMatrixSection
                        matrices={approvalMatrix}
                        roles={roles}
                        departments={departments}
                    />
                )}

                <section
                    aria-labelledby="matching-defaults"
                    className="grid gap-4 rounded-lg border border-border p-4"
                >
                    <h2
                        id="matching-defaults"
                        className="text-[15px] font-semibold"
                    >
                        Matching and tax defaults
                    </h2>
                    <div className="grid grid-cols-[repeat(auto-fit,minmax(180px,1fr))] gap-4">
                        <NumberField
                            id="qty_tolerance_pct"
                            label="Quantity tolerance (±%)"
                            value={form.data.qty_tolerance_pct}
                            error={errors.qty_tolerance_pct}
                            onChange={(value) => {
                                form.setData('qty_tolerance_pct', value);
                                form.clearErrors('qty_tolerance_pct');
                            }}
                        />
                        <NumberField
                            id="price_tolerance_pct"
                            label="Price tolerance (±%)"
                            value={form.data.price_tolerance_pct}
                            error={errors.price_tolerance_pct}
                            onChange={(value) => {
                                form.setData('price_tolerance_pct', value);
                                form.clearErrors('price_tolerance_pct');
                            }}
                        />
                        <NumberField
                            id="price_tolerance_amount"
                            label="…or price difference up to (₱)"
                            value={form.data.price_tolerance_amount}
                            error={errors.price_tolerance_amount}
                            onChange={(value) => {
                                form.setData('price_tolerance_amount', value);
                                form.clearErrors('price_tolerance_amount');
                            }}
                        />
                    </div>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <SwitchField
                            id="prices_include_vat"
                            label="Prices include VAT"
                            help={
                                form.data.prices_include_vat
                                    ? 'Unit prices are VAT inclusive.'
                                    : 'Unit prices are exclusive of VAT.'
                            }
                            checked={form.data.prices_include_vat}
                            onChange={(checked) =>
                                form.setData('prices_include_vat', checked)
                            }
                        />
                        <SwitchField
                            id="ewt_enabled"
                            label="Withhold EWT"
                            help="Rate from the supplier, override per line."
                            checked={form.data.ewt_enabled}
                            onChange={(checked) =>
                                form.setData('ewt_enabled', checked)
                            }
                        />
                    </div>
                    <dl className="grid gap-1 text-sm sm:grid-cols-[10rem_1fr]">
                        <dt className="text-muted-foreground">VAT classes</dt>
                        <dd>Vatable 12% · zero-rated · exempt, per line</dd>
                        <dt className="text-muted-foreground">Numbering</dt>
                        <dd>PR-, PUR-, RFQ-, BA-, RTV-, DM-</dd>
                    </dl>
                </section>

                <DepartmentsSection departments={departments} />

                <RoleAccountsSection accounts={accounts} />
            </div>
        </AppLayout>
    );
}

function PresetCell({ level, selected }: { level: Level; selected: boolean }) {
    return (
        <TableCell
            className={
                (selected ? 'bg-muted/50 ' : '') +
                (level === 'on'
                    ? 'font-medium'
                    : level === 'opt'
                      ? 'text-muted-foreground'
                      : 'text-muted-foreground/60')
            }
        >
            {levelLabels[level]}
        </TableCell>
    );
}

function NumberField({
    id,
    label,
    value,
    error,
    onChange,
}: {
    id: string;
    label: string;
    value: string;
    error?: string;
    onChange: (value: string) => void;
}) {
    return (
        <div className="grid content-start gap-2">
            <Label
                htmlFor={id}
                data-invalid={Boolean(error) || undefined}
                className={invalidLabel}
            >
                {label}
            </Label>
            <Input
                id={id}
                type="number"
                inputMode="decimal"
                min={0}
                step="0.01"
                value={value}
                className={fieldStyle}
                onChange={(event) => onChange(event.target.value)}
                aria-invalid={Boolean(error)}
                aria-describedby={error ? id + '-error' : undefined}
            />
            <FieldError id={id + '-error'} message={error} />
        </div>
    );
}

function SwitchField({
    id,
    label,
    help,
    checked,
    onChange,
}: {
    id: string;
    label: string;
    help: string;
    checked: boolean;
    onChange: (checked: boolean) => void;
}) {
    return (
        <div className="flex items-center justify-between gap-4 rounded-md border border-border/70 px-3 py-2.5">
            <div className="min-w-0">
                <Label htmlFor={id} className="font-medium">
                    {label}
                </Label>
                <p id={id + '-help'} className="text-xs text-muted-foreground">
                    {help}
                </p>
            </div>
            <Switch
                id={id}
                checked={checked}
                onCheckedChange={onChange}
                aria-describedby={id + '-help'}
            />
        </div>
    );
}

function bandLabel(band: { min_amount: string; max_amount: string | null }) {
    const min = Number(band.min_amount);

    if (band.max_amount === null) {
        const cents = Math.round(min * 100);

        return cents % 100 === 1
            ? 'Over ' + peso((cents - 1) / 100)
            : peso(min) + ' and over';
    }

    return min === 0
        ? 'Up to ' + peso(band.max_amount)
        : peso(min) + ' – ' + peso(band.max_amount);
}

type BandForm = {
    department_id: string;
    min_amount: string;
    max_amount: string;
    approvers: string[];
};

const ANY = 'any';
const NONE = 'none';
const MAX_STEPS = 3;

function toBandForm(band: Band): BandForm {
    const approvers = band.approvers.map((approver) =>
        String(approver.role_id),
    );

    while (approvers.length < MAX_STEPS) {
        approvers.push(NONE);
    }

    return {
        department_id:
            band.department_id === null ? ANY : String(band.department_id),
        min_amount: band.min_amount,
        max_amount: band.max_amount ?? '',
        approvers,
    };
}

function ApprovalMatrixSection({
    matrices,
    roles,
    departments,
}: {
    matrices: Matrix[];
    roles: RoleOption[];
    departments: Department[];
}) {
    const [type, setType] = useState(matrices[1]?.document_type ?? '');
    const [editing, setEditing] = useState(false);
    const matrix =
        matrices.find((candidate) => candidate.document_type === type) ??
        matrices[0];
    const form = useForm<{ bands: BandForm[] }>({
        bands: (matrix?.bands ?? []).map(toBandForm),
    });
    const errors = form.errors as Record<string, string | undefined>;
    const stepCount = Math.max(
        2,
        ...(matrix?.bands ?? []).map((band) => band.approvers.length),
    );

    function startEditing(next: Matrix | undefined) {
        form.setData('bands', (next?.bands ?? []).map(toBandForm));
        form.clearErrors();
        setEditing(true);
    }

    function selectType(value: string) {
        setType(value);
        setEditing(false);
        form.clearErrors();
    }

    function setBand(index: number, patch: Partial<BandForm>) {
        form.setData(
            'bands',
            form.data.bands.map((band, position) =>
                position === index ? { ...band, ...patch } : band,
            ),
        );
        form.clearErrors();
    }

    function save(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.clearErrors();
        form.transform((data) => ({
            document_type: matrix?.document_type ?? '',
            bands: data.bands.map((band) => ({
                department_id:
                    band.department_id === ANY
                        ? null
                        : Number(band.department_id),
                min_amount: band.min_amount === '' ? '0' : band.min_amount,
                max_amount: band.max_amount === '' ? null : band.max_amount,
                approver_role_ids: band.approvers
                    .filter((role) => role !== NONE)
                    .map(Number),
            })),
        }));
        form.submit(updateApprovalRules(), {
            preserveScroll: true,
            onSuccess: () => setEditing(false),
        });
    }

    if (!matrix) {
        return null;
    }

    return (
        <section
            aria-labelledby="approval-matrix"
            className="grid gap-3 rounded-lg border border-border p-4"
        >
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2
                        id="approval-matrix"
                        className="text-[15px] font-semibold"
                    >
                        Approval matrix
                    </h2>
                    <p className="text-xs text-muted-foreground">
                        Per department; requester can never approve.
                    </p>
                </div>
                <div className="flex items-center gap-2">
                    <div
                        role="tablist"
                        aria-label="Document type"
                        className="flex rounded-md border border-border p-0.5"
                    >
                        {matrices.map((candidate) => (
                            <button
                                key={candidate.document_type}
                                type="button"
                                role="tab"
                                aria-selected={
                                    candidate.document_type ===
                                    matrix.document_type
                                }
                                onClick={() =>
                                    selectType(candidate.document_type)
                                }
                                className={
                                    'rounded px-2.5 py-1 text-xs ' +
                                    (candidate.document_type ===
                                    matrix.document_type
                                        ? 'bg-muted font-medium'
                                        : 'text-muted-foreground hover:text-foreground')
                                }
                            >
                                {candidate.label}
                            </button>
                        ))}
                    </div>
                    {!editing && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => startEditing(matrix)}
                        >
                            Edit
                        </Button>
                    )}
                </div>
            </div>

            {!editing ? (
                <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">
                                    Amount (VAT incl.)
                                </TableHead>
                                <TableHead scope="col">Department</TableHead>
                                {Array.from(
                                    { length: stepCount },
                                    (_, step) => (
                                        <TableHead key={step} scope="col">
                                            Approver {step + 1}
                                        </TableHead>
                                    ),
                                )}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {matrix.bands.map((band, index) => (
                                <TableRow key={index}>
                                    <TableCell className="font-medium">
                                        {bandLabel(band)}
                                    </TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {band.department_name ??
                                            'Any department'}
                                    </TableCell>
                                    {Array.from(
                                        { length: stepCount },
                                        (_, step) => (
                                            <TableCell key={step}>
                                                {band.approvers[step]
                                                    ?.role_name ?? '—'}
                                            </TableCell>
                                        ),
                                    )}
                                </TableRow>
                            ))}
                            {matrix.bands.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={2 + stepCount}
                                        className="py-6 text-center text-muted-foreground"
                                    >
                                        No rules. Every document gets one
                                        approval step anyone with the approve
                                        permission can act on.
                                    </TableCell>
                                </TableRow>
                            )}
                            <TableRow>
                                <TableCell className="font-medium">
                                    Any amendment after Sent
                                </TableCell>
                                <TableCell className="text-muted-foreground">
                                    —
                                </TableCell>
                                <TableCell colSpan={stepCount}>
                                    Same path as the new total
                                </TableCell>
                            </TableRow>
                        </TableBody>
                    </Table>
                </div>
            ) : (
                <form onSubmit={save} noValidate className="grid gap-3">
                    <FieldError id="bands-error" message={errors.bands} />
                    {form.data.bands.map((band, index) => (
                        <fieldset
                            key={index}
                            className="grid gap-3 rounded-md border border-border p-3"
                        >
                            <legend className="px-1 text-xs text-muted-foreground">
                                Band {index + 1}
                            </legend>
                            <div className="grid grid-cols-[repeat(auto-fit,minmax(150px,1fr))] gap-3">
                                <div className="grid content-start gap-1.5">
                                    <Label htmlFor={'band-dept-' + index}>
                                        Department
                                    </Label>
                                    <Select
                                        value={band.department_id}
                                        onValueChange={(value) =>
                                            setBand(index, {
                                                department_id: value,
                                            })
                                        }
                                    >
                                        <SelectTrigger
                                            id={'band-dept-' + index}
                                            className="w-full"
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent position="popper">
                                            <SelectItem value={ANY}>
                                                Any department
                                            </SelectItem>
                                            {departments.map((department) => (
                                                <SelectItem
                                                    key={department.id}
                                                    value={String(
                                                        department.id,
                                                    )}
                                                    disabled={
                                                        department.status !==
                                                        'active'
                                                    }
                                                >
                                                    {department.name}
                                                    {department.status !==
                                                        'active' &&
                                                        ' (inactive)'}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    <FieldError
                                        id={'band-dept-error-' + index}
                                        message={
                                            errors[
                                                `bands.${index}.department_id`
                                            ]
                                        }
                                    />
                                </div>
                                <AmountField
                                    id={'band-min-' + index}
                                    label="From (₱)"
                                    value={band.min_amount}
                                    error={errors[`bands.${index}.min_amount`]}
                                    onChange={(value) =>
                                        setBand(index, { min_amount: value })
                                    }
                                />
                                <AmountField
                                    id={'band-max-' + index}
                                    label="Up to (₱, empty = no limit)"
                                    value={band.max_amount}
                                    error={errors[`bands.${index}.max_amount`]}
                                    onChange={(value) =>
                                        setBand(index, { max_amount: value })
                                    }
                                />
                            </div>
                            <div className="grid grid-cols-[repeat(auto-fit,minmax(150px,1fr))] gap-3">
                                {band.approvers.map((role, step) => (
                                    <div
                                        key={step}
                                        className="grid content-start gap-1.5"
                                    >
                                        <Label
                                            htmlFor={`band-${index}-step-${step}`}
                                        >
                                            Approver {step + 1}
                                        </Label>
                                        <Select
                                            value={role}
                                            onValueChange={(value) =>
                                                setBand(index, {
                                                    approvers:
                                                        band.approvers.map(
                                                            (
                                                                current,
                                                                position,
                                                            ) =>
                                                                position ===
                                                                step
                                                                    ? value
                                                                    : current,
                                                        ),
                                                })
                                            }
                                        >
                                            <SelectTrigger
                                                id={`band-${index}-step-${step}`}
                                                className="w-full"
                                            >
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent position="popper">
                                                <SelectItem value={NONE}>
                                                    —
                                                </SelectItem>
                                                {roles.map((option) => (
                                                    <SelectItem
                                                        key={option.id}
                                                        value={String(
                                                            option.id,
                                                        )}
                                                    >
                                                        {option.name}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </div>
                                ))}
                            </div>
                            <FieldError
                                id={'band-roles-error-' + index}
                                message={
                                    errors[
                                        `bands.${index}.approver_role_ids`
                                    ] ??
                                    errors[`bands.${index}.approver_role_ids.0`]
                                }
                            />
                            <div>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    onClick={() =>
                                        form.setData(
                                            'bands',
                                            form.data.bands.filter(
                                                (_, position) =>
                                                    position !== index,
                                            ),
                                        )
                                    }
                                >
                                    Remove band
                                </Button>
                            </div>
                        </fieldset>
                    ))}
                    <div className="flex flex-wrap justify-between gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() =>
                                form.setData('bands', [
                                    ...form.data.bands,
                                    {
                                        department_id: ANY,
                                        min_amount: '',
                                        max_amount: '',
                                        approvers: [NONE, NONE, NONE],
                                    },
                                ])
                            }
                        >
                            Add band
                        </Button>
                        <div className="flex gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => {
                                    setEditing(false);
                                    form.clearErrors();
                                }}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                size="sm"
                                disabled={form.processing}
                            >
                                {form.processing
                                    ? 'Saving…'
                                    : 'Save ' + matrix.label.toLowerCase()}
                            </Button>
                        </div>
                    </div>
                </form>
            )}
        </section>
    );
}

function AmountField({
    id,
    label,
    value,
    error,
    onChange,
}: {
    id: string;
    label: string;
    value: string;
    error?: string;
    onChange: (value: string) => void;
}) {
    return (
        <div className="grid content-start gap-1.5">
            <Label
                htmlFor={id}
                data-invalid={Boolean(error) || undefined}
                className={invalidLabel}
            >
                {label}
            </Label>
            <Input
                id={id}
                type="number"
                inputMode="decimal"
                min={0}
                step="0.01"
                value={value}
                className={fieldStyle}
                onChange={(event) => onChange(event.target.value)}
                aria-invalid={Boolean(error)}
                aria-describedby={error ? id + '-error' : undefined}
            />
            <FieldError id={id + '-error'} message={error} />
        </div>
    );
}

function DepartmentsSection({ departments }: { departments: Department[] }) {
    const form = useForm({ code: '', name: '' });

    function add(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.clearErrors();
        form.submit(storeDepartment(), {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    }

    return (
        <section
            aria-labelledby="departments"
            className="grid gap-3 rounded-lg border border-border p-4"
        >
            <div>
                <h2 id="departments" className="text-[15px] font-semibold">
                    Departments
                </h2>
                <p className="text-xs text-muted-foreground">
                    Requests and purchase orders carry a department; the
                    approval matrix can have rules per department.
                </p>
            </div>
            <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                <Table>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead scope="col">Code</TableHead>
                            <TableHead scope="col">Name</TableHead>
                            <TableHead scope="col">Status</TableHead>
                            <TableHead scope="col">Actions</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {departments.map((department) => (
                            <DepartmentRow
                                key={department.id}
                                department={department}
                            />
                        ))}
                        {departments.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={4}
                                    className="py-6 text-center text-muted-foreground"
                                >
                                    No departments yet.
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>
            <form
                onSubmit={add}
                noValidate
                className="grid gap-3 sm:grid-cols-[10rem_1fr_auto] sm:items-start"
                aria-label="Add department"
            >
                <div className="grid gap-1.5">
                    <Label htmlFor="new-department-code">Code</Label>
                    <Input
                        id="new-department-code"
                        value={form.data.code}
                        maxLength={20}
                        placeholder="PROD"
                        className={fieldStyle}
                        onChange={(event) => {
                            form.setData('code', event.target.value);
                            form.clearErrors('code');
                        }}
                        aria-invalid={Boolean(form.errors.code)}
                    />
                    <FieldError
                        id="new-department-code-error"
                        message={form.errors.code}
                    />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="new-department-name">Name</Label>
                    <Input
                        id="new-department-name"
                        value={form.data.name}
                        maxLength={255}
                        placeholder="Production"
                        className={fieldStyle}
                        onChange={(event) => {
                            form.setData('name', event.target.value);
                            form.clearErrors('name');
                        }}
                        aria-invalid={Boolean(form.errors.name)}
                    />
                    <FieldError
                        id="new-department-name-error"
                        message={form.errors.name}
                    />
                </div>
                <Button
                    type="submit"
                    size="sm"
                    variant="outline"
                    className="sm:mt-6"
                    disabled={form.processing}
                >
                    Add department
                </Button>
            </form>
        </section>
    );
}

function DepartmentRow({ department }: { department: Department }) {
    const [editing, setEditing] = useState(false);
    const form = useForm({
        code: department.code,
        name: department.name,
        status: department.status,
    });

    function save(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.clearErrors();
        form.submit(updateDepartment(department.id), {
            preserveScroll: true,
            onSuccess: () => setEditing(false),
        });
    }

    if (!editing) {
        return (
            <TableRow>
                <TableCell className="font-medium">{department.code}</TableCell>
                <TableCell>{department.name}</TableCell>
                <TableCell>
                    <StatusBadge
                        tone={
                            department.status === 'active' ? 'success' : 'muted'
                        }
                    >
                        {department.status === 'active' ? 'Active' : 'Archived'}
                    </StatusBadge>
                </TableCell>
                <TableCell>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        onClick={() => setEditing(true)}
                        aria-label={'Edit ' + department.name}
                    >
                        Edit
                    </Button>
                </TableCell>
            </TableRow>
        );
    }

    return (
        <TableRow>
            <TableCell colSpan={4}>
                <form
                    onSubmit={save}
                    noValidate
                    className="grid gap-3 sm:grid-cols-[8rem_1fr_9rem_auto] sm:items-start"
                    aria-label={'Edit ' + department.name}
                >
                    <div className="grid gap-1">
                        <Input
                            aria-label="Code"
                            value={form.data.code}
                            maxLength={20}
                            className={fieldStyle}
                            onChange={(event) =>
                                form.setData('code', event.target.value)
                            }
                            aria-invalid={Boolean(form.errors.code)}
                        />
                        <FieldError
                            id={'department-code-error-' + department.id}
                            message={form.errors.code}
                        />
                    </div>
                    <div className="grid gap-1">
                        <Input
                            aria-label="Name"
                            value={form.data.name}
                            maxLength={255}
                            className={fieldStyle}
                            onChange={(event) =>
                                form.setData('name', event.target.value)
                            }
                            aria-invalid={Boolean(form.errors.name)}
                        />
                        <FieldError
                            id={'department-name-error-' + department.id}
                            message={form.errors.name}
                        />
                    </div>
                    <Select
                        value={form.data.status}
                        onValueChange={(value) => form.setData('status', value)}
                    >
                        <SelectTrigger aria-label="Status" className="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent position="popper">
                            <SelectItem value="active">Active</SelectItem>
                            <SelectItem value="archived">Archived</SelectItem>
                        </SelectContent>
                    </Select>
                    <div className="flex gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => {
                                form.reset();
                                form.clearErrors();
                                setEditing(false);
                            }}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            size="sm"
                            disabled={form.processing}
                        >
                            Save
                        </Button>
                    </div>
                </form>
            </TableCell>
        </TableRow>
    );
}
