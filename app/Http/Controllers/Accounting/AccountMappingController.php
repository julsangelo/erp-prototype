<?php

namespace App\Http\Controllers\Accounting;

use App\Accounting\AccountingException;
use App\Accounting\AccountMapper;
use App\Accounting\AccountRoles;
use App\Accounting\ChartBootstrapper;
use App\Accounting\ChartResolver;
use App\Accounting\Enums\AccountStatus;
use App\Accounting\Enums\MappingScope;
use App\Accounting\LegacyReview;
use App\Accounting\RoleDefinition;
use App\Http\Controllers\Controller;
use App\Inventory\Enums\RecordStatus;
use App\Models\AccountRoleMapping;
use App\Models\GlAccount;
use App\Models\ItemCategory;
use App\Models\ReasonCode;
use App\Models\Warehouse;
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
 * Accounting › Account mapping: the company default of every system role and the overrides per item category,
 * reason code and warehouse (warehouse only when accounts per warehouse is on). Saving refuses accounts of the wrong
 * type, headers and archived accounts.
 */
class AccountMappingController extends Controller
{
    public function __construct(
        private readonly ChartResolver $chart,
        private readonly AccountMapper $mapper,
    ) {}

    public function index(): Response
    {
        Gate::authorize('accounting.ledger.view');
        $companyId = $this->chart->companyId();
        $mappings = AccountRoleMapping::query()->where('company_id', $companyId)->get();
        $byKey = $mappings->keyBy(fn (AccountRoleMapping $mapping): string => "{$mapping->role}|{$mapping->scope_type->value}|{$mapping->scope_id}");
        $accounts = GlAccount::query()->where('company_id', $companyId)->orderBy('code')->get()->keyBy('id');
        $perWarehouse = $this->chart->perWarehouse();
        $account = fn (?AccountRoleMapping $mapping): ?array => $mapping === null || ! $accounts->has($mapping->gl_account_id) ? null : $this->accountRow($accounts->get($mapping->gl_account_id));
        $categoryRoles = AccountRoles::overridableBy(MappingScope::ItemCategory);

        return Inertia::render('accounting/mapping/index', [
            'roles' => array_values(array_map(fn (RoleDefinition $role): array => [
                'key' => $role->key,
                'label' => $role->label,
                'module' => $role->module,
                'accepts' => $role->typesLabel(),
                'types' => array_map(fn ($type): string => $type->value, $role->types),
                'merged_from' => $role->mergedFrom,
                'scopes' => array_map(fn (MappingScope $scope): string => $scope->value, array_filter($role->scopes, fn (MappingScope $scope): bool => $scope !== MappingScope::Warehouse || $perWarehouse)),
                'account' => $account($byKey->get("{$role->key}|company|0")),
                'overrides' => $mappings->where('role', $role->key)->filter(fn (AccountRoleMapping $mapping): bool => $mapping->scope_type !== MappingScope::Company)->count(),
            ], AccountRoles::all())),
            'accounts' => $accounts->filter(fn (GlAccount $row): bool => ! $row->is_header && $row->status !== AccountStatus::Archived)->values()->map(fn (GlAccount $row): array => $this->accountRow($row))->all(),
            'categoryRoles' => array_map(fn (RoleDefinition $role): array => ['key' => $role->key, 'label' => $role->label], $categoryRoles),
            'categories' => $this->categories($companyId)->map(fn (array $row): array => [
                ...$row,
                'overrides' => (object) collect($categoryRoles)->mapWithKeys(fn (RoleDefinition $role): array => [$role->key => $account($byKey->get("{$role->key}|item_category|{$row['id']}"))])->filter()->all(),
            ])->all(),
            'reasonCodes' => ReasonCode::query()->where('company_id', $companyId)->where('status', RecordStatus::Active)->orderBy('code')->get()->map(function (ReasonCode $reason) use ($byKey, $account): array {
                $role = ChartBootstrapper::reasonRole($reason->affects->value);

                return ['id' => $reason->id, 'code' => $reason->code, 'name' => $reason->name, 'role' => $role, 'account' => $account($byKey->get("{$role}|reason_code|{$reason->id}"))];
            })->all(),
            'perWarehouse' => $perWarehouse,
            'warehouses' => $perWarehouse ? Warehouse::query()->where('company_id', $companyId)->orderBy('code')->get()->map(fn (Warehouse $warehouse): array => [
                'id' => $warehouse->id,
                'code' => $warehouse->code,
                'name' => $warehouse->name,
                'account' => $account($byKey->get("inventory|warehouse|{$warehouse->id}")),
            ])->all() : [],
            // Legacy values the chart could not take (LegacyReview), until mapped or dismissed.
            'reviewItems' => array_map(fn (array $item): array => ['key' => $item['key'], 'role' => $item['role'], 'scope' => $item['scope'], 'message' => $item['message']], LegacyReview::open($companyId)),
            'can' => ['manage' => Gate::allows('accounting.accounts.manage')],
        ]);
    }

    /** Keep the current mapping for a legacy review item and take it off the list. */
    public function dismissReview(Request $request): RedirectResponse
    {
        Gate::authorize('accounting.accounts.manage');
        $data = $request->validate(['key' => ['required', 'string', 'max:200']]);
        $companyId = $this->chart->companyId();

        if (! LegacyReview::dismiss($companyId, (string) $data['key'])) {
            $this->fail('review', 'That review item is already settled.');
        }

        ActivityLogger::record('accounting.mapping.review_dismissed', null, 'Kept the current mapping for a legacy account value.', ['key' => $data['key']]);
        Inertia::flash('message', 'Review item dismissed. The current mapping stays.');

        return to_route('accounting.mapping.index');
    }

    /** Saves the changed rows: each {role, scope_type, scope_id, gl_account_id (null unmaps)}. */
    public function update(Request $request): RedirectResponse
    {
        Gate::authorize('accounting.accounts.manage');
        $companyId = $this->chart->companyId();
        $data = $request->validate([
            'mappings' => ['required', 'array', 'min:1', 'max:500'],
            'mappings.*.role' => ['required', 'string', Rule::in(array_keys(AccountRoles::all()))],
            'mappings.*.scope_type' => ['required', Rule::enum(MappingScope::class)],
            'mappings.*.scope_id' => ['nullable', 'integer', 'min:0'],
            'mappings.*.gl_account_id' => ['nullable', 'integer'],
        ], [
            'mappings.required' => 'Change at least one account before saving.',
            'mappings.*.role.in' => 'Choose a system role.',
        ]);
        $actorId = $request->user()?->id;

        $changed = DB::transaction(function () use ($data, $companyId, $actorId): int {
            $changed = 0;

            foreach ($data['mappings'] as $index => $row) {
                $scope = MappingScope::from((string) $row['scope_type']);
                $scopeId = $scope === MappingScope::Company ? 0 : (int) ($row['scope_id'] ?? 0);
                $role = (string) $row['role'];
                $this->assertScopeExists($companyId, $scope, $scopeId, $index);
                $accountId = isset($row['gl_account_id']) ? (int) $row['gl_account_id'] : null;
                $account = $accountId === null ? null : GlAccount::query()->where('company_id', $companyId)->find($accountId);

                if ($accountId !== null && $account === null) {
                    $this->fail("mappings.{$index}.gl_account_id", 'Choose an account from the chart.');
                }

                $before = AccountRoleMapping::query()->where(['company_id' => $companyId, 'role' => $role, 'scope_type' => $scope, 'scope_id' => $scopeId])->value('gl_account_id');

                if ($before === $account?->id) {
                    continue;
                }

                try {
                    $this->mapper->set($companyId, $role, $scope, $scopeId, $account, $actorId);
                } catch (AccountingException $exception) {
                    $this->fail("mappings.{$index}.gl_account_id", $exception->getMessage());
                }

                ActivityLogger::record('accounting.mapping.updated', $account, "Mapped {$role} ({$scope->label()}".($scopeId > 0 ? " #{$scopeId}" : '').') to '.($account?->label() ?? 'no account').'.', [
                    'role' => $role,
                    'scope_type' => $scope->value,
                    'scope_id' => $scopeId,
                    'before' => $before === null ? null : (int) $before,
                    'after' => $account?->id,
                ]);
                $changed++;
            }

            return $changed;
        }, attempts: 3);

        Inertia::flash('message', $changed === 0 ? 'Nothing changed.' : "Mapping saved ({$changed} ".($changed === 1 ? 'change' : 'changes').'). New postings use it; posted lines never change.');

        return to_route('accounting.mapping.index');
    }

    private function assertScopeExists(int $companyId, MappingScope $scope, int $scopeId, int|string $index): void
    {
        $exists = match ($scope) {
            MappingScope::Company => true,
            MappingScope::ItemCategory => ItemCategory::query()->where('company_id', $companyId)->whereKey($scopeId)->exists(),
            MappingScope::ReasonCode => ReasonCode::query()->where('company_id', $companyId)->whereKey($scopeId)->exists(),
            MappingScope::Warehouse => Warehouse::query()->where('company_id', $companyId)->whereKey($scopeId)->exists(),
        };

        if (! $exists) {
            $this->fail("mappings.{$index}.scope_id", "Choose an existing {$scope->label()}.");
        }

        if ($scope === MappingScope::Warehouse && ! $this->chart->perWarehouse()) {
            $this->fail("mappings.{$index}.scope_type", 'Turn on accounts per warehouse in Accounting settings first.');
        }
    }

    /** @return array{id: int, code: string, name: string, type: string, status: string} */
    private function accountRow(GlAccount $account): array
    {
        return ['id' => $account->id, 'code' => $account->code, 'name' => $account->name, 'type' => $account->type->value, 'status' => $account->status->value];
    }

    /**
     * Category tree, parents first.
     *
     * @return Collection<int, array{id: int, name: string, code: string, depth: int}>
     */
    private function categories(int $companyId): Collection
    {
        $categories = ItemCategory::query()->where('company_id', $companyId)->orderBy('name')->get();
        $children = $categories->groupBy(fn (ItemCategory $category): int => $category->parent_id !== null && $categories->contains('id', $category->parent_id) ? $category->parent_id : 0);
        $rows = collect();
        $walk = function (int $parentId, int $depth, array $path) use (&$walk, $children, $rows): void {
            foreach ($children->get($parentId, collect()) as $category) {
                if (in_array($category->id, $path, true)) {
                    continue;
                }

                $rows->push(['id' => $category->id, 'name' => $category->name, 'code' => $category->code, 'depth' => $depth]);
                $walk($category->id, $depth + 1, [...$path, $category->id]);
            }
        };
        $walk(0, 0, []);

        return $rows;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
