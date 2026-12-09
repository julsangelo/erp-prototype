import { SelectBox } from '@/components/inventory/shared';

export type ChartOption = { code: string; name: string; status: string };

const NONE = '__none';

/** Picks an account from the chart of accounts by code; "None" clears it (inherit the default). */
export default function AccountPicker({
    id,
    value,
    options,
    onChange,
    disabled,
    invalid,
    noneLabel = 'None (use the default)',
    label,
    className = 'h-10',
}: {
    id?: string;
    value: string;
    options: ChartOption[];
    onChange: (code: string) => void;
    disabled?: boolean;
    invalid?: boolean;
    noneLabel?: string;
    label?: string;
    className?: string;
}) {
    const known =
        value === '' || options.some((option) => option.code === value);

    return (
        <SelectBox
            id={id}
            label={label}
            value={value === '' ? NONE : value}
            disabled={disabled}
            invalid={invalid}
            className={className}
            onChange={(next) => onChange(next === NONE ? '' : next)}
            options={[
                { value: NONE, label: noneLabel },
                ...(known
                    ? []
                    : [{ value, label: value + ' · not a postable account' }]),
                ...options.map((option) => ({
                    value: option.code,
                    label:
                        option.code +
                        ' · ' +
                        option.name +
                        (option.status === 'needs_review'
                            ? ' (needs review)'
                            : ''),
                })),
            ]}
        />
    );
}
