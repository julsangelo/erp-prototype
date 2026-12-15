<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\UpdateInventorySettingsRequest;
use App\Inventory\Enums\BusinessProfile;
use App\Inventory\Enums\CostingMethod;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\RecostMode;
use App\Inventory\FeatureLocks;
use App\Models\InventorySetting;
use App\Models\User;
use App\Support\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class InventorySettingsController extends Controller
{
    public function edit(FeatureLocks $locks): Response
    {
        Gate::authorize('inventory.settings.manage');

        return Inertia::render('inventory/settings', [
            'settings' => InventorySetting::current()->toSettingsArray(),
            'profiles' => $this->profiles(),
            'featureGroups' => $this->featureGroups($locks->locked()),
            'costingMethods' => $this->costingMethods(),
            'retentionOptions' => InventorySetting::RETENTION_OPTIONS,
            'recostModes' => array_map(fn (RecostMode $mode): array => ['value' => $mode->value, 'label' => $mode->label()], RecostMode::cases()),
        ]);
    }

    public function update(UpdateInventorySettingsRequest $request): RedirectResponse
    {
        $actor = $request->user();

        DB::transaction(function () use ($request, $actor): void {
            $settings = InventorySetting::query()
                ->whereKey(InventorySetting::current()->id)
                ->lockForUpdate()
                ->firstOrFail();
            $before = $settings->toSettingsArray();

            $settings->fill([
                'business_profile' => $request->businessProfile(),
                'features' => Feature::map($request->enabledFeatures()),
                'default_costing_method' => $request->costingMethod(),
                'stock_frozen_until' => $request->stockFrozenUntil(),
                'over_receipt_tolerance_pct' => $request->float('over_receipt_tolerance_pct'),
                'retention_years' => $request->integer('retention_years'),
            ]);
            $settings->fill($request->safe()->only(['recost_mode', 'recost_horizon_days']));
            $settings->updated_by = $actor instanceof User ? $actor->id : null;
            $settings->save();

            $after = $settings->toSettingsArray();

            if ($before !== $after) {
                ActivityLogger::record('inventory.settings.updated', $settings, 'Updated inventory settings.', [
                    'before' => $before,
                    'after' => $after,
                ]);
            }
        }, attempts: 3);

        Inertia::flash('message', 'Inventory settings saved.');

        return to_route('inventory.settings.edit');
    }

    /** @return list<array{value: string, label: string, description: string, features: list<string>}> */
    private function profiles(): array
    {
        return array_map(fn (BusinessProfile $profile): array => [
            'value' => $profile->value,
            'label' => $profile->label(),
            'description' => $profile->description(),
            'features' => array_map(fn (Feature $feature): string => $feature->value, $profile->presetFeatures()),
        ], BusinessProfile::cases());
    }

    /**
     * @param  list<Feature>  $locked
     * @return list<array{title: string, items: list<array{key: string, label: string, help: string, locked: bool}>}>
     */
    private function featureGroups(array $locked): array
    {
        $groups = [];

        foreach (Feature::groups() as $title) {
            $items = [];

            foreach (Feature::cases() as $feature) {
                if ($feature->group() === $title) {
                    $items[] = [
                        'key' => $feature->value,
                        'label' => $feature->label(),
                        'help' => $feature->help(),
                        'locked' => in_array($feature, $locked, true),
                    ];
                }
            }

            $groups[] = ['title' => $title, 'items' => $items];
        }

        return $groups;
    }

    /** @return list<array{value: string, label: string, available: bool}> */
    private function costingMethods(): array
    {
        return array_map(fn (CostingMethod $method): array => [
            'value' => $method->value,
            'label' => $method->label(),
            'available' => $method->isAvailable(),
        ], CostingMethod::cases());
    }
}
