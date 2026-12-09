<?php

namespace App\Http\Requests\Inventory;

use App\Inventory\Enums\BusinessProfile;
use App\Inventory\Enums\CostingMethod;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\RecostMode;
use App\Inventory\FeatureLocks;
use App\Models\InventorySetting;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\Validator;

class UpdateInventorySettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('inventory.settings.manage');
    }

    /**
     * `features` is the list of ENABLED feature keys; any feature not listed is switched off.
     *
     * @return array<string, list<string|Enum|In>>
     */
    public function rules(): array
    {
        return [
            'business_profile' => ['required', Rule::enum(BusinessProfile::class)],
            'features' => ['present', 'array'],
            'features.*' => ['bail', 'string', 'distinct', Rule::enum(Feature::class)],
            'default_costing_method' => ['required', Rule::enum(CostingMethod::class)->only(CostingMethod::available())],
            'stock_frozen_until' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'over_receipt_tolerance_pct' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
            'retention_years' => ['required', 'integer', Rule::in(InventorySetting::RETENTION_OPTIONS)],
            'recost_mode' => ['sometimes', 'required', Rule::enum(RecostMode::class)],
            'recost_horizon_days' => ['sometimes', 'required', 'integer', 'min:1', 'max:'.InventorySetting::RECOST_HORIZON_MAX],
        ];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->hasAny(['features', 'features.*'])) {
                    return;
                }

                $enabled = $this->enabledFeatures();

                foreach (app(FeatureLocks::class)->locked() as $feature) {
                    if (! in_array($feature, $enabled, true)) {
                        $validator->errors()->add(
                            'features',
                            "{$feature->label()} is in use and cannot be turned off.",
                        );
                    }
                }
            },
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'business_profile.required' => 'Select a business profile.',
            'business_profile.enum' => 'Select a valid business profile.',
            'features.present' => 'Send the list of enabled features.',
            'features.array' => 'Send the list of enabled features.',
            'features.*.enum' => 'Select valid features.',
            'features.*.string' => 'Select valid features.',
            'features.*.distinct' => 'List each feature once.',
            'default_costing_method.required' => 'Select a costing method.',
            'default_costing_method.enum' => 'Only moving average costing is available for now.',
            'stock_frozen_until.date_format' => 'Enter the freeze date as YYYY-MM-DD.',
            'stock_frozen_until.before_or_equal' => 'The stock freeze date cannot be in the future.',
            'over_receipt_tolerance_pct.required' => 'Enter the over-receipt tolerance.',
            'over_receipt_tolerance_pct.numeric' => 'Enter the tolerance as a number.',
            'over_receipt_tolerance_pct.decimal' => 'Use at most two decimal places.',
            'over_receipt_tolerance_pct.min' => 'The tolerance must be between 0 and 100%.',
            'over_receipt_tolerance_pct.max' => 'The tolerance must be between 0 and 100%.',
            'retention_years.required' => 'Select a retention period.',
            'retention_years.integer' => 'Select a valid retention period.',
            'retention_years.in' => 'Select a valid retention period.',
            'recost_mode.required' => 'Select what happens after back-dated postings.',
            'recost_mode.enum' => 'Select Off or Queue for review.',
            'recost_horizon_days.required' => 'Enter the recost horizon in days.',
            'recost_horizon_days.integer' => 'Enter the recost horizon as whole days.',
            'recost_horizon_days.min' => 'The recost horizon must be between 1 and '.InventorySetting::RECOST_HORIZON_MAX.' days.',
            'recost_horizon_days.max' => 'The recost horizon must be between 1 and '.InventorySetting::RECOST_HORIZON_MAX.' days.',
        ];
    }

    public function businessProfile(): BusinessProfile
    {
        return BusinessProfile::from($this->string('business_profile')->value());
    }

    /** @return list<Feature> */
    public function enabledFeatures(): array
    {
        $features = $this->input('features');
        $enabled = [];

        foreach (is_array($features) ? $features : [] as $value) {
            $feature = is_string($value) ? Feature::tryFrom($value) : null;

            if ($feature !== null && ! in_array($feature, $enabled, true)) {
                $enabled[] = $feature;
            }
        }

        return $enabled;
    }

    public function costingMethod(): CostingMethod
    {
        return CostingMethod::from($this->string('default_costing_method')->value());
    }

    public function stockFrozenUntil(): ?string
    {
        $date = $this->input('stock_frozen_until');

        return is_string($date) && $date !== '' ? $date : null;
    }
}
