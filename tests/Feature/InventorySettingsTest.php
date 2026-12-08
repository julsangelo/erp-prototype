<?php

namespace Tests\Feature;

use App\Inventory\Enums\BusinessProfile;
use App\Inventory\Enums\CostingMethod;
use App\Inventory\Enums\Feature;
use App\Inventory\FeatureLocks;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class InventorySettingsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_migration_creates_the_single_company(): void
    {
        $this->assertSame(1, Company::current()->id);
        $this->assertSame(config('app.name'), Company::current()->name);
    }

    public function test_settings_default_to_the_manufacturing_preset(): void
    {
        $settings = InventorySetting::current();

        $this->assertSame(Company::current()->id, $settings->company_id);
        $this->assertSame(BusinessProfile::Manufacturing, $settings->business_profile);
        $this->assertSame(CostingMethod::MovingAverage, $settings->default_costing_method);
        $this->assertSame(Feature::map(BusinessProfile::Manufacturing->presetFeatures()), $settings->featureMap());
        $this->assertTrue($settings->enabled(Feature::Manufacturing));
        $this->assertFalse($settings->enabled(Feature::Serials));
        $this->assertSame(10, $settings->retention_years);
        $this->assertSame(5.0, (float) $settings->over_receipt_tolerance_pct);
        $this->assertSame($settings->id, InventorySetting::current()->id);
        $this->assertDatabaseCount('inventory_settings', 1);
    }

    public function test_profile_presets_match_the_contract(): void
    {
        $values = fn (BusinessProfile $profile): array => array_map(fn (Feature $feature): string => $feature->value, $profile->presetFeatures());

        $this->assertSame(['multi_warehouse', 'lots', 'expiry', 'multi_uom', 'quality_hold', 'manufacturing', 'adjustment_approval'], $values(BusinessProfile::Manufacturing));
        $this->assertSame(['multi_uom', 'serials', 'variants', 'adjustment_approval'], $values(BusinessProfile::Retail));
        $this->assertSame(['multi_warehouse', 'bins', 'two_step_transfers', 'lots', 'multi_uom', 'adjustment_approval'], $values(BusinessProfile::Distribution));
        $this->assertSame(['multi_warehouse', 'bins', 'two_step_transfers', 'lots', 'expiry', 'multi_uom', 'quality_hold', 'adjustment_approval'], $values(BusinessProfile::FoodPharma));
    }

    public function test_the_edit_page_receives_settings_and_options(): void
    {
        $this->withoutVite();

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('inventory.settings.edit'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('inventory/settings')
                ->where('settings.business_profile', 'manufacturing')
                ->where('settings.features.lots', true)
                ->where('settings.features.negative_stock', false)
                ->where('settings.default_costing_method', 'moving_average')
                ->where('settings.stock_frozen_until', null)
                ->where('settings.over_receipt_tolerance_pct', 5)
                ->where('settings.retention_years', 10)
                ->has('profiles', 4)
                ->where('profiles.1', [
                    'value' => 'retail',
                    'label' => 'Retail',
                    'description' => 'Variants, barcodes, serials, simple stock',
                    'features' => ['multi_uom', 'serials', 'variants', 'adjustment_approval'],
                ])
                ->has('featureGroups', 4)
                ->where('featureGroups.0.title', 'Warehouses')
                ->where('featureGroups.0.items.0', [
                    'key' => 'multi_warehouse',
                    'label' => 'Multiple warehouses',
                    'help' => 'More than one warehouse or branch',
                    'locked' => false,
                ])
                ->has('featureGroups.3.items', 3)
                ->where('costingMethods', [
                    ['value' => 'moving_average', 'label' => 'Moving average', 'available' => true],
                    ['value' => 'fifo', 'label' => 'FIFO', 'available' => false],
                    ['value' => 'standard', 'label' => 'Standard cost', 'available' => false],
                ])
                ->where('retentionOptions', [10, 5]));
    }

    public function test_an_admin_can_save_settings(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->put(route('inventory.settings.update'), $this->validInput())
            ->assertSessionHasNoErrors()
            ->assertRedirectToRoute('inventory.settings.edit')
            ->assertInertiaFlash('message', 'Inventory settings saved.');

        $settings = InventorySetting::current();
        $this->assertSame(BusinessProfile::Retail, $settings->business_profile);
        $this->assertTrue($settings->enabled(Feature::NegativeStock));
        $this->assertTrue($settings->enabled(Feature::Serials));
        $this->assertFalse($settings->enabled(Feature::Lots));
        $this->assertSame('2026-11-30', $settings->stock_frozen_until?->toDateString());
        $this->assertSame('2.50', $settings->over_receipt_tolerance_pct);
        $this->assertSame(5, $settings->retention_years);
        $this->assertSame($admin->id, $settings->updated_by);
    }

    public function test_saving_settings_writes_an_activity_log_entry(): void
    {
        $admin = User::factory()->admin()->create();
        $before = InventorySetting::current()->toSettingsArray();

        $this->actingAs($admin)->put(route('inventory.settings.update'), $this->validInput())->assertSessionHasNoErrors();

        $entry = ActivityLog::query()->where('event', 'inventory.settings.updated')->sole();
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame(Company::current()->id, $entry->company_id);
        $this->assertEquals($before, $entry->properties['before'] ?? null);
        $this->assertEquals(InventorySetting::current()->toSettingsArray(), $entry->properties['after'] ?? null);
        $this->assertSame('127.0.0.1', $entry->ip_address);
    }

    public function test_saving_unchanged_settings_does_not_log(): void
    {
        $settings = InventorySetting::current();
        $input = [...$settings->toSettingsArray(), 'features' => array_keys(array_filter($settings->featureMap()))];

        $this->actingAs(User::factory()->admin()->create())
            ->put(route('inventory.settings.update'), $input)
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_settings_input_is_validated(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->put(route('inventory.settings.update'), [
                'business_profile' => 'pharmacy',
                'features' => ['lots', 'teleport'],
                'default_costing_method' => 'fifo',
                'stock_frozen_until' => '30/11/2026',
                'over_receipt_tolerance_pct' => 101,
                'retention_years' => 7,
            ])
            ->assertSessionHasErrors([
                'business_profile' => 'Select a valid business profile.',
                'features.1' => 'Select valid features.',
                'default_costing_method' => 'Only moving average costing is available for now.',
                'stock_frozen_until' => 'Enter the freeze date as YYYY-MM-DD.',
                'over_receipt_tolerance_pct' => 'The tolerance must be between 0 and 100%.',
                'retention_years' => 'Select a valid retention period.',
            ]);

        $this->put(route('inventory.settings.update'), [...$this->validInput(), 'default_costing_method' => 'lifo'])
            ->assertSessionHasErrors('default_costing_method');
        $this->put(route('inventory.settings.update'), [...$this->validInput(), 'over_receipt_tolerance_pct' => -1])
            ->assertSessionHasErrors('over_receipt_tolerance_pct');
        $input = $this->validInput();
        unset($input['features']);
        $this->put(route('inventory.settings.update'), $input)->assertSessionHasErrors('features');

        $this->assertSame(BusinessProfile::Manufacturing, InventorySetting::current()->business_profile);
    }

    public function test_an_empty_feature_list_turns_every_feature_off(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->put(route('inventory.settings.update'), [...$this->validInput(), 'features' => []])
            ->assertSessionHasNoErrors();

        $this->assertSame([], array_filter(InventorySetting::current()->featureMap()));
    }

    public function test_a_locked_feature_cannot_be_turned_off(): void
    {
        $this->withoutVite();
        $this->app->instance(FeatureLocks::class, new class extends FeatureLocks
        {
            public function locked(): array
            {
                return [Feature::Lots];
            }
        });
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('inventory.settings.edit'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('featureGroups.1.items.0.key', 'lots')
            ->where('featureGroups.1.items.0.locked', true)
            ->where('featureGroups.1.items.1.locked', false));

        $this->put(route('inventory.settings.update'), $this->validInput())
            ->assertSessionHasErrors(['features' => 'Lots / batches is in use and cannot be turned off.']);
        $this->assertTrue(InventorySetting::current()->enabled(Feature::Lots));

        $this->put(route('inventory.settings.update'), [...$this->validInput(), 'features' => ['lots', 'serials']])
            ->assertSessionHasNoErrors();
        $this->assertTrue(InventorySetting::current()->enabled(Feature::Lots));
        $this->assertFalse(InventorySetting::current()->enabled(Feature::Expiry));
    }

    public function test_saved_features_are_shared_with_every_page(): void
    {
        $this->withoutVite();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->put(route('inventory.settings.update'), $this->validInput());

        $this->get(route('inventory.settings.edit'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('features.serials', true)
            ->where('features.lots', false)
            ->where('inventory.profile', 'retail')
            ->where('inventory.profile_label', 'Retail'));
    }

    public function test_boundary_values_are_accepted_and_just_outside_values_rejected(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        foreach ([0, 100, 0.01, 99.99] as $tolerance) {
            $this->put(route('inventory.settings.update'), [...$this->validInput(), 'over_receipt_tolerance_pct' => $tolerance])->assertSessionHasNoErrors();
            $this->assertSame((float) $tolerance, (float) InventorySetting::current()->over_receipt_tolerance_pct);
        }

        foreach ([-0.01, 100.01, 'abc', 1.234, ''] as $tolerance) {
            $this->put(route('inventory.settings.update'), [...$this->validInput(), 'over_receipt_tolerance_pct' => $tolerance])
                ->assertSessionHasErrors('over_receipt_tolerance_pct');
        }

        foreach ([5, 10] as $years) {
            $this->put(route('inventory.settings.update'), [...$this->validInput(), 'retention_years' => $years])->assertSessionHasNoErrors();
            $this->assertSame($years, InventorySetting::current()->retention_years);
        }

        foreach ([0, 4, 6, 7, 11, 'ten', ''] as $years) {
            $this->put(route('inventory.settings.update'), [...$this->validInput(), 'retention_years' => $years])->assertSessionHasErrors('retention_years');
        }

        foreach (['fifo', 'standard', 'lifo', 'Moving_Average', ''] as $method) {
            $this->put(route('inventory.settings.update'), [...$this->validInput(), 'default_costing_method' => $method])->assertSessionHasErrors('default_costing_method');
        }

        $this->assertSame(CostingMethod::MovingAverage, InventorySetting::current()->default_costing_method);
    }

    public function test_the_frozen_date_is_stored_validated_and_can_be_cleared(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->put(route('inventory.settings.update'), [...$this->validInput(), 'stock_frozen_until' => '2026-02-28'])->assertSessionHasNoErrors();
        $this->assertSame('2026-02-28', InventorySetting::current()->stock_frozen_until?->toDateString());

        foreach (['2026-02-30', '2026-13-01', '2026-1-5', 'tomorrow', ['2026-01-01']] as $bad) {
            $this->put(route('inventory.settings.update'), [...$this->validInput(), 'stock_frozen_until' => $bad])->assertSessionHasErrors('stock_frozen_until');
        }

        $this->assertSame('2026-02-28', InventorySetting::current()->stock_frozen_until?->toDateString());

        $this->put(route('inventory.settings.update'), [...$this->validInput(), 'stock_frozen_until' => null])->assertSessionHasNoErrors();
        $this->assertNull(InventorySetting::current()->stock_frozen_until);
    }

    public function test_the_frozen_date_cannot_be_in_the_future(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->put(route('inventory.settings.update'), [...$this->validInput(), 'stock_frozen_until' => now()->addDay()->toDateString()])
            ->assertSessionHasErrors(['stock_frozen_until' => 'The stock freeze date cannot be in the future.']);

        $this->put(route('inventory.settings.update'), [...$this->validInput(), 'stock_frozen_until' => now()->toDateString()])
            ->assertSessionHasNoErrors();
    }

    public function test_features_must_be_a_list_of_strings_not_a_map(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->put(route('inventory.settings.update'), [...$this->validInput(), 'features' => ['lots' => true]])->assertSessionHasErrors();
        $this->put(route('inventory.settings.update'), [...$this->validInput(), 'features' => ['lots', 'lots']])->assertSessionHasErrors('features.1');
        $this->put(route('inventory.settings.update'), [...$this->validInput(), 'features' => 'lots'])->assertSessionHasErrors('features');
    }

    public function test_every_profile_preset_can_be_saved_as_sent_by_the_page(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        foreach (BusinessProfile::cases() as $profile) {
            $features = array_map(fn (Feature $feature): string => $feature->value, $profile->presetFeatures());
            $this->put(route('inventory.settings.update'), [...$this->validInput(), 'business_profile' => $profile->value, 'features' => $features])->assertSessionHasNoErrors();

            $settings = InventorySetting::current();
            $this->assertSame($profile, $settings->business_profile);
            $this->assertSame(Feature::map($profile->presetFeatures()), $settings->featureMap());
        }
    }

    /** @return array{business_profile: string, features: list<string>, default_costing_method: string, stock_frozen_until: string, over_receipt_tolerance_pct: float, retention_years: int} */
    private function validInput(): array
    {
        return [
            'business_profile' => 'retail',
            'features' => ['multi_uom', 'serials', 'variants', 'adjustment_approval', 'negative_stock'],
            'default_costing_method' => 'moving_average',
            'stock_frozen_until' => '2026-11-30',
            'over_receipt_tolerance_pct' => 2.5,
            'retention_years' => 5,
        ];
    }
}
