import { useForm } from '@inertiajs/react';
import type { SubmitEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { RouteDefinition } from '@/wayfinder';
import FieldError from './field-error';
import { fieldStyle } from './format';

/** One-line form: a reason and a button that posts it (cancel, close). */
export default function ReasonForm({
    label,
    action,
    buttonLabel,
}: {
    label: string;
    action: RouteDefinition<'post'>;
    buttonLabel: string;
}) {
    const form = useForm({ reason: '' });

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.submit(action, {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    }

    return (
        <form onSubmit={submit} className="flex flex-wrap items-start gap-2">
            <div className="grid gap-1">
                <Input
                    aria-label={label}
                    placeholder={label}
                    value={form.data.reason}
                    maxLength={500}
                    onChange={(event) =>
                        form.setData('reason', event.target.value)
                    }
                    aria-invalid={Boolean(form.errors.reason)}
                    className={fieldStyle + ' w-72'}
                />
                <FieldError id="reason-error" message={form.errors.reason} />
            </div>
            <Button
                type="submit"
                variant="outline"
                size="sm"
                className="h-10"
                disabled={form.processing}
            >
                {buttonLabel}
            </Button>
        </form>
    );
}
