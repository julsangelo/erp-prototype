<?php

namespace Tests\Feature\Purchasing;

use App\Auth\PermissionCatalogue;
use App\Http\Controllers\Purchasing\ApprovalRuleController;
use App\Models\ActivityLog;
use App\Models\ApprovalRule;
use App\Models\Company;
use App\Models\Department;
use App\Models\PurchasingSetting;
use App\Models\Role;
use App\Models\User;
use App\Purchasing\Enums\ApprovalDocumentType;
use App\Purchasing\Enums\MatchMode;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\PurchasingProfile;
use App\Purchasing\EwtCode;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class PurchasingSettingsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_settings_default_to_the_manufacturing_preset(): void
    {
        $settings = PurchasingSetting::current();

        $this->assertSame(Company::current()->id, $settings->company_id);
        $this->assertSame(PurchasingProfile::Manufacturing, $settings->business_profile);
        $this->assertSame(MatchMode::ThreeWay, $settings->default_match_mode);
        $this->assertSame(PurchasingFeature::map(PurchasingProfile::Manufacturing->presetFeatures()), $settings->featureMap());
        $this->assertTrue($settings->enabled(PurchasingFeature::Rfq));
        $this->assertFalse($settings->enabled(PurchasingFeature::MultiCurrency));
        $this->assertSame('2.0000', $settings->qty_tolerance_pct);
        $this->assertSame('1.0000', $settings->price_tolerance_pct);
        $this->assertSame('500.0000', $settings->price_tolerance_amount);
        $this->assertFalse($settings->prices_include_vat);
        $this->assertTrue($settings->ewt_enabled);
        $this->assertSame($settings->id, PurchasingSetting::current()->id);
        $this->assertDatabaseCount('purchasing_settings', 1);
    }

    public function test_profile_presets_match_the_contract(): void
    {
        $values = fn (PurchasingProfile $profile): array => array_map(fn (PurchasingFeature $feature): string => $feature->value, $profile->presetFeatures());

        $this->assertSame(['stock_lines', 'rfq', 'blanket_agreements', 'approval_matrix', 'supplier_price_lists', 'vendor_returns'], $values(PurchasingProfile::Manufacturing));
        $this->assertSame(['stock_lines', 'dropship', 'approval_matrix', 'supplier_price_lists', 'vendor_returns'], $values(PurchasingProfile::Retail));
        $this->assertSame(['stock_lines', 'rfq', 'blanket_agreements', 'dropship', 'imports_landed_cost', 'multi_currency', 'approval_matrix', 'supplier_price_lists', 'vendor_returns'], $values(PurchasingProfile::Distribution));
        $this->assertSame(['stock_lines', 'rfq', 'blanket_agreements', 'approval_matrix', 'supplier_price_lists', 'vendor_returns'], $values(PurchasingProfile::FoodPharma));
        $this->assertSame(['approval_matrix'], $values(PurchasingProfile::Services));
        $this->assertSame(MatchMode::TwoWay, PurchasingProfile::Services->defaultMatchMode());
        $this->assertSame(MatchMode::ThreeWay, PurchasingProfile::Retail->defaultMatchMode());
        $this->assertSame('opt', PurchasingProfile::Manufacturing->presetLevel(PurchasingFeature::Subcontracting));
    }

    public function test_ewt_codes_have_rates(): void
    {
        $this->assertCount(7, EwtCode::all());
        $this->assertSame('1.0000', EwtCode::rate('WC158'));
        $this->assertSame('2.0000', EwtCode::rate('WI160'));
        $this->assertSame('5.0000', EwtCode::rate('WC100'));
        $this->assertNull(EwtCode::rate('XX000'));
    }

    public function test_the_purchasing_roles_and_keys_are_in_the_catalogue_and_database(): void
    {
        $roles = PermissionCatalogue::roles();

        foreach (['buyer', 'department_head', 'ops_head', 'finance'] as $key) {
            $this->assertArrayHasKey($key, $roles);
            $this->assertContains('inventory.items.view', $roles[$key]['permissions']);
            $this->assertTrue(Role::forKey($key)->is_system);
        }

        $this->assertSame(['inventory.items.view', 'purchasing.requests.create', 'purchasing.orders.view', 'purchasing.orders.create', 'purchasing.orders.send', 'purchasing.rfq.manage', 'purchasing.agreements.manage', 'purchasing.suppliers.manage', 'purchasing.prices.view', 'purchasing.returns.manage', 'purchasing.requests.view'], $roles['buyer']['permissions']);
        $this->assertContains('purchasing.match.override', $roles['finance']['permissions']);
        $this->assertNotContains('purchasing.requests.approve', $roles['finance']['permissions']);
        $this->assertContains('purchasing.settings.manage', $roles['admin']['permissions']);
        $this->assertTrue(User::factory()->withRole('ops_head')->create()->hasPermission('purchasing.orders.approve'));
        $this->assertSame('Purchasing', PermissionCatalogue::groups()['purchasing']);
    }

    public function test_the_edit_page_receives_settings_matrix_and_departments(): void
    {
        $this->withoutVite();
        Department::factory()->create(['code' => 'PROD', 'name' => 'Production']);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('purchasing.settings.edit'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/settings')
                ->where('settings.business_profile', 'manufacturing')
                ->where('settings.features.rfq', true)
                ->where('settings.features.dropship', false)
                ->where('settings.qty_tolerance_pct', '2')
                ->where('settings.price_tolerance_amount', '500')
                ->has('profiles', 5)
                ->where('profiles.4.value', 'services')
                ->where('profiles.4.features', ['approval_matrix'])
                ->where('profiles.4.default_match_mode', 'two_way')
                ->where('profiles.1.levels.rfq', 'opt')
                ->has('features', 10)
                ->where('features.0', ['key' => 'stock_lines', 'label' => 'Stock lines', 'help' => 'Receipt moves stock'])
                ->has('matchModes', 2)
                ->has('approvalMatrix', 2)
                ->where('approvalMatrix.1.document_type', 'purchase_order')
                ->has('approvalMatrix.1.bands', 3)
                ->where('approvalMatrix.1.bands.0.min_amount', '0')
                ->where('approvalMatrix.1.bands.0.max_amount', '50000')
                ->where('approvalMatrix.1.bands.1.min_amount', '50000.01')
                ->where('approvalMatrix.1.bands.1.approvers.0.role_name', 'Department head')
                ->where('approvalMatrix.1.bands.1.approvers.1.role_name', 'Operations head')
                ->where('approvalMatrix.1.bands.2.max_amount', null)
                ->where('approvalMatrix.1.bands.2.approvers.1.role_name', 'Finance approver')
                ->has('roles')
                ->where('departments.0.code', 'PROD'));
    }

    public function test_choosing_a_profile_preset_saves_its_features(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        foreach (PurchasingProfile::cases() as $profile) {
            $features = array_map(fn (PurchasingFeature $feature): string => $feature->value, $profile->presetFeatures());

            $this->put(route('purchasing.settings.update'), [...$this->validInput(), 'business_profile' => $profile->value, 'features' => $features, 'default_match_mode' => $profile->defaultMatchMode()->value])
                ->assertSessionHasNoErrors()
                ->assertRedirectToRoute('purchasing.settings.edit');

            $settings = PurchasingSetting::current();
            $this->assertSame($profile, $settings->business_profile);
            $this->assertSame(PurchasingFeature::map($profile->presetFeatures()), $settings->featureMap());
            $this->assertSame($profile->defaultMatchMode(), $settings->default_match_mode);
        }
    }

    public function test_toggles_and_defaults_are_saved_and_logged(): void
    {
        $admin = User::factory()->admin()->create();
        $before = PurchasingSetting::current()->toSettingsArray();

        $this->actingAs($admin)
            ->put(route('purchasing.settings.update'), $this->validInput())
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('message', 'Purchasing settings saved.');

        $settings = PurchasingSetting::current();
        $this->assertTrue($settings->enabled(PurchasingFeature::MultiCurrency));
        $this->assertTrue($settings->enabled(PurchasingFeature::Subcontracting));
        $this->assertFalse($settings->enabled(PurchasingFeature::Rfq));
        $this->assertSame(MatchMode::TwoWay, $settings->default_match_mode);
        $this->assertSame('2.5000', $settings->qty_tolerance_pct);
        $this->assertSame('0.7500', $settings->price_tolerance_pct);
        $this->assertSame('250.5000', $settings->price_tolerance_amount);
        $this->assertTrue($settings->prices_include_vat);
        $this->assertFalse($settings->ewt_enabled);
        $this->assertSame($admin->id, $settings->updated_by);

        $entry = ActivityLog::query()->where('event', 'purchasing.settings.updated')->sole();
        $this->assertSame($admin->id, $entry->user_id);
        // MySQL's json column stores object keys in its own order, so compare with keys sorted.
        $expectedFeatures = $before['features'];
        $loggedFeatures = $entry->properties['before']['features'] ?? null;
        $this->assertIsArray($loggedFeatures);
        ksort($expectedFeatures);
        ksort($loggedFeatures);
        $this->assertSame($expectedFeatures, $loggedFeatures);
        $this->assertTrue($entry->properties['after']['features']['multi_currency'] ?? false);

        $this->put(route('purchasing.settings.update'), $this->validInput())->assertSessionHasNoErrors();
        $this->assertSame(1, ActivityLog::query()->where('event', 'purchasing.settings.updated')->count());
    }

    public function test_settings_input_is_validated(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->put(route('purchasing.settings.update'), [
                'business_profile' => 'pharmacy',
                'features' => ['rfq', 'teleport'],
                'default_match_mode' => 'four_way',
                'qty_tolerance_pct' => 101,
                'price_tolerance_pct' => -1,
                'price_tolerance_amount' => 'abc',
                'prices_include_vat' => 'maybe',
                'ewt_enabled' => null,
            ])
            ->assertSessionHasErrors([
                'business_profile' => 'Select a valid business profile.',
                'features.1' => 'Select valid features.',
                'default_match_mode' => 'Select 2-way or 3-way matching.',
                'qty_tolerance_pct' => 'Enter a quantity tolerance between 0 and 100%.',
                'price_tolerance_pct' => 'Enter a price tolerance between 0 and 100%.',
                'price_tolerance_amount',
                'prices_include_vat',
                'ewt_enabled',
            ]);

        $this->put(route('purchasing.settings.update'), [...$this->validInput(), 'features' => ['rfq' => true]])->assertSessionHasErrors('features');
        $this->assertSame(PurchasingProfile::Manufacturing, PurchasingSetting::current()->business_profile);
    }

    public function test_users_without_the_settings_key_get_403(): void
    {
        $this->withoutVite();

        foreach (['buyer', 'department_head', 'ops_head', 'finance', 'inventory_manager', 'viewer'] as $role) {
            $user = User::factory()->withRole($role)->create();

            $this->actingAs($user)->get(route('purchasing.settings.edit'))->assertForbidden();
            $this->actingAs($user)->put(route('purchasing.settings.update'), $this->validInput())->assertForbidden();
            $this->actingAs($user)->post(route('purchasing.departments.store'), ['code' => 'X', 'name' => 'X'])->assertForbidden();
        }

        $this->assertDatabaseCount('departments', 0);
    }

    public function test_a_switched_off_feature_is_false_in_the_shared_props(): void
    {
        $this->withoutVite();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('purchasing.settings.edit'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('purchasing.features.rfq', true)
            ->where('purchasing.features.supplier_price_lists', true)
            ->where('purchasing.profile', 'manufacturing')
            ->where('purchasing.profile_label', 'Manufacturing'));

        $this->put(route('purchasing.settings.update'), [...$this->validInput(), 'business_profile' => 'services', 'features' => ['approval_matrix']]);

        $this->get(route('purchasing.suppliers.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('purchasing.features.rfq', false)
            ->where('purchasing.features.supplier_price_lists', false)
            ->where('purchasing.features.approval_matrix', true)
            ->where('purchasing.profile', 'services')
            ->where('purchasing.profile_label', 'Services'));
    }

    public function test_the_approval_matrix_is_replaced_and_old_rules_archived(): void
    {
        $admin = User::factory()->admin()->create();
        $production = Department::factory()->create();
        $head = Role::forKey('department_head')->id;
        $finance = Role::forKey('finance')->id;
        $oldIds = ApprovalRule::query()->where('document_type', ApprovalDocumentType::PurchaseOrder)->pluck('id')->all();

        $this->actingAs($admin)->put(route('purchasing.approval-rules.update'), [
            'document_type' => 'purchase_order',
            'bands' => [
                ['department_id' => null, 'min_amount' => '0', 'max_amount' => '100000', 'approver_role_ids' => [$head]],
                ['department_id' => null, 'min_amount' => '100000.01', 'max_amount' => null, 'approver_role_ids' => [$head, $finance]],
                ['department_id' => $production->id, 'min_amount' => '0', 'max_amount' => null, 'approver_role_ids' => [$finance]],
            ],
        ])->assertSessionHasNoErrors()->assertRedirectToRoute('purchasing.settings.edit');

        $active = ApprovalRule::query()->where('document_type', ApprovalDocumentType::PurchaseOrder)->where('status', 'active')->orderBy('id')->get();
        $this->assertCount(4, $active);
        $this->assertSame([1, 1, 2, 1], $active->pluck('step')->all());
        $this->assertSame(['archived'], ApprovalRule::query()->whereKey($oldIds)->pluck('status')->map(fn ($status) => $status->value)->unique()->values()->all());
        $this->assertSame(5, ApprovalRule::query()->where('document_type', ApprovalDocumentType::PurchaseRequest)->where('status', 'active')->count());
        $this->assertSame(1, ActivityLog::query()->where('event', 'purchasing.approval_matrix.updated')->count());

        $this->put(route('purchasing.approval-rules.update'), ['document_type' => 'purchase_order', 'bands' => []])->assertSessionHasNoErrors();
        $this->assertSame(0, ApprovalRule::query()->where('document_type', ApprovalDocumentType::PurchaseOrder)->where('status', 'active')->count());
    }

    public function test_the_approval_matrix_cannot_be_edited_while_it_is_switched_off(): void
    {
        $this->withoutVite();
        $settings = PurchasingSetting::current();
        $settings->features = [...$settings->featureMap(), PurchasingFeature::ApprovalMatrix->value => false];
        $settings->save();
        $this->withoutVite();
        $before = ApprovalRule::query()->where('status', 'active')->pluck('id')->all();
        $this->actingAs(User::factory()->admin()->create());

        $this->get(route('purchasing.settings.edit'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('settings.features.approval_matrix', false));

        $input = [
            'document_type' => 'purchase_order',
            'bands' => [['department_id' => null, 'min_amount' => '0', 'max_amount' => null, 'approver_role_ids' => [Role::forKey('finance')->id]]],
        ];

        $this->putJson(route('purchasing.approval-rules.update'), $input)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['bands' => ApprovalRuleController::MATRIX_OFF_MESSAGE]);
        $this->put(route('purchasing.approval-rules.update'), $input)
            ->assertSessionHasErrors(['bands' => ApprovalRuleController::MATRIX_OFF_MESSAGE]);

        $this->assertSame($before, ApprovalRule::query()->where('status', 'active')->pluck('id')->all());
        $this->assertSame(0, ActivityLog::query()->where('event', 'purchasing.approval_matrix.updated')->count());
    }

    public function test_the_approval_matrix_input_is_validated(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $head = Role::forKey('department_head')->id;
        $ops = Role::forKey('ops_head')->id;

        $this->put(route('purchasing.approval-rules.update'), [
            'document_type' => 'vendor_return',
            'bands' => [['min_amount' => '-1', 'approver_role_ids' => [], 'department_id' => 999]],
        ])->assertSessionHasErrors(['document_type', 'bands.0.min_amount', 'bands.0.approver_role_ids', 'bands.0.department_id']);

        $this->put(route('purchasing.approval-rules.update'), [
            'document_type' => 'purchase_order',
            'bands' => [['min_amount' => '100', 'max_amount' => '50', 'approver_role_ids' => [$head]]],
        ])->assertSessionHasErrors(['bands.0.max_amount' => 'The upper amount must be at least the lower amount.']);

        $this->put(route('purchasing.approval-rules.update'), [
            'document_type' => 'purchase_order',
            'bands' => [
                ['min_amount' => '0', 'max_amount' => '1000', 'approver_role_ids' => [$head]],
                ['min_amount' => '1000', 'max_amount' => null, 'approver_role_ids' => [$ops]],
            ],
        ])->assertSessionHasErrors(['bands.1.min_amount' => 'This band overlaps another band for the same department.']);

        $this->put(route('purchasing.approval-rules.update'), [
            'document_type' => 'purchase_order',
            'bands' => [['min_amount' => '0', 'approver_role_ids' => [$head, $head]]],
        ])->assertSessionHasErrors(['bands.0.approver_role_ids' => 'Pick a different role for each step.']);

        $this->put(route('purchasing.approval-rules.update'), [
            'document_type' => 'purchase_order',
            'bands' => [['min_amount' => '0', 'approver_role_ids' => [$head, $ops, Role::forKey('finance')->id, Role::forKey('admin')->id]]],
        ])->assertSessionHasErrors(['bands.0.approver_role_ids' => 'Use at most 3 approvers.']);

        $this->assertSame(5, ApprovalRule::query()->where('document_type', ApprovalDocumentType::PurchaseOrder)->where('status', 'active')->count());
    }

    public function test_departments_can_be_added_edited_and_archived(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('purchasing.departments.store'), ['code' => ' prod ', 'name' => 'Production'])
            ->assertSessionHasNoErrors()
            ->assertRedirectToRoute('purchasing.settings.edit');

        $department = Department::query()->sole();
        $this->assertSame('PROD', $department->code);
        $this->assertSame(Company::current()->id, $department->company_id);
        $this->assertSame($admin->id, $department->created_by);

        $this->post(route('purchasing.departments.store'), ['code' => 'PROD', 'name' => 'Again'])
            ->assertSessionHasErrors(['code' => 'Another department already uses this code.']);
        $this->post(route('purchasing.departments.store'), ['code' => 'A B', 'name' => ''])
            ->assertSessionHasErrors(['code' => 'Use letters, numbers and dashes only.', 'name' => 'Enter the department name.']);

        $this->put(route('purchasing.departments.update', $department), ['code' => 'PROD', 'name' => 'Production floor', 'status' => 'archived'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Production floor', $department->fresh()?->name);
        $this->assertSame('archived', $department->fresh()?->status->value);

        $this->assertSame(['department.created', 'department.updated'], ActivityLog::query()->orderBy('id')->pluck('event')->all());
    }

    /** @return array<string, mixed> */
    private function validInput(): array
    {
        return [
            'business_profile' => 'distribution',
            'features' => ['stock_lines', 'subcontracting', 'multi_currency', 'approval_matrix'],
            'default_match_mode' => 'two_way',
            'qty_tolerance_pct' => '2.5',
            'price_tolerance_pct' => '0.75',
            'price_tolerance_amount' => '250.50',
            'prices_include_vat' => true,
            'ewt_enabled' => false,
        ];
    }
}
