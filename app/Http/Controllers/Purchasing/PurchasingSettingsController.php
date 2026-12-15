<?php

namespace App\Http\Controllers\Purchasing;

use App\Accounting\AccountRoles;
use App\Accounting\ChartResolver;
use App\Approvals\ApproverDirectory;
use App\Approvals\ApproverType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Purchasing\UpdatePurchasingSettingsRequest;
use App\Models\ApprovalRule;
use App\Models\Company;
use App\Models\Department;
use App\Models\PurchasingSetting;
use App\Models\Role;
use App\Models\User;
use App\Purchasing\Decimal;
use App\Purchasing\Enums\ApprovalDocumentType;
use App\Purchasing\Enums\MatchMode;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\PurchasingProfile;
use App\Purchasing\Enums\RecordStatus;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class PurchasingSettingsController extends Controller
{
    public function edit(): Response
    {
        Gate::authorize('purchasing.settings.manage');

        return Inertia::render('purchasing/settings', [
            'settings' => $this->settingsPayload(PurchasingSetting::current()),
            'profiles' => $this->profiles(),
            'features' => array_map(fn (PurchasingFeature $feature): array => [
                'key' => $feature->value,
                'label' => $feature->label(),
                'help' => $feature->help(),
            ], PurchasingFeature::cases()),
            'matchModes' => array_map(fn (MatchMode $mode): array => [
                'value' => $mode->value,
                'label' => $mode->label(),
                'short_label' => $mode->shortLabel(),
            ], MatchMode::cases()),
            'approvalMatrix' => self::approvalMatrix(),
            'roles' => Role::query()->orderBy('id')->get(['id', 'name'])
                ->map(fn (Role $role): array => ['id' => $role->id, 'name' => $role->name])->all(),
            'departments' => Department::query()
                ->where('company_id', Company::current()->id)
                ->orderBy('code')
                ->get()
                ->map(fn (Department $department): array => $department->toOption())
                ->all(),
            // Departments are kept in Settings > Departments; the approval matrix picks step targets.
            'approverTypes' => array_map(fn (ApproverType $type): array => ['value' => $type->value, 'label' => $type->label()], ApproverType::cases()),
            'approverUsers' => ApproverDirectory::approvers(),
            'canManageDepartments' => Gate::allows('settings.departments.manage'),
            'canViewHrDepartments' => Gate::allows('hr.organization.view'),
            'accounts' => self::accounts(),
        ]);
    }

    /**
     * Accounts section (read only): the accounts Purchasing posts to, from Accounting › Account mapping.
     *
     * @return list<array{role: string, label: string, code: string|null, name: string|null}>
     */
    public static function accounts(): array
    {
        $chart = app(ChartResolver::class);

        return array_map(function (string $role) use ($chart): array {
            $account = $chart->companyAccount($role);

            return ['role' => $role, 'label' => AccountRoles::get($role)->label, 'code' => $account?->code, 'name' => $account?->name];
        }, ['ap', 'grni', 'input_vat', 'ewt_payable', 'ppv', 'asset_clearing', 'accrued_landed_cost']);
    }

    public function update(UpdatePurchasingSettingsRequest $request): RedirectResponse
    {
        $actor = $request->user();

        DB::transaction(function () use ($request, $actor): void {
            $settings = PurchasingSetting::query()
                ->whereKey(PurchasingSetting::current()->id)
                ->lockForUpdate()
                ->firstOrFail();
            $before = $this->auditSnapshot($settings);

            $settings->fill([
                'business_profile' => $request->businessProfile(),
                'features' => PurchasingFeature::map($request->enabledFeatures()),
                'default_match_mode' => $request->matchMode(),
                'qty_tolerance_pct' => (string) BigDecimal::of($request->string('qty_tolerance_pct')->value()),
                'price_tolerance_pct' => (string) BigDecimal::of($request->string('price_tolerance_pct')->value()),
                'price_tolerance_amount' => (string) BigDecimal::of($request->string('price_tolerance_amount')->value()),
                'prices_include_vat' => $request->boolean('prices_include_vat'),
                'ewt_enabled' => $request->boolean('ewt_enabled'),
            ]);
            $settings->updated_by = $actor instanceof User ? $actor->id : null;
            $settings->save();

            $after = $this->auditSnapshot($settings->refresh());

            if ($before !== $after) {
                ActivityLogger::record('purchasing.settings.updated', $settings, 'Updated purchasing settings.', [
                    'before' => $before,
                    'after' => $after,
                ]);
            }
        }, attempts: 3);

        Inertia::flash('message', 'Purchasing settings saved.');

        return to_route('purchasing.settings.edit');
    }

    /**
     * Active approval rules of each matrix document type, grouped into amount bands.
     *
     * Each approver is one step: its target type, role (role steps), user (named-user steps), fallback role
     * (head and named-user steps) and a display label.
     *
     * @return list<array{document_type: string, label: string, bands: list<array{department_id: int|null, department_name: string|null, min_amount: string, max_amount: string|null, approvers: list<array{type: string, role_id: int|null, role_name: string|null, user_id: int|null, user_name: string|null, fallback_role_id: int|null, fallback_role_name: string|null, label: string}>}>}>
     */
    public static function approvalMatrix(): array
    {
        $rules = ApprovalRule::query()
            ->with(['approverRole:id,name', 'approverUser:id,name', 'fallbackRole:id,name', 'department:id,code,name'])
            ->where('company_id', Company::current()->id)
            ->where('status', RecordStatus::Active)
            ->orderBy('step')
            ->get();

        $matrix = [];

        foreach (ApprovalDocumentType::matrixTypes() as $type) {
            $bands = [];

            foreach ($rules as $rule) {
                if ($rule->document_type !== $type) {
                    continue;
                }

                $key = ($rule->department_id ?? 0).'|'.$rule->min_amount.'|'.($rule->max_amount ?? '');
                $bands[$key] ??= [
                    'department_id' => $rule->department_id,
                    'department_name' => $rule->department?->name,
                    'min_amount' => (string) Decimal::trim($rule->min_amount),
                    'max_amount' => Decimal::trim($rule->max_amount),
                    'approvers' => [],
                ];
                $bands[$key]['approvers'][] = self::approverPayload($rule);
            }

            $bands = array_values($bands);
            usort($bands, fn (array $a, array $b): int => (($a['department_id'] ?? 0) <=> ($b['department_id'] ?? 0))
                ?: BigDecimal::of($a['min_amount'])->compareTo($b['min_amount']));

            $matrix[] = ['document_type' => $type->value, 'label' => $type->pluralLabel(), 'bands' => $bands];
        }

        return $matrix;
    }

    /**
     * @return array{type: string, role_id: int|null, role_name: string|null, user_id: int|null, user_name: string|null, fallback_role_id: int|null, fallback_role_name: string|null, label: string}
     */
    private static function approverPayload(ApprovalRule $rule): array
    {
        $roleName = $rule->approverRole?->name;
        $userName = $rule->approverUser?->name;

        return [
            'type' => $rule->approver_type->value,
            'role_id' => $rule->approver_role_id,
            'role_name' => $roleName,
            'user_id' => $rule->approver_user_id,
            'user_name' => $userName,
            'fallback_role_id' => $rule->fallback_role_id,
            'fallback_role_name' => $rule->fallbackRole?->name,
            'label' => match ($rule->approver_type) {
                ApproverType::Role => $roleName ?? '',
                ApproverType::DepartmentHead => 'Head of requesting department',
                ApproverType::User => 'Named: '.($userName ?? 'former user'),
            },
        ];
    }

    /**
     * @return array{business_profile: string, features: array<string, bool>, default_match_mode: string, qty_tolerance_pct: string, price_tolerance_pct: string, price_tolerance_amount: string, prices_include_vat: bool, ewt_enabled: bool}
     */
    private function settingsPayload(PurchasingSetting $settings): array
    {
        $payload = $settings->toSettingsArray();

        foreach (['qty_tolerance_pct', 'price_tolerance_pct', 'price_tolerance_amount'] as $field) {
            $payload[$field] = (string) Decimal::trim($payload[$field]);
        }

        return $payload;
    }

    /**
     * @return array{business_profile: string, features: array<string, bool>, default_match_mode: string, qty_tolerance_pct: string, price_tolerance_pct: string, price_tolerance_amount: string, prices_include_vat: bool, ewt_enabled: bool}
     */
    private function auditSnapshot(PurchasingSetting $settings): array
    {
        return $this->settingsPayload($settings);
    }

    /** @return list<array{value: string, label: string, features: list<string>, levels: array<string, string>, default_match_mode: string}> */
    private function profiles(): array
    {
        return array_map(function (PurchasingProfile $profile): array {
            $levels = [];

            foreach (PurchasingFeature::cases() as $feature) {
                $levels[$feature->value] = $profile->presetLevel($feature);
            }

            return [
                'value' => $profile->value,
                'label' => $profile->label(),
                'features' => array_map(fn (PurchasingFeature $feature): string => $feature->value, $profile->presetFeatures()),
                'levels' => $levels,
                'default_match_mode' => $profile->defaultMatchMode()->value,
            ];
        }, PurchasingProfile::cases());
    }
}
