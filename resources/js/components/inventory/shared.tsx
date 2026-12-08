import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
    AlertDialogTrigger,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import {
    Pagination,
    PaginationContent,
    PaginationEllipsis,
    PaginationItem,
    PaginationLink,
} from '@/components/ui/pagination';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { cn } from '@/lib/utils';
import type { Paginator } from '@/types/inventory';

export const fieldStyle =
    'h-10 shadow-none aria-invalid:text-xs aria-invalid:text-destructive aria-invalid:focus-visible:border-destructive dark:bg-muted/50';
export const invalidLabel =
    'data-invalid:text-xs data-invalid:text-destructive';
export const numCell = 'text-right tabular-nums';

export function FieldError({ id, message }: { id?: string; message?: string }) {
    return message ? (
        <p id={id} role="alert" className="text-xs text-destructive">
            {message}
        </p>
    ) : null;
}

export function PageHeader({
    title,
    subtitle,
    actions,
}: {
    title: string;
    subtitle?: ReactNode;
    actions?: ReactNode;
}) {
    return (
        <div className="flex flex-wrap items-start justify-between gap-4">
            <div className="grid gap-1">
                <h1 className="text-2xl font-semibold tracking-tight">
                    {title}
                </h1>
                {subtitle && (
                    <p className="text-sm text-muted-foreground">{subtitle}</p>
                )}
            </div>
            {actions && <div className="flex flex-wrap gap-2">{actions}</div>}
        </div>
    );
}

export function SelectBox({
    id,
    value,
    onChange,
    options,
    placeholder,
    disabled,
    invalid,
    className,
    size,
    label,
}: {
    id?: string;
    value: string;
    onChange: (value: string) => void;
    options: { value: string; label: string }[];
    placeholder?: string;
    disabled?: boolean;
    invalid?: boolean;
    className?: string;
    size?: 'sm' | 'default';
    label?: string;
}) {
    return (
        <Select value={value} onValueChange={onChange} disabled={disabled}>
            <SelectTrigger
                id={id}
                size={size}
                aria-label={label}
                aria-invalid={invalid}
                className={cn('w-full', className)}
            >
                <SelectValue placeholder={placeholder} />
            </SelectTrigger>
            <SelectContent position="popper">
                {options.map((option) => (
                    <SelectItem key={option.value} value={option.value}>
                        {option.label}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

export function TabBar<T extends string>({
    label,
    tabs,
    value,
    onChange,
}: {
    label: string;
    tabs: { key: T; label: string; count?: number }[];
    value: T;
    onChange: (key: T) => void;
}) {
    return (
        <div
            role="tablist"
            aria-label={label}
            className="flex flex-wrap gap-1 border-b border-border"
        >
            {tabs.map((tab) => {
                const selected = tab.key === value;

                return (
                    <button
                        key={tab.key}
                        type="button"
                        role="tab"
                        id={'tab-' + tab.key}
                        aria-selected={selected}
                        aria-controls={'panel-' + tab.key}
                        onClick={() => onChange(tab.key)}
                        className={cn(
                            '-mb-px border-b-2 px-3 py-2 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none',
                            selected
                                ? 'border-primary font-semibold'
                                : 'border-transparent text-muted-foreground hover:text-foreground',
                        )}
                    >
                        {tab.label}
                        {tab.count !== undefined && (
                            <span className="ml-1.5 text-xs text-muted-foreground tabular-nums">
                                {tab.count}
                            </span>
                        )}
                    </button>
                );
            })}
        </div>
    );
}

export function ConfirmButton({
    label,
    title,
    description,
    onConfirm,
    variant = 'default',
    disabled,
}: {
    label: string;
    title: string;
    description: string;
    onConfirm: () => void;
    variant?: 'default' | 'outline' | 'destructive';
    disabled?: boolean;
}) {
    return (
        <AlertDialog>
            <AlertDialogTrigger asChild>
                <Button
                    type="button"
                    size="sm"
                    variant={variant}
                    disabled={disabled}
                >
                    {label}
                </Button>
            </AlertDialogTrigger>
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle>{title}</AlertDialogTitle>
                    <AlertDialogDescription>
                        {description}
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <AlertDialogFooter>
                    <AlertDialogCancel>Keep as is</AlertDialogCancel>
                    <AlertDialogAction onClick={onConfirm}>
                        {label}
                    </AlertDialogAction>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}

export function PageNav({
    data,
    noun,
    href,
}: {
    data: Paginator<unknown>;
    noun: string;
    href: (page: number) => string;
}) {
    const { current_page: current, last_page: last } = data;
    const pages = Array.from(
        new Set([1, current - 1, current, current + 1, last]),
    )
        .filter((page) => page >= 1 && page <= last)
        .sort((a, b) => a - b);

    return (
        <div className="flex flex-wrap items-center justify-between gap-3">
            <p role="status" className="text-sm text-muted-foreground">
                {data.total === 0
                    ? '0 ' + noun
                    : 'Showing ' +
                      data.from +
                      '–' +
                      data.to +
                      ' of ' +
                      data.total +
                      ' ' +
                      noun}
            </p>
            {last > 1 && (
                <Pagination className="w-auto" aria-label="Pagination">
                    <PaginationContent>
                        <PaginationItem>
                            {current > 1 ? (
                                <PaginationLink asChild size="sm">
                                    <Link
                                        href={href(current - 1)}
                                        preserveScroll
                                    >
                                        Previous
                                    </Link>
                                </PaginationLink>
                            ) : (
                                <Button size="sm" variant="ghost" disabled>
                                    Previous
                                </Button>
                            )}
                        </PaginationItem>
                        {pages.map((page, position) => (
                            <PaginationItem
                                key={page}
                                className="hidden items-center sm:flex"
                            >
                                {position > 0 &&
                                    page - pages[position - 1] > 1 && (
                                        <PaginationEllipsis />
                                    )}
                                <PaginationLink
                                    isActive={page === current}
                                    asChild
                                    size="icon-sm"
                                >
                                    <Link
                                        href={href(page)}
                                        preserveScroll
                                        aria-label={'Page ' + page}
                                    >
                                        {page}
                                    </Link>
                                </PaginationLink>
                            </PaginationItem>
                        ))}
                        <PaginationItem>
                            {current < last ? (
                                <PaginationLink asChild size="sm">
                                    <Link
                                        href={href(current + 1)}
                                        preserveScroll
                                    >
                                        Next
                                    </Link>
                                </PaginationLink>
                            ) : (
                                <Button size="sm" variant="ghost" disabled>
                                    Next
                                </Button>
                            )}
                        </PaginationItem>
                    </PaginationContent>
                </Pagination>
            )}
        </div>
    );
}

export function Kpi({
    label,
    value,
    note,
    tone,
}: {
    label: string;
    value: ReactNode;
    note?: ReactNode;
    tone?: 'danger' | 'success';
}) {
    return (
        <div className="grid gap-1 rounded-md border border-border p-4">
            <p className="text-xs text-muted-foreground">{label}</p>
            <p
                className={cn(
                    'text-xl font-semibold tabular-nums',
                    tone === 'danger' && 'text-destructive',
                    tone === 'success' && 'text-green-700 dark:text-green-400',
                )}
            >
                {value}
            </p>
            {note && <p className="text-xs text-muted-foreground">{note}</p>}
        </div>
    );
}

/** Query object without empty values, for Wayfinder `query` options. */
export function cleanQuery(
    values: Record<string, string | number | null | undefined>,
): Record<string, string | number> {
    return Object.fromEntries(
        Object.entries(values).filter(
            ([, value]) =>
                value !== null && value !== undefined && value !== '',
        ),
    ) as Record<string, string | number>;
}

export const lotStatusTones: Record<
    string,
    'success' | 'warning' | 'danger' | 'muted'
> = {
    released: 'success',
    available: 'success',
    quarantine: 'warning',
    blocked: 'danger',
    rejected: 'danger',
    expired: 'muted',
};

export type TaxpayerHeaderData = {
    taxpayer: string;
    tin: string;
    branch: string;
    address: string;
    software: string;
    printed_by: string;
    printed_at: string;
};

export function TaxpayerHeader({ header }: { header: TaxpayerHeaderData }) {
    const rows: [string, string][] = [
        ['Taxpayer', header.taxpayer],
        ['TIN', header.tin],
        ['Branch', header.branch],
        ['Address', header.address],
        ['Software', header.software],
        ['Printed by', header.printed_by + ' · ' + header.printed_at],
    ];

    return (
        <dl className="grid gap-x-6 gap-y-1 rounded-md border border-border p-4 text-sm sm:grid-cols-[7rem_1fr_7rem_1fr]">
            {rows.map(([label, value]) => (
                <div key={label} className="contents">
                    <dt className="text-muted-foreground">{label}</dt>
                    <dd>{value}</dd>
                </div>
            ))}
        </dl>
    );
}
