import { Head, useForm, usePage } from '@inertiajs/react';
import type { SubmitEvent } from 'react';
import { z } from 'zod';
import { store } from '@/actions/App/Http/Controllers/Auth/AuthenticatedSessionController';
import AppearanceToggle from '@/components/appearance-toggle';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

const signInSchema = z.object({
    email: z
        .string()
        .trim()
        .min(1, 'Enter your email address.')
        .max(254, 'Use an email address with 254 characters or fewer.')
        .pipe(z.email('Enter a valid email address.')),
    password: z
        .string()
        .refine((value) => value.trim().length > 0, 'Enter your password.'),
});

export default function SignIn() {
    const { flash } = usePage();
    const form = useForm<z.input<typeof signInSchema>>({
        email: '',
        password: '',
    });

    function signIn(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.clearErrors();

        const result = signInSchema.safeParse(form.data);

        if (!result.success) {
            const { email, password } = z.flattenError(
                result.error,
            ).fieldErrors;

            form.setError({
                ...(email && { email: email[0] }),
                ...(password && { password: password[0] }),
            });

            return;
        }

        form.transform(() => result.data);
        form.submit(store(), { onError: () => form.reset('password') });
    }

    return (
        <main className="relative grid min-h-dvh place-items-center bg-background px-6 py-20 text-foreground">
            <Head title="Sign in" />

            <div className="absolute top-5 right-5 sm:top-7 sm:right-7">
                <AppearanceToggle />
            </div>

            <Card
                aria-labelledby="sign-in-title"
                className="w-full max-w-sm gap-6 border-border dark:shadow-none"
            >
                <CardHeader className="gap-1.5">
                    <h1
                        id="sign-in-title"
                        className="text-2xl leading-tight font-semibold tracking-tight"
                    >
                        Welcome back
                    </h1>
                    <CardDescription>
                        Enter your email and password to sign in.
                    </CardDescription>
                </CardHeader>

                <CardContent>
                    {flash.message && (
                        <p
                            role="status"
                            className="mb-4 rounded-md border bg-muted p-3 text-sm"
                        >
                            {flash.message}
                        </p>
                    )}
                    <form onSubmit={signIn} noValidate className="grid gap-5">
                        <div className="grid gap-2">
                            <Label
                                htmlFor="email"
                                data-invalid={
                                    form.errors.email ? true : undefined
                                }
                                className="data-invalid:text-xs data-invalid:text-destructive"
                            >
                                Email
                            </Label>
                            <Input
                                id="email"
                                name="email"
                                type="email"
                                placeholder="name@example.com"
                                autoComplete="username"
                                className="h-10 shadow-none aria-invalid:text-xs aria-invalid:text-destructive aria-invalid:focus-visible:border-destructive dark:bg-muted/50"
                                required
                                value={form.data.email}
                                onChange={(event) => {
                                    form.setData('email', event.target.value);
                                    form.clearErrors('email');
                                }}
                                aria-invalid={Boolean(form.errors.email)}
                                aria-describedby={
                                    form.errors.email
                                        ? 'email-error'
                                        : undefined
                                }
                            />
                            {form.errors.email && (
                                <p
                                    id="email-error"
                                    role="alert"
                                    className="text-xs text-destructive"
                                >
                                    {form.errors.email}
                                </p>
                            )}
                        </div>

                        <div className="grid gap-2">
                            <Label
                                htmlFor="password"
                                data-invalid={
                                    form.errors.password ? true : undefined
                                }
                                className="data-invalid:text-xs data-invalid:text-destructive"
                            >
                                Password
                            </Label>
                            <Input
                                id="password"
                                name="password"
                                type="password"
                                placeholder="Enter your password"
                                autoComplete="current-password"
                                className="h-10 shadow-none aria-invalid:text-xs aria-invalid:text-destructive aria-invalid:focus-visible:border-destructive dark:bg-muted/50"
                                required
                                value={form.data.password}
                                onChange={(event) => {
                                    form.setData(
                                        'password',
                                        event.target.value,
                                    );
                                    form.clearErrors('password');
                                }}
                                aria-invalid={Boolean(form.errors.password)}
                                aria-describedby={
                                    form.errors.password
                                        ? 'password-error'
                                        : undefined
                                }
                            />
                            {form.errors.password && (
                                <p
                                    id="password-error"
                                    role="alert"
                                    className="text-xs text-destructive"
                                >
                                    {form.errors.password}
                                </p>
                            )}
                        </div>

                        <Button
                            type="submit"
                            size="lg"
                            disabled={form.processing}
                            className="w-full"
                        >
                            {form.processing ? 'Signing in…' : 'Sign in'}
                        </Button>
                    </form>
                </CardContent>
            </Card>
        </main>
    );
}
