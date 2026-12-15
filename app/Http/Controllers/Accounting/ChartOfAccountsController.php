<?php

namespace App\Http\Controllers\Accounting;

use App\Accounting\AccountRoles;
use App\Accounting\ChartBootstrapper;
use App\Accounting\ChartResolver;
use App\Accounting\Enums\AccountStatus;
use App\Accounting\Enums\AccountType;
use App\Accounting\Enums\MappingScope;
use App\Http\Controllers\Controller;
use App\Models\AccountingSetting;
use App\Models\AccountRoleMapping;
use App\Models\GlAccount;
use App\Models\ItemCategory;
use App\Models\ReasonCode;
use App\Models\Warehouse;
use App\Purchasing\Enums\PurchasingProfile;
use App\Support\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Accounting › Chart of accounts: list by type, add, rename, review imported codes and archive. The code locks
 * after the first journal line; the name can always change. Archive needs no pending or posted journal lines and
 * no role mapped to the account.
 */
class ChartOfAccountsController extends Controller
{
    public function __construct(
        private readonly ChartResolver $chart,
        private readonly ChartBootstrapper $bootstrapper,
    ) {}

    public function index(): Response
    {
        Gate::authorize('accounting.ledger.view');
        $companyId = $this->companyId();
        $accounts = GlAccount::query()->where('company_id', $companyId)->orderBy('code')->get();
        $used = $this->usedCodes($companyId);
        $roles = $this->rolesByAccount($companyId);
        $settings = AccountingSetting::forCompany($companyId);
        $profile = $this->bootstrapper->profile($companyId);
        $mappedRoles = AccountRoleMapping::query()->where('company_id', $companyId)->where('scope_type', MappingScope::Company)->pluck('role')->all();
        $overrides = AccountRoleMapping::query()->where('company_id', $companyId)->where('scope_type', '!=', MappingScope::Company)
            ->selectRaw('role, count(*) as aggregate')->groupBy('role')->pluck('aggregate', 'role');

        return Inertia::render('accounting/chart/index', [
            'accounts' => $this->rows($accounts, $used, $roles),
            'stats' => [
                'accounts' => $accounts->count(),
                'postable' => $accounts->filter(fn (GlAccount $account): bool => ! $account->is_header && $account->status !== AccountStatus::Archived)->count(),
                'headers' => $accounts->where('is_header', true)->count(),
                'needs_review' => $accounts->where('status', AccountStatus::NeedsReview)->count(),
                'unmapped_roles' => count(AccountRoles::all()) - count(array_unique($mappedRoles)),
            ],
            'review' => $accounts->where('status', AccountStatus::NeedsReview)->values()->map(fn (GlAccount $account): array => [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type->value,
                'lines' => $this->lineCount($account),
            ])->all(),
            'roles' => array_map(function (string $key) use ($overrides): array {
                $definition = AccountRoles::get($key);
                $account = $this->chart->companyAccount($key);

                return [
                    'key' => $key,
                    'note' => $definition->mergedFrom ?? (($overrides[$key] ?? 0) > 0 ? "{$overrides[$key]} overrides" : null),
                    'code' => $account?->code,
                ];
            }, ['inventory', 'cogs', 'grni', 'ap', 'input_vat', 'ewt_payable', 'asset_clearing', 'accrued_landed_cost', 'ppv', 'supplier_advances', 'opening_balance']),
            'profile' => ['value' => $profile->value, 'label' => $profile->label()],
            'seeded' => [
                'profile' => PurchasingProfile::tryFrom((string) $settings->chart_profile)?->label(),
                'at' => $settings->chart_seeded_at?->format('j M Y'),
            ],
            'types' => array_map(fn (AccountType $type): array => ['value' => $type->value, 'label' => $type->label(), 'plural' => $type->pluralLabel()], AccountType::cases()),
            'can' => [
                'manage' => Gate::allows('accounting.accounts.manage'),
                'load' => Gate::any(['accounting.accounts.manage', 'accounting.settings.manage']),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('accounting.accounts.manage');
        $companyId = $this->companyId();
        $data = $request->validate([
            'code' => ['required', 'string', 'max:10', 'regex:'.GlAccount::CODE_PATTERN, Rule::unique('gl_accounts', 'code')->where('company_id', $companyId)],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::enum(AccountType::class)],
            'parent_id' => ['nullable', 'integer', Rule::exists('gl_accounts', 'id')->where('company_id', $companyId)->where('is_header', true)],
            'is_header' => ['boolean'],
            'is_control' => ['boolean'],
        ], $this->messages());

        $parent = isset($data['parent_id']) ? GlAccount::query()->find((int) $data['parent_id']) : null;
        $type = AccountType::from((string) $data['type']);
        $account = new GlAccount([
            'company_id' => $companyId,
            'code' => (string) $data['code'],
            'name' => trim((string) $data['name']),
            'type' => $type,
            'normal_balance' => $type->normalBalance(),
            'parent_id' => $parent?->id,
            'is_header' => (bool) ($data['is_header'] ?? false),
            'is_control' => (bool) ($data['is_control'] ?? false),
            'status' => AccountStatus::Active,
        ]);
        $account->created_by = $request->user()?->id;
        $account->save();

        ActivityLogger::record('accounting.account.created', $account, "Added account {$account->label()}.", ['after' => $this->snapshot($account)]);
        $warning = GlAccount::prefixWarning($account->code, $parent);
        Inertia::flash('message', trim("Account {$account->code} added. ".($warning ?? '')));

        return to_route('accounting.accounts.index');
    }

    public function update(Request $request, GlAccount $account): RedirectResponse
    {
        Gate::authorize('accounting.accounts.manage');
        $companyId = $this->companyId();
        abort_unless($account->company_id === $companyId, 404);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:10', 'regex:'.GlAccount::CODE_PATTERN, Rule::unique('gl_accounts', 'code')->where('company_id', $companyId)->ignore($account->id)],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::enum(AccountType::class)],
            'parent_id' => ['nullable', 'integer', Rule::exists('gl_accounts', 'id')->where('company_id', $companyId)->where('is_header', true)],
            'is_control' => ['boolean'],
        ], $this->messages());

        $warning = DB::transaction(function () use ($request, $data, $account): ?string {
            $account = GlAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $before = $this->snapshot($account);
            $code = (string) $data['code'];
            $type = AccountType::from((string) $data['type']);
            $parentId = isset($data['parent_id']) ? (int) $data['parent_id'] : null;

            if ($code !== $account->code && $account->hasJournalLines()) {
                $this->fail('code', "The code of {$account->code} is locked: journal lines already use it. You can still rename the account.");
            }

            if ($parentId === $account->id) {
                $this->fail('parent_id', 'An account cannot be its own parent.');
            }

            if ($parentId !== null && in_array($account->id, $this->ancestorIds($parentId), true)) {
                $this->fail('parent_id', 'An account cannot sit under one of its own sub-accounts.');
            }

            $this->assertTypeFitsRoles($account, $type);
            $parent = $parentId === null ? null : GlAccount::query()->find($parentId);
            $account->fill([
                'code' => $code,
                'name' => trim((string) $data['name']),
                'type' => $type,
                'normal_balance' => $type === $account->type ? $account->normal_balance : $type->normalBalance(),
                'parent_id' => $parent?->id,
                'is_control' => (bool) ($data['is_control'] ?? $account->is_control),
            ]);
            $account->updated_by = $request->user()?->id;
            $account->save();
            $after = $this->snapshot($account);

            if ($before !== $after) {
                ActivityLogger::record('accounting.account.updated', $account, "Updated account {$account->label()}.", ['before' => $before, 'after' => $after]);
            }

            return GlAccount::prefixWarning($account->code, $parent);
        }, attempts: 3);

        Inertia::flash('message', trim("Account {$data['code']} saved. ".($warning ?? '')));

        return to_route('accounting.accounts.index');
    }

    /** Needs review → active: confirm the type and name of a code found in old journals. */
    public function review(Request $request, GlAccount $account): RedirectResponse
    {
        Gate::authorize('accounting.accounts.manage');
        abort_unless($account->company_id === $this->companyId(), 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::enum(AccountType::class)],
        ], $this->messages());

        DB::transaction(function () use ($request, $data, $account): void {
            $account = GlAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();

            if ($account->status !== AccountStatus::NeedsReview) {
                $this->fail('account', "Account {$account->code} does not need a review.");
            }

            $before = $this->snapshot($account);
            $type = AccountType::from((string) $data['type']);
            $this->assertTypeFitsRoles($account, $type);
            $account->fill([
                'name' => trim((string) $data['name']),
                'type' => $type,
                'normal_balance' => $type->normalBalance(),
                'status' => AccountStatus::Active,
            ]);
            $account->updated_by = $request->user()?->id;
            $account->save();

            ActivityLogger::record('accounting.account.reviewed', $account, "Reviewed account {$account->label()}; it can be posted to the GL.", ['before' => $before, 'after' => $this->snapshot($account)]);
        }, attempts: 3);

        Inertia::flash('message', "Account {$account->code} reviewed. It can now be posted to the GL.");

        return to_route('accounting.accounts.index');
    }

    public function archive(Request $request, GlAccount $account): RedirectResponse
    {
        Gate::authorize('accounting.accounts.manage');
        abort_unless($account->company_id === $this->companyId(), 404);

        DB::transaction(function () use ($request, $account): void {
            $account = GlAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();

            if ($account->status === AccountStatus::Archived) {
                $this->fail('account', "Account {$account->code} is already archived.");
            }

            if ($account->hasJournalLines(['pending', 'posted'])) {
                $this->fail('account', "Account {$account->code} has pending or posted journal lines. Only an account at zero balance can be archived.");
            }

            $roles = AccountRoleMapping::query()->where('gl_account_id', $account->id)->orderBy('role')->pluck('role')->unique()->implode(', ');

            if ($roles !== '') {
                $this->fail('account', "Account {$account->code} is mapped to {$roles}. Map those roles to another account first.");
            }

            if (GlAccount::query()->where('parent_id', $account->id)->where('status', '!=', AccountStatus::Archived)->exists()) {
                $this->fail('account', "Archive the sub-accounts of {$account->code} first.");
            }

            $account->status = AccountStatus::Archived;
            $account->updated_by = $request->user()?->id;
            $account->save();

            ActivityLogger::record('accounting.account.archived', $account, "Archived account {$account->label()}.");
        }, attempts: 3);

        Inertia::flash('message', "Account {$account->code} archived.");

        return to_route('accounting.accounts.index');
    }

    /** "Load default chart" / "Add missing accounts for <profile>": never deletes or renames. */
    public function loadDefault(Request $request): RedirectResponse
    {
        abort_unless(Gate::any(['accounting.accounts.manage', 'accounting.settings.manage']), 403);
        $companyId = $this->companyId();
        $request->validate(['profile' => ['nullable', Rule::enum(PurchasingProfile::class)]]);
        $profile = PurchasingProfile::tryFrom((string) $request->input('profile')) ?? $this->bootstrapper->profile($companyId);
        $added = $this->bootstrapper->loadProfile($companyId, $profile);

        ActivityLogger::record('accounting.chart.loaded', null, "Loaded the {$profile->label()} default chart: {$added} accounts added.");
        Inertia::flash('message', $added === 0
            ? "The chart already has every {$profile->label()} account."
            : "Added {$added} ".($added === 1 ? 'account' : 'accounts')." from the {$profile->label()} chart.");

        return back();
    }

    /**
     * The account and its parents up to the top (cycle-safe).
     *
     * @return list<int>
     */
    private function ancestorIds(int $accountId): array
    {
        $ids = [];
        $cursor = $accountId;

        while ($cursor !== null && ! in_array($cursor, $ids, true)) {
            $ids[] = $cursor;
            $parent = GlAccount::query()->whereKey($cursor)->value('parent_id');
            $cursor = $parent === null ? null : (int) $parent;
        }

        return $ids;
    }

    private function companyId(): int
    {
        return $this->chart->companyId();
    }

    /** A type change must still fit every role mapped to the account. */
    private function assertTypeFitsRoles(GlAccount $account, AccountType $type): void
    {
        if ($type === $account->type) {
            return;
        }

        foreach (AccountRoleMapping::query()->where('gl_account_id', $account->id)->pluck('role')->unique() as $role) {
            if (! AccountRoles::get((string) $role)->accepts($type)) {
                $this->fail('type', AccountRoles::get((string) $role)->refusal().' Map it to another account before changing the type.');
            }
        }
    }

    /**
     * @param  Collection<int, GlAccount>  $accounts
     * @param  array<string, true>  $used
     * @param  array<int, list<string>>  $roles
     * @return list<array<string, mixed>>
     */
    private function rows(Collection $accounts, array $used, array $roles): array
    {
        $byId = $accounts->keyBy('id');
        $children = $accounts->groupBy(fn (GlAccount $account): int => $account->parent_id !== null && $byId->has($account->parent_id) ? $account->parent_id : 0);
        $rows = [];
        $walk = function (int $parentId, int $depth) use (&$walk, &$rows, $children, $byId, $used, $roles): void {
            foreach ($children->get($parentId, collect()) as $account) {
                $parent = $account->parent_id === null ? null : $byId->get($account->parent_id);
                $rows[] = [
                    'id' => $account->id,
                    'code' => $account->code,
                    'name' => $account->name,
                    'type' => $account->type->value,
                    'type_label' => $account->type->pluralLabel(),
                    'normal' => $account->normal_balance->short(),
                    'normal_balance' => $account->normal_balance->value,
                    'parent_id' => $account->parent_id,
                    'depth' => $depth,
                    'is_header' => $account->is_header,
                    'is_control' => $account->is_control,
                    'status' => $account->status->value,
                    'status_label' => $account->status->label(),
                    'roles' => $roles[$account->id] ?? [],
                    'code_locked' => isset($used[$account->code]),
                    'prefix_warning' => GlAccount::prefixWarning($account->code, $parent instanceof GlAccount ? $parent : null) !== null,
                ];
                $walk($account->id, $depth + 1);
            }
        };
        $walk(0, 0);

        return $rows;
    }

    /** @return array<string, true> codes used by any journal line */
    private function usedCodes(int $companyId): array
    {
        $used = [];

        foreach (['inventory_journal_entries', 'purchase_journal_entries'] as $table) {
            foreach (['debit_account', 'credit_account'] as $column) {
                foreach (DB::table($table)->where('company_id', $companyId)->distinct()->pluck($column) as $code) {
                    $used[(string) $code] = true;
                }
            }
        }

        foreach (DB::table('gl_journal_lines')->join('gl_accounts', 'gl_journal_lines.account_id', '=', 'gl_accounts.id')
            ->where('gl_journal_lines.company_id', $companyId)->distinct()->pluck('gl_accounts.code') as $code) {
            $used[(string) $code] = true;
        }

        return $used;
    }

    /**
     * Role labels per account id, e.g. "inventory (default)", "inventory · category Finished goods".
     *
     * @return array<int, list<string>>
     */
    private function rolesByAccount(int $companyId): array
    {
        $mappings = AccountRoleMapping::query()->where('company_id', $companyId)->orderBy('role')->get();
        $names = [
            MappingScope::ItemCategory->value => ItemCategory::query()->where('company_id', $companyId)->pluck('name', 'id')->all(),
            MappingScope::ReasonCode->value => ReasonCode::query()->where('company_id', $companyId)->pluck('code', 'id')->all(),
            MappingScope::Warehouse->value => Warehouse::query()->where('company_id', $companyId)->pluck('code', 'id')->all(),
        ];
        $result = [];

        foreach ($mappings as $mapping) {
            $label = match ($mapping->scope_type) {
                MappingScope::Company => $mapping->role,
                MappingScope::ItemCategory => "{$mapping->role} · category ".($names['item_category'][$mapping->scope_id] ?? "#{$mapping->scope_id}"),
                MappingScope::ReasonCode => "{$mapping->role} · reason ".($names['reason_code'][$mapping->scope_id] ?? "#{$mapping->scope_id}"),
                MappingScope::Warehouse => "{$mapping->role} · warehouse ".($names['warehouse'][$mapping->scope_id] ?? "#{$mapping->scope_id}"),
            };
            $result[$mapping->gl_account_id][] = $label;
        }

        return $result;
    }

    private function lineCount(GlAccount $account): int
    {
        $count = 0;

        foreach (['inventory_journal_entries', 'purchase_journal_entries'] as $table) {
            $count += DB::table($table)->where('company_id', $account->company_id)->where('status', '!=', 'posted')
                ->where(fn ($query) => $query->where('debit_account', $account->code)->orWhere('credit_account', $account->code))
                ->count();
        }

        return $count + DB::table('gl_journal_lines')->where('company_id', $account->company_id)->where('account_id', $account->id)->count();
    }

    /** @return array<string, mixed> */
    private function snapshot(GlAccount $account): array
    {
        return [
            'code' => $account->code,
            'name' => $account->name,
            'type' => $account->type->value,
            'normal_balance' => $account->normal_balance->value,
            'parent_id' => $account->parent_id,
            'is_header' => $account->is_header,
            'is_control' => $account->is_control,
            'status' => $account->status->value,
        ];
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'code.required' => 'Enter the account code.',
            'code.regex' => 'Use digits only, up to 10.',
            'code.max' => 'Use digits only, up to 10.',
            'code.unique' => 'That code is already in the chart.',
            'name.required' => 'Enter the account name.',
            'type.required' => 'Choose the account type.',
            'type.enum' => 'Choose the account type.',
            'parent_id.exists' => 'Choose a header account as the parent.',
        ];
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
