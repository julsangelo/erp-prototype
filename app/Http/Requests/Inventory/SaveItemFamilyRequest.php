<?php

namespace App\Http\Requests\Inventory;

use App\Inventory\Enums\Feature;
use App\Inventory\Enums\ItemClass;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Enums\RemovalStrategy;
use App\Inventory\Enums\Tracking;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\ItemFamily;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveItemFamilyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('inventory.items.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $companyId = Company::current()->id;
        $family = $this->route('family');

        return [
            'code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/', Rule::unique('item_families', 'code')->where('company_id', $companyId)->ignore($family instanceof ItemFamily ? $family->id : null)],
            'name' => ['required', 'string', 'max:255'],
            'item_class' => ['required', Rule::enum(ItemClass::class)],
            'category_id' => ['nullable', 'integer', Rule::exists('item_categories', 'id')->where('company_id', $companyId)],
            'base_uom_id' => ['required', 'integer', Rule::exists('uoms', 'id')->where('company_id', $companyId)],
            'tracking' => ['required', Rule::enum(Tracking::class)],
            'removal_strategy' => ['required', Rule::enum(RemovalStrategy::class)],
            'status' => ['nullable', Rule::enum(RecordStatus::class)],
        ];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $settings = InventorySetting::current();
                $tracking = $this->input('tracking');

                if (($tracking === Tracking::Lot->value && ! $settings->enabled(Feature::Lots))
                    || ($tracking === Tracking::Serial->value && ! $settings->enabled(Feature::Serials))) {
                    $validator->errors()->add('tracking', 'Turn on this tracking mode in Inventory features first.');
                }
            },
        ];
    }

    /** @return array<string, mixed> */
    public function familyData(): array
    {
        $data = $this->validated();
        $data['status'] ??= RecordStatus::Active->value;

        return $data;
    }
}
