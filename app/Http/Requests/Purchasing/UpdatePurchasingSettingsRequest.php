<?php

namespace App\Http\Requests\Purchasing;

use App\Purchasing\Enums\MatchMode;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\PurchasingProfile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

class UpdatePurchasingSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('purchasing.settings.manage');
    }

    /**
     * `features` is the list of ENABLED feature keys; any feature not listed is switched off.
     *
     * @return array<string, list<string|Enum>>
     */
    public function rules(): array
    {
        return [
            'business_profile' => ['required', Rule::enum(PurchasingProfile::class)],
            'features' => ['present', 'array', 'list'],
            'features.*' => ['bail', 'string', 'distinct', Rule::enum(PurchasingFeature::class)],
            'default_match_mode' => ['required', Rule::enum(MatchMode::class)],
            'qty_tolerance_pct' => ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:100'],
            'price_tolerance_pct' => ['required', 'numeric', 'decimal:0,4', 'min:0', 'max:100'],
            'price_tolerance_amount' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999'],
            'prices_include_vat' => ['required', 'boolean'],
            'ewt_enabled' => ['required', 'boolean'],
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
            'features.list' => 'Send the list of enabled features.',
            'features.*.enum' => 'Select valid features.',
            'features.*.string' => 'Select valid features.',
            'features.*.distinct' => 'List each feature once.',
            'default_match_mode.required' => 'Select the default matching.',
            'default_match_mode.enum' => 'Select 2-way or 3-way matching.',
            'qty_tolerance_pct.*' => 'Enter a quantity tolerance between 0 and 100%.',
            'price_tolerance_pct.*' => 'Enter a price tolerance between 0 and 100%.',
            'price_tolerance_amount.*' => 'Enter a price tolerance amount of 0 or more (2 decimals).',
            'prices_include_vat.*' => 'Choose whether prices include VAT.',
            'ewt_enabled.*' => 'Choose whether EWT is withheld.',
        ];
    }

    public function businessProfile(): PurchasingProfile
    {
        return PurchasingProfile::from($this->string('business_profile')->value());
    }

    /** @return list<PurchasingFeature> */
    public function enabledFeatures(): array
    {
        $features = $this->input('features');
        $enabled = [];

        foreach (is_array($features) ? $features : [] as $value) {
            $feature = is_string($value) ? PurchasingFeature::tryFrom($value) : null;

            if ($feature !== null && ! in_array($feature, $enabled, true)) {
                $enabled[] = $feature;
            }
        }

        return $enabled;
    }

    public function matchMode(): MatchMode
    {
        return MatchMode::from($this->string('default_match_mode')->value());
    }
}
