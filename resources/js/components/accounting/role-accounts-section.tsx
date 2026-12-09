import { Link } from '@inertiajs/react';
import { index as accountMapping } from '@/routes/accounting/mapping';

export type RoleAccount = {
    role: string;
    label: string;
    code: string | null;
    name: string | null;
};

/** Read-only list of the accounts a module posts to, with a link to Accounting › Account mapping. */
export default function RoleAccountsSection({
    accounts,
}: {
    accounts: RoleAccount[];
}) {
    return (
        <section
            aria-labelledby="role-accounts"
            className="grid gap-3 rounded-lg border border-border p-4"
        >
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <h2 id="role-accounts" className="text-[15px] font-semibold">
                    Accounts
                </h2>
                <Link
                    href={accountMapping().url}
                    className="text-sm underline underline-offset-4"
                >
                    Open account mapping
                </Link>
            </div>
            <p className="text-sm text-muted-foreground">
                Purchasing posts to these accounts. They are set in Accounting ›
                Account mapping.
            </p>
            <dl className="grid gap-x-4 gap-y-1.5 text-sm sm:grid-cols-[14rem_1fr]">
                {accounts.map((account) => (
                    <div key={account.role} className="contents">
                        <dt className="text-muted-foreground">
                            {account.label}{' '}
                            <span className="font-mono text-xs">
                                {account.role}
                            </span>
                        </dt>
                        <dd>
                            {account.code === null ? (
                                <span className="text-destructive">
                                    No account mapped
                                </span>
                            ) : (
                                <>
                                    <span className="font-mono">
                                        {account.code}
                                    </span>{' '}
                                    {account.name}
                                </>
                            )}
                        </dd>
                    </div>
                ))}
            </dl>
        </section>
    );
}
