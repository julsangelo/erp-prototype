import { useForm } from '@inertiajs/react';
import type { SubmitEvent } from 'react';
import { SetupColumns } from '@/components/inventory/settings-nav';
import { Badge } from '@/components/ui/badge';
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
import AppLayout from '@/layouts/app-layout';
import { update } from '@/routes/inventory/settings';

type Profile = {
    value: string;
    label: string;
    description: string;
    features: string[];
};

type FeatureGroup = {
    title: string;
    items: { key: string; label: string; help: string; locked: boolean }[];
};

type CostingMethod = { value: string; label: string; available: boolean };

type Settings = {
    business_profile: string;
    features: Record<string, boolean>;
    default_costing_method: string;
    stock_frozen_until: string | null;
    over_receipt_tolerance_pct: number;
    retention_years: number;
    recost_mode: string;
    recost_horizon_days: number;
};

type SettingsForm = {
    business_profile: string;
    features: Record<string, boolean>;
    default_costing_method: string;
    stock_frozen_until: string;
    over_receipt_tolerance_pct: string;
    retention_years: string;
    recost_mode: string;
    recost_horizon_days: string;
};

const fieldStyle =
    'h-10 shadow-none aria-invalid:text-xs aria-invalid:text-destructive aria-invalid:focus-visible:border-destructive dark:bg-muted/50';
const invalidLabel = 'data-invalid:text-xs data-invalid:text-destructive';

export default function InventorySettings({
    settings,
    profiles,
    featureGroups,
    costingMethods,
    retentionOptions,
    recostModes,
}: {
    settings: Settings;
    profiles: Profile[];
    featureGroups: FeatureGroup[];
    costingMethods: CostingMethod[];
    retentionOptions: number[];
    recostModes: { value: string; label: string }[];
}) {
    const form = useForm<SettingsForm>({
        business_profile: settings.business_profile,
        features: settings.features,
        default_costing_method: settings.default_costing_method,
        stock_frozen_until: settings.stock_frozen_until ?? '',
        over_receipt_tolerance_pct: String(settings.over_receipt_tolerance_pct),
        retention_years: String(settings.retention_years),
        recost_mode: settings.recost_mode,
        recost_horizon_days: String(settings.recost_horizon_days),
    });
    const locked = new Set(
        featureGroups.flatMap((group) =>
            group.items.filter((item) => item.locked).map((item) => item.key),
        ),
    );
    const errors = form.errors as Record<string, string | undefined>;

    function pickProfile(profile: Profile) {
        const next: Record<string, boolean> = {};

        for (const group of featureGroups) {
            for (const item of group.items) {
                next[item.key] =
                    profile.features.includes(item.key) ||
                    (locked.has(item.key) && form.data.features[item.key]);
            }
        }

        form.setData((data) => ({
            ...data,
            business_profile: profile.value,
            features: next,
        }));
        form.clearErrors();
    }

    function toggle(key: string, on: boolean) {
        form.setData('features', { ...form.data.features, [key]: on });
        form.clearErrors();
    }

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.clearErrors();
        form.transform((data) => ({
            ...data,
            features: Object.keys(data.features).filter(
                (key) => data.features[key],
            ),
            stock_frozen_until: data.stock_frozen_until || null,
            over_receipt_tolerance_pct: Number(data.over_receipt_tolerance_pct),
            retention_years: Number(data.retention_years),
            recost_horizon_days: Number(data.recost_horizon_days),
        }));
        form.submit(update(), { preserveScroll: true });
    }

    return (
        <AppLayout
            title="Inventory settings"
            breadcrumbs={[
                { label: 'Settings' },
                { label: 'Inventory settings' },
            ]}
        >
            <SetupColumns current="features">
                <form
                    onSubmit={submit}
                    noValidate
                    className="grid max-w-4xl gap-6"
                >
                    <div className="flex flex-wrap items-start justify-between gap-4">
                        <div className="grid gap-1">
                            <h1 className="text-2xl font-semibold tracking-tight">
                                Inventory settings
                            </h1>
                            <p className="text-sm text-muted-foreground">
                                Pick a business profile to pre-set features,
                                then switch any feature on or off. Hidden
                                features hide their menus and fields.
                            </p>
                        </div>
                        <Button
                            type="submit"
                            size="sm"
                            disabled={form.processing}
                        >
                            {form.processing ? 'Saving…' : 'Save settings'}
                        </Button>
                    </div>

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
                            className="grid grid-cols-[repeat(auto-fit,minmax(190px,1fr))] gap-3"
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
                                            'grid min-h-24 content-start gap-1 rounded-lg border p-4 text-left transition-colors focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none ' +
                                            (selected
                                                ? 'border-2 border-primary bg-muted'
                                                : 'border-border hover:bg-muted/50')
                                        }
                                    >
                                        <span className="font-semibold">
                                            {profile.label}
                                        </span>
                                        <span className="text-xs text-muted-foreground">
                                            {profile.description}
                                        </span>
                                    </button>
                                );
                            })}
                        </div>
                        <FieldError
                            id="business-profile-error"
                            message={errors.business_profile}
                        />
                    </section>

                    <FieldError id="features-error" message={errors.features} />
                    {featureGroups.map((group) => (
                        <section
                            key={group.title}
                            aria-label={group.title}
                            className="overflow-hidden rounded-lg border border-border"
                        >
                            <h2 className="border-b border-border bg-muted/50 px-4 py-3 text-[15px] font-semibold">
                                {group.title}
                            </h2>
                            {group.items.map((item) => {
                                const on = Boolean(
                                    form.data.features[item.key],
                                );
                                const error = errors['features.' + item.key];

                                return (
                                    <div
                                        key={item.key}
                                        className="flex items-center justify-between gap-4 border-t border-border/60 px-4 py-3 first:border-t-0"
                                    >
                                        <div className="min-w-0">
                                            <Label
                                                htmlFor={'feature-' + item.key}
                                                className="font-medium"
                                            >
                                                {item.label}
                                                {item.locked && (
                                                    <Badge
                                                        variant="secondary"
                                                        className="ml-1.5"
                                                    >
                                                        Locked: in use
                                                    </Badge>
                                                )}
                                            </Label>
                                            <p
                                                id={'feature-help-' + item.key}
                                                className="mt-0.5 text-xs text-muted-foreground"
                                            >
                                                {item.help}
                                            </p>
                                            <FieldError
                                                id={'feature-error-' + item.key}
                                                message={error}
                                            />
                                        </div>
                                        <Switch
                                            id={'feature-' + item.key}
                                            checked={on}
                                            disabled={item.locked && on}
                                            onCheckedChange={(checked) =>
                                                toggle(item.key, checked)
                                            }
                                            aria-describedby={
                                                'feature-help-' + item.key
                                            }
                                        />
                                    </div>
                                );
                            })}
                        </section>
                    ))}

                    <section
                        aria-labelledby="defaults"
                        className="grid gap-4 rounded-lg border border-border p-4"
                    >
                        <h2 id="defaults" className="text-[15px] font-semibold">
                            Defaults and controls
                        </h2>
                        <div className="grid grid-cols-[repeat(auto-fit,minmax(200px,1fr))] gap-4">
                            <div className="grid content-start gap-2">
                                <Label
                                    htmlFor="default_costing_method"
                                    data-invalid={
                                        Boolean(
                                            errors.default_costing_method,
                                        ) || undefined
                                    }
                                    className={invalidLabel}
                                >
                                    Default costing method
                                </Label>
                                <Select
                                    name="default_costing_method"
                                    value={form.data.default_costing_method}
                                    onValueChange={(value) => {
                                        form.setData(
                                            'default_costing_method',
                                            value,
                                        );
                                        form.clearErrors(
                                            'default_costing_method',
                                        );
                                    }}
                                >
                                    <SelectTrigger
                                        id="default_costing_method"
                                        className={
                                            'w-full data-[size=default]:h-10 ' +
                                            fieldStyle
                                        }
                                        aria-invalid={Boolean(
                                            errors.default_costing_method,
                                        )}
                                        aria-describedby={
                                            errors.default_costing_method
                                                ? 'default_costing_method-error'
                                                : undefined
                                        }
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent position="popper">
                                        {costingMethods.map((method) => (
                                            <SelectItem
                                                key={method.value}
                                                value={method.value}
                                                disabled={!method.available}
                                            >
                                                {method.label}
                                                {!method.available &&
                                                    ' (coming later)'}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <FieldError
                                    id="default_costing_method-error"
                                    message={errors.default_costing_method}
                                />
                            </div>
                            <div className="grid content-start gap-2">
                                <Label
                                    htmlFor="stock_frozen_until"
                                    data-invalid={
                                        Boolean(errors.stock_frozen_until) ||
                                        undefined
                                    }
                                    className={invalidLabel}
                                >
                                    Stock frozen up to
                                </Label>
                                <Input
                                    id="stock_frozen_until"
                                    name="stock_frozen_until"
                                    type="date"
                                    value={form.data.stock_frozen_until}
                                    className={fieldStyle}
                                    onChange={(event) => {
                                        form.setData(
                                            'stock_frozen_until',
                                            event.target.value,
                                        );
                                        form.clearErrors('stock_frozen_until');
                                    }}
                                    aria-invalid={Boolean(
                                        errors.stock_frozen_until,
                                    )}
                                    aria-describedby={
                                        errors.stock_frozen_until
                                            ? 'stock_frozen_until-error'
                                            : undefined
                                    }
                                />
                                <FieldError
                                    id="stock_frozen_until-error"
                                    message={errors.stock_frozen_until}
                                />
                            </div>
                            <div className="grid content-start gap-2">
                                <Label
                                    htmlFor="over_receipt_tolerance_pct"
                                    data-invalid={
                                        Boolean(
                                            errors.over_receipt_tolerance_pct,
                                        ) || undefined
                                    }
                                    className={invalidLabel}
                                >
                                    Over-receipt tolerance (%)
                                </Label>
                                <Input
                                    id="over_receipt_tolerance_pct"
                                    name="over_receipt_tolerance_pct"
                                    type="number"
                                    inputMode="decimal"
                                    min={0}
                                    max={100}
                                    step="0.01"
                                    value={form.data.over_receipt_tolerance_pct}
                                    className={fieldStyle}
                                    onChange={(event) => {
                                        form.setData(
                                            'over_receipt_tolerance_pct',
                                            event.target.value,
                                        );
                                        form.clearErrors(
                                            'over_receipt_tolerance_pct',
                                        );
                                    }}
                                    aria-invalid={Boolean(
                                        errors.over_receipt_tolerance_pct,
                                    )}
                                    aria-describedby={
                                        errors.over_receipt_tolerance_pct
                                            ? 'over_receipt_tolerance_pct-error'
                                            : undefined
                                    }
                                />
                                <FieldError
                                    id="over_receipt_tolerance_pct-error"
                                    message={errors.over_receipt_tolerance_pct}
                                />
                            </div>
                            <div className="grid content-start gap-2">
                                <Label
                                    htmlFor="retention_years"
                                    data-invalid={
                                        Boolean(errors.retention_years) ||
                                        undefined
                                    }
                                    className={invalidLabel}
                                >
                                    Record retention
                                </Label>
                                <Select
                                    name="retention_years"
                                    value={form.data.retention_years}
                                    onValueChange={(value) => {
                                        form.setData('retention_years', value);
                                        form.clearErrors('retention_years');
                                    }}
                                >
                                    <SelectTrigger
                                        id="retention_years"
                                        className={
                                            'w-full data-[size=default]:h-10 ' +
                                            fieldStyle
                                        }
                                        aria-invalid={Boolean(
                                            errors.retention_years,
                                        )}
                                        aria-describedby={
                                            errors.retention_years
                                                ? 'retention_years-error'
                                                : undefined
                                        }
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent position="popper">
                                        {retentionOptions.map((years) => (
                                            <SelectItem
                                                key={years}
                                                value={String(years)}
                                            >
                                                {years} years
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <FieldError
                                    id="retention_years-error"
                                    message={errors.retention_years}
                                />
                            </div>
                            <div className="grid content-start gap-2">
                                <Label
                                    htmlFor="recost_mode"
                                    data-invalid={
                                        Boolean(errors.recost_mode) || undefined
                                    }
                                    className={invalidLabel}
                                >
                                    Recost after back-dated postings
                                </Label>
                                <Select
                                    name="recost_mode"
                                    value={form.data.recost_mode}
                                    onValueChange={(value) => {
                                        form.setData('recost_mode', value);
                                        form.clearErrors('recost_mode');
                                    }}
                                >
                                    <SelectTrigger
                                        id="recost_mode"
                                        className={
                                            'w-full data-[size=default]:h-10 ' +
                                            fieldStyle
                                        }
                                        aria-invalid={Boolean(
                                            errors.recost_mode,
                                        )}
                                        aria-describedby={
                                            errors.recost_mode
                                                ? 'recost_mode-error'
                                                : undefined
                                        }
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent position="popper">
                                        {recostModes.map((mode) => (
                                            <SelectItem
                                                key={mode.value}
                                                value={mode.value}
                                            >
                                                {mode.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <FieldError
                                    id="recost_mode-error"
                                    message={errors.recost_mode}
                                />
                            </div>
                            <div className="grid content-start gap-2">
                                <Label
                                    htmlFor="recost_horizon_days"
                                    data-invalid={
                                        Boolean(errors.recost_horizon_days) ||
                                        undefined
                                    }
                                    className={invalidLabel}
                                >
                                    Recost horizon (days)
                                </Label>
                                <Input
                                    id="recost_horizon_days"
                                    name="recost_horizon_days"
                                    type="number"
                                    inputMode="numeric"
                                    min={1}
                                    max={366}
                                    step="1"
                                    value={form.data.recost_horizon_days}
                                    className={fieldStyle}
                                    onChange={(event) => {
                                        form.setData(
                                            'recost_horizon_days',
                                            event.target.value,
                                        );
                                        form.clearErrors('recost_horizon_days');
                                    }}
                                    aria-invalid={Boolean(
                                        errors.recost_horizon_days,
                                    )}
                                    aria-describedby={
                                        errors.recost_horizon_days
                                            ? 'recost_horizon_days-error'
                                            : undefined
                                    }
                                />
                                <FieldError
                                    id="recost_horizon_days-error"
                                    message={errors.recost_horizon_days}
                                />
                            </div>
                        </div>
                        <p className="text-xs text-muted-foreground">
                            Postings dated on or before the freeze need the
                            back-date permission. LIFO is not offered (PAS 2).
                            Records are never hard-deleted. Recost jobs fix the
                            cost of issues and sales dated after a back-dated
                            posting, up to the horizon (at most 366 days).
                        </p>
                    </section>
                </form>
            </SetupColumns>
        </AppLayout>
    );
}

function FieldError({ id, message }: { id: string; message?: string }) {
    return message ? (
        <p id={id} role="alert" className="text-xs text-destructive">
            {message}
        </p>
    ) : null;
}
