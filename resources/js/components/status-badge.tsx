import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

export type StatusTone =
    | 'draft'
    | 'warning'
    | 'success'
    | 'muted'
    | 'danger'
    | 'info';

const tones: Record<StatusTone, string> = {
    draft: 'border-[#d4d4d4] bg-[#fdfdfd] text-[#0a0a0a] dark:border-border dark:bg-muted/30 dark:text-foreground',
    warning:
        'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300',
    success:
        'border-green-200 bg-green-50 text-green-800 dark:border-green-500/30 dark:bg-green-500/10 dark:text-green-300',
    muted: 'border-neutral-200 bg-neutral-100 text-neutral-600 dark:border-border dark:bg-muted dark:text-muted-foreground',
    danger: 'border-red-200 bg-red-50 text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300',
    info: 'border-blue-200 bg-blue-50 text-blue-700 dark:border-blue-500/30 dark:bg-blue-500/10 dark:text-blue-300',
};

export default function StatusBadge({
    tone,
    children,
    className,
}: {
    tone: StatusTone;
    children: ReactNode;
    className?: string;
}) {
    return (
        <span
            data-tone={tone}
            className={cn(
                'inline-flex w-fit shrink-0 items-center rounded-full border px-2 py-0.5 text-xs font-medium whitespace-nowrap',
                tones[tone],
                className,
            )}
        >
            {children}
        </span>
    );
}
