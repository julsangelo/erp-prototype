import { Head, useForm } from '@inertiajs/react';
import type { SubmitEvent } from 'react';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { setup } from '@/routes/password';

export default function PasswordSetup({
    email,
    token,
}: {
    email: string;
    token: string;
}) {
    const form = useForm({
        email,
        token,
        password: '',
        password_confirmation: '',
    });

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.submit(setup(), {
            onError: () => form.reset('password', 'password_confirmation'),
        });
    }

    return (
        <main className="grid min-h-dvh place-items-center bg-background p-6">
            <Head title="Set your password" />
            <Card className="w-full max-w-sm">
                <CardHeader>
                    <CardTitle>
                        <h1>Set your password</h1>
                    </CardTitle>
                    <CardDescription>
                        Choose a password to finish setting up your account.
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <form onSubmit={submit} className="grid gap-4">
                        <div className="grid gap-2">
                            <Label htmlFor="email">Email</Label>
                            <Input
                                id="email"
                                type="email"
                                required
                                autoComplete="username"
                                value={form.data.email}
                                onChange={(event) =>
                                    form.setData('email', event.target.value)
                                }
                                aria-invalid={Boolean(form.errors.email)}
                                aria-describedby={
                                    form.errors.email
                                        ? 'setup-email-error'
                                        : undefined
                                }
                            />
                            {form.errors.email && (
                                <p
                                    id="setup-email-error"
                                    role="alert"
                                    className="text-sm text-destructive"
                                >
                                    {form.errors.email}
                                </p>
                            )}
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="password">Password</Label>
                            <Input
                                id="password"
                                type="password"
                                required
                                minLength={12}
                                autoComplete="new-password"
                                value={form.data.password}
                                onChange={(event) =>
                                    form.setData('password', event.target.value)
                                }
                                aria-invalid={Boolean(form.errors.password)}
                                aria-describedby={
                                    form.errors.password
                                        ? 'setup-password-error'
                                        : undefined
                                }
                            />
                            {form.errors.password && (
                                <p
                                    id="setup-password-error"
                                    role="alert"
                                    className="text-sm text-destructive"
                                >
                                    {form.errors.password}
                                </p>
                            )}
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="password-confirmation">
                                Confirm password
                            </Label>
                            <Input
                                id="password-confirmation"
                                type="password"
                                required
                                autoComplete="new-password"
                                value={form.data.password_confirmation}
                                onChange={(event) =>
                                    form.setData(
                                        'password_confirmation',
                                        event.target.value,
                                    )
                                }
                            />
                        </div>
                        {form.errors.token && (
                            <p
                                role="alert"
                                className="text-sm text-destructive"
                            >
                                {form.errors.token}
                            </p>
                        )}
                        <Button type="submit" disabled={form.processing}>
                            {form.processing ? 'Saving…' : 'Set password'}
                        </Button>
                    </form>
                </CardContent>
            </Card>
        </main>
    );
}
