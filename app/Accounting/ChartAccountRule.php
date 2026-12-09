<?php

namespace App\Accounting;

use App\Models\GlAccount;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A code picked from the chart of accounts for a role: it must be in the company's chart, not a header, not archived
 * and of a type the role accepts ("<role> needs a postable <type> account."). $unchanged is the value already saved:
 * resubmitting it unchanged is not validated again, so an edit of another field never trips over an old code.
 */
final readonly class ChartAccountRule implements ValidationRule
{
    public function __construct(private string $role, private ?string $unchanged = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if ($this->unchanged !== null && is_scalar($value) && trim((string) $value) === trim($this->unchanged)) {
            return;
        }

        $account = is_scalar($value) ? app(ChartResolver::class)->accountByCode(trim((string) $value)) : null;

        if ($account === null) {
            $fail('Choose an account from the chart of accounts.');

            return;
        }

        $refusal = app(AccountMapper::class)->refusal($this->role, $account);

        if ($refusal !== null) {
            $fail($refusal);
        }
    }

    /**
     * Accounts a picker offers for the role: postable-type, not header, not archived.
     *
     * @return list<array{code: string, name: string, status: string}>
     */
    public static function options(string $role): array
    {
        $definition = AccountRoles::get($role);
        $mapper = app(AccountMapper::class);

        return array_values(GlAccount::query()
            ->where('company_id', app(ChartResolver::class)->companyId())
            ->whereIn('type', array_map(fn ($type): string => $type->value, $definition->types))
            ->orderBy('code')
            ->get()
            ->filter(fn (GlAccount $account): bool => $mapper->refusal($role, $account) === null)
            ->map(fn (GlAccount $account): array => ['code' => $account->code, 'name' => $account->name, 'status' => $account->status->value])
            ->all());
    }
}
