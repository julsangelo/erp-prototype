import { useId } from 'react';
import { FieldError } from '@/components/inventory/shared';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';

export function ConfigurationInput({
    name,
    label,
    error,
    ...props
}: React.ComponentProps<typeof Input> & {
    name: string;
    label: string;
    error?: string;
}) {
    const id = useId();

    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <Input
                {...props}
                id={id}
                name={name}
                aria-invalid={Boolean(error)}
                aria-describedby={error ? id + '-error' : undefined}
            />
            <FieldError id={id + '-error'} message={error} />
        </div>
    );
}

export function ConfigurationSelect({
    name,
    label,
    value,
    options,
    error,
    allowUnset = false,
    unsetLabel = 'Unspecified',
    onValueChange,
}: {
    name: string;
    label: string;
    value?: string | null;
    options: Record<string, string>;
    error?: string;
    allowUnset?: boolean;
    unsetLabel?: string;
    onValueChange?: (value: string) => void;
}) {
    const id = useId();

    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <Select
                name={name}
                defaultValue={value ?? (allowUnset ? 'unset' : undefined)}
                required={!allowUnset}
                onValueChange={onValueChange}
            >
                <SelectTrigger
                    id={id}
                    aria-invalid={Boolean(error)}
                    aria-describedby={error ? id + '-error' : undefined}
                    className="w-full"
                >
                    <SelectValue placeholder="Select an option" />
                </SelectTrigger>
                <SelectContent>
                    {allowUnset && (
                        <SelectItem value="unset">{unsetLabel}</SelectItem>
                    )}
                    {Object.entries(options).map(([key, text]) => (
                        <SelectItem key={key} value={key}>
                            {text}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
            <FieldError id={id + '-error'} message={error} />
        </div>
    );
}
