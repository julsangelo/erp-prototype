import { Link, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { PageHeader } from '@/components/inventory/shared';
import AppLayout from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { index as categories } from '@/routes/inventory/categories';
import { index as openingBalances } from '@/routes/inventory/opening-balances';
import { index as reasonCodes } from '@/routes/inventory/reason-codes';
import { edit as features } from '@/routes/inventory/settings';
import { index as uoms } from '@/routes/inventory/uoms';
import { index as warehouses } from '@/routes/inventory/warehouses';

export type SettingsSection =
    | 'features'
    | 'warehouses'
    | 'uoms'
    | 'categories'
    | 'reason-codes'
    | 'opening-balances';

const sections: { key: SettingsSection; label: string; href: () => string }[] =
    [
        {
            key: 'features',
            label: 'Inventory features',
            href: () => features().url,
        },
        {
            key: 'warehouses',
            label: 'Warehouses & locations',
            href: () => warehouses().url,
        },
        { key: 'uoms', label: 'Units of measure', href: () => uoms().url },
        {
            key: 'categories',
            label: 'Item categories',
            href: () => categories().url,
        },
        {
            key: 'reason-codes',
            label: 'Reason codes',
            href: () => reasonCodes().url,
        },
        {
            key: 'opening-balances',
            label: 'Opening balances',
            href: () => openingBalances().url,
        },
    ];

/** In-page sub-navigation of the inventory setup screens (the sidebar stays on "Inventory settings"). */
export function SettingsNav({ current }: { current: SettingsSection }) {
    return (
        <nav
            aria-label="Settings sections"
            className="flex w-full flex-col gap-0.5 md:w-[200px] md:shrink-0"
        >
            {sections.map((section) => {
                const active = section.key === current;

                return (
                    <Link
                        key={section.key}
                        href={section.href()}
                        aria-current={active ? 'page' : undefined}
                        className={cn(
                            'flex min-h-9 items-center rounded-md px-2.5 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none',
                            active
                                ? 'bg-muted font-semibold'
                                : 'hover:bg-muted/60',
                        )}
                    >
                        {section.label}
                    </Link>
                );
            })}
        </nav>
    );
}

/** Page shell of a setup screen: breadcrumb, header, sub-nav on the left and the content on the right. */
export function SetupShell({
    title,
    subtitle,
    current,
    actions,
    breadcrumb,
    children,
}: {
    title: string;
    subtitle?: ReactNode;
    current: SettingsSection;
    actions?: ReactNode;
    breadcrumb?: string;
    children: ReactNode;
}) {
    return (
        <AppLayout
            title={title}
            breadcrumbs={[
                { label: 'Settings' },
                { label: 'Inventory settings', href: features().url },
                { label: breadcrumb ?? title },
            ]}
        >
            <PageHeader title={title} subtitle={subtitle} actions={actions} />
            <SetupColumns current={current}>{children}</SetupColumns>
        </AppLayout>
    );
}

export function SetupColumns({
    current,
    children,
}: {
    current: SettingsSection;
    children: ReactNode;
}) {
    return (
        <div className="flex flex-col items-start gap-8 md:flex-row">
            <SettingsNav current={current} />
            <div className="grid w-full min-w-0 flex-1 gap-5">{children}</div>
        </div>
    );
}

/** Errors on fields that are not shown next to an input (e.g. `location`, `import`). */
export function ErrorNotice({ fields }: { fields: string[] }) {
    const { errors } = usePage().props as {
        errors?: Record<string, string | undefined>;
    };
    const messages = fields
        .map((field) => errors?.[field])
        .filter((message): message is string => Boolean(message));

    return messages.length > 0 ? (
        <div
            role="alert"
            className="rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300"
        >
            {messages.map((message) => (
                <p key={message}>{message}</p>
            ))}
        </div>
    ) : null;
}

export function Card({
    title,
    description,
    actions,
    children,
    className,
    labelledBy,
}: {
    title?: ReactNode;
    description?: ReactNode;
    actions?: ReactNode;
    children: ReactNode;
    className?: string;
    labelledBy?: string;
}) {
    return (
        <section
            aria-labelledby={labelledBy}
            className={cn(
                'grid min-w-0 gap-3 rounded-lg border border-border px-5 py-4',
                className,
            )}
        >
            {(title || actions) && (
                <div className="flex flex-wrap items-start justify-between gap-2">
                    <div className="grid gap-0.5">
                        {title && (
                            <h2
                                id={labelledBy}
                                className="text-[15px] font-semibold"
                            >
                                {title}
                            </h2>
                        )}
                        {description && (
                            <p className="text-sm text-muted-foreground">
                                {description}
                            </p>
                        )}
                    </div>
                    {actions && (
                        <div className="flex flex-wrap gap-2">{actions}</div>
                    )}
                </div>
            )}
            {children}
        </section>
    );
}

export function CheckboxField({
    id,
    label,
    checked,
    onChange,
    disabled,
}: {
    id: string;
    label: ReactNode;
    checked: boolean;
    onChange: (checked: boolean) => void;
    disabled?: boolean;
}) {
    return (
        <label htmlFor={id} className="flex items-center gap-2 text-sm">
            <input
                id={id}
                type="checkbox"
                checked={checked}
                disabled={disabled}
                onChange={(event) => onChange(event.target.checked)}
                className="size-4 rounded border-border accent-primary"
            />
            {label}
        </label>
    );
}

export const tableHead = 'bg-muted/60';
export const codeCell = 'font-mono text-xs';
