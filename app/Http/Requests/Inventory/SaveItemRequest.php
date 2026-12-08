<?php

namespace App\Http\Requests\Inventory;

use App\Inventory\Enums\CostingMethod;
use App\Inventory\Enums\ItemClass;
use App\Inventory\Enums\ItemType;
use App\Inventory\Enums\RemovalStrategy;
use App\Inventory\Enums\Tracking;
use App\Models\Company;
use App\Models\Item;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\Validator;

class SaveItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        $item = $this->route('item');

        return $item instanceof Item ? Gate::allows('update', $item) : Gate::allows('create', Item::class);
    }

    /** @return array<string, list<string|Enum|Exists|Unique>> */
    public function rules(): array
    {
        $companyId = Company::current()->id;
        $item = $this->route('item');

        return [
            'sku' => ['required', 'string', 'max:60', Rule::unique('items', 'sku')->where('company_id', $companyId)->ignore($item instanceof Item ? $item->id : null)],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'type' => ['required', Rule::enum(ItemType::class)],
            'item_class' => ['required', Rule::enum(ItemClass::class)],
            'category_id' => ['nullable', 'integer', Rule::exists('item_categories', 'id')->where('company_id', $companyId)],
            'base_uom_id' => ['required', 'integer', Rule::exists('uoms', 'id')->where('company_id', $companyId)],
            'purchase_uom_id' => ['nullable', 'integer', Rule::exists('uoms', 'id')->where('company_id', $companyId)],
            'sales_uom_id' => ['nullable', 'integer', Rule::exists('uoms', 'id')->where('company_id', $companyId)],
            'tracking' => ['required', Rule::enum(Tracking::class)],
            'has_expiry' => ['boolean'],
            'shelf_life_days' => ['nullable', 'integer', 'min:0', 'max:36500'],
            'expiry_alert_days' => ['nullable', 'integer', 'min:0', 'max:36500'],
            'removal_strategy' => ['required', Rule::enum(RemovalStrategy::class)],
            'costing_method' => ['required', Rule::enum(CostingMethod::class)->only(CostingMethod::forItems())],
            'standard_cost' => ['nullable', 'numeric', 'min:0', 'decimal:0,6'],
            'is_purchasable' => ['boolean'],
            'is_sellable' => ['boolean'],
            'is_manufactured' => ['boolean'],
            'qc_required' => ['boolean'],
            'barcode' => ['nullable', 'string', 'max:100'],
        ];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $item = $this->route('item');

                if (! $item instanceof Item) {
                    return;
                }

                $locked = [
                    'base_uom_id' => [$item->base_uom_locked_at !== null, $item->base_uom_id, 'The base unit cannot change after the first stock move.'],
                    'costing_method' => [$item->costing_locked_at !== null, $item->costing_method->value, 'The costing method cannot change after the first stock move.'],
                    'tracking' => [$item->costing_locked_at !== null, $item->tracking->value, 'Tracking cannot change after the first stock move.'],
                ];

                foreach ($locked as $field => [$isLocked, $current, $message]) {
                    if ($isLocked && ! $validator->errors()->has($field) && (string) $this->input($field) !== (string) $current) {
                        $validator->errors()->add($field, $message);
                    }
                }
            },
            function (Validator $validator): void {
                // Standard cost items need a standard cost; users without inventory.costs.view keep the stored one.
                if ($this->input('costing_method') !== CostingMethod::Standard->value || $validator->errors()->has('standard_cost')) {
                    return;
                }

                $item = $this->route('item');
                $cost = $this->user()?->can('inventory.costs.view')
                    ? $this->input('standard_cost')
                    : ($item instanceof Item ? $item->standard_cost : null);

                if (! is_numeric($cost) || (float) $cost <= 0) {
                    $validator->errors()->add('standard_cost', 'Enter a standard cost greater than zero for standard cost items.');
                }
            },
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'sku.unique' => 'Another item already uses this SKU.',
            'costing_method.enum' => 'Choose moving average or standard cost.',
        ];
    }

    /** @return array<string, mixed> */
    public function itemData(): array
    {
        $data = $this->validated();

        foreach (['has_expiry', 'is_purchasable', 'is_sellable', 'is_manufactured', 'qc_required'] as $flag) {
            $data[$flag] = $this->boolean($flag);
        }

        return $data;
    }
}
