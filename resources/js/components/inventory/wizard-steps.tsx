import { Fragment } from 'react';
import { cn } from '@/lib/utils';

const STEPS = ['Upload', 'Validate', 'Review', 'Post'];

/** Opening-balance wizard steps; `current` is 1-based, steps before it show a check mark. `done` marks all complete. */
export function WizardSteps({
    current,
    done = false,
}: {
    current: number;
    done?: boolean;
}) {
    return (
        <ol
            aria-label="Import steps"
            className="flex flex-wrap items-center gap-2 text-[13px]"
        >
            {STEPS.map((label, index) => {
                const step = index + 1;
                const complete = done || step < current;
                const active = !done && step === current;

                return (
                    <Fragment key={label}>
                        {index > 0 && (
                            <li
                                aria-hidden="true"
                                className="text-muted-foreground/60"
                            >
                                —
                            </li>
                        )}
                        <li
                            aria-current={active ? 'step' : undefined}
                            className={cn(
                                'flex items-center gap-2',
                                !complete && !active && 'text-muted-foreground',
                            )}
                        >
                            <span
                                className={cn(
                                    'grid size-[22px] place-items-center rounded-full text-xs',
                                    complete || active
                                        ? 'bg-primary text-primary-foreground'
                                        : 'border border-border',
                                )}
                            >
                                {complete ? '✓' : step}
                            </span>
                            {label}
                        </li>
                    </Fragment>
                );
            })}
        </ol>
    );
}

export function Kpi({
    label,
    value,
    hint,
}: {
    label: string;
    value: string;
    hint?: string;
}) {
    return (
        <div className="rounded-lg border border-border px-4 py-3.5">
            <p className="text-[13px] text-muted-foreground">{label}</p>
            <p className="mt-1 text-[22px] font-semibold tabular-nums">
                {value}
            </p>
            {hint && (
                <p className="mt-0.5 text-xs text-muted-foreground">{hint}</p>
            )}
        </div>
    );
}
