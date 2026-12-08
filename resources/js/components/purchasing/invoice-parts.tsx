import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { FieldError } from '@/components/inventory/shared';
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
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';

type PostRoute = { url: string; method: 'post' };

/**
 * A button that opens a dialog asking for a reason or note, then posts it to the route.
 */
export function ReasonButton({
    id,
    label,
    title,
    description,
    route,
    field = 'reason',
    fieldLabel = 'Reason',
    submitLabel,
    optional,
    variant = 'outline',
    disabled,
}: {
    id: string;
    label: string;
    title: string;
    description: string;
    route: PostRoute;
    field?: 'reason' | 'note';
    fieldLabel?: string;
    submitLabel?: string;
    optional?: boolean;
    variant?: 'default' | 'outline' | 'destructive';
    disabled?: boolean;
}) {
    const [open, setOpen] = useState(false);
    const form = useForm<Record<string, string>>({ [field]: '' });
    const error = form.errors[field];

    return (
        <AlertDialog
            open={open}
            onOpenChange={(next) => {
                if (!form.processing) {
                    setOpen(next);
                }
            }}
        >
            <AlertDialogTrigger asChild>
                <Button variant={variant} size="sm" disabled={disabled}>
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
                <div className="grid gap-1.5">
                    <Label htmlFor={id}>
                        {fieldLabel}
                        {optional && (
                            <span className="ml-1 text-muted-foreground">
                                (optional)
                            </span>
                        )}
                    </Label>
                    <textarea
                        id={id}
                        value={form.data[field]}
                        onChange={(event) =>
                            form.setData(field, event.target.value)
                        }
                        maxLength={500}
                        rows={3}
                        aria-invalid={error ? true : undefined}
                        aria-describedby={id + '-error'}
                        className="rounded-md border border-input bg-transparent px-3 py-2 text-sm outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 aria-invalid:border-destructive dark:bg-muted/50"
                    />
                    <FieldError id={id + '-error'} message={error} />
                </div>
                <AlertDialogFooter>
                    <AlertDialogCancel disabled={form.processing}>
                        Keep as is
                    </AlertDialogCancel>
                    <Button
                        variant={
                            variant === 'destructive'
                                ? 'destructive'
                                : 'default'
                        }
                        disabled={form.processing}
                        onClick={() =>
                            form.submit(route, {
                                preserveScroll: true,
                                onSuccess: () => {
                                    setOpen(false);
                                    form.reset();
                                },
                            })
                        }
                    >
                        {submitLabel ?? label}
                    </Button>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}

export function Notice({
    tone,
    title,
    children,
}: {
    tone: 'danger' | 'warning' | 'info';
    title: string;
    children: ReactNode;
}) {
    return (
        <section
            role="status"
            className={cn(
                'grid gap-1 rounded-lg border px-4 py-3 text-sm',
                tone === 'danger' &&
                    'border-red-200 bg-red-50 text-red-800 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-200',
                tone === 'warning' &&
                    'border-amber-200 bg-amber-50 text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200',
                tone === 'info' &&
                    'border-blue-200 bg-blue-50 text-blue-900 dark:border-blue-500/30 dark:bg-blue-500/10 dark:text-blue-200',
            )}
        >
            <h2 className="font-semibold">{title}</h2>
            <p>{children}</p>
        </section>
    );
}

export function InfoCard({
    title,
    children,
}: {
    title: string;
    children: ReactNode;
}) {
    return (
        <section className="grid content-start gap-3 rounded-lg border border-border p-4">
            <h2 className="text-[15px] font-semibold">{title}</h2>
            <div className="grid gap-2 text-sm">{children}</div>
        </section>
    );
}

export function InfoRow({
    label,
    children,
}: {
    label: string;
    children: ReactNode;
}) {
    return (
        <dl className="grid gap-0.5 sm:grid-cols-[8rem_1fr] sm:gap-3">
            <dt className="text-muted-foreground">{label}</dt>
            <dd>{children}</dd>
        </dl>
    );
}

export function Total({
    label,
    strong,
    minus,
    symbol = '₱',
    children,
}: {
    label: string;
    strong?: boolean;
    minus?: boolean;
    symbol?: string;
    /** Null when the user may not see prices: shown as a dash. */
    children: string | null;
}) {
    return (
        <div
            className={cn(
                'flex justify-between gap-3',
                strong && 'border-t border-border pt-1.5 font-semibold',
            )}
        >
            <dt className={strong ? '' : 'text-muted-foreground'}>{label}</dt>
            <dd className="whitespace-nowrap tabular-nums">
                {children === null
                    ? '—'
                    : (minus ? '−' : '') + symbol + children}
            </dd>
        </div>
    );
}

/** Currency prefix: "₱" for pesos, else "USD ". */
export function currencySymbol(currency: string): string {
    return currency === 'PHP' ? '₱' : currency + ' ';
}
