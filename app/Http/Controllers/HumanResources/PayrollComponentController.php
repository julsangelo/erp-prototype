<?php

namespace App\Http\Controllers\HumanResources;

use App\Http\Controllers\Controller;
use App\Http\Requests\HumanResources\SavePayrollComponentRequest;
use App\Models\Company;
use App\Models\PayrollComponent;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PayrollComponentController extends Controller
{
    public function index(): Response
    {
        return $this->render(null);
    }

    public function show(PayrollComponent $payrollComponent): Response
    {
        abort_unless($payrollComponent->company_id === Company::current()->id, 404);

        return $this->render($payrollComponent);
    }

    public function store(SavePayrollComponentRequest $request): RedirectResponse
    {
        return $this->save($request, null);
    }

    public function update(SavePayrollComponentRequest $request, PayrollComponent $payrollComponent): RedirectResponse
    {
        return $this->save($request, $payrollComponent);
    }

    private function render(?PayrollComponent $component): Response
    {
        return Inertia::render('hr/payroll-components', [
            'components' => PayrollComponent::query()->where('company_id', Company::current()->id)
                ->orderBy('code')->orderByDesc('effective_from')->paginate(20)->through($this->serialize(...)),
            'component' => $component === null ? null : $this->serialize($component),
            'options' => [
                'category' => PayrollComponent::CATEGORIES, 'classification' => PayrollComponent::CLASSIFICATIONS,
                'calculation_mode' => PayrollComponent::MODES, 'tax_treatment' => PayrollComponent::TAX,
                'contribution_treatment' => PayrollComponent::BASIS, 'contribution_scheme' => PayrollComponent::CONTRIBUTION_SCHEMES,
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function serialize(PayrollComponent $component): array
    {
        return [
            ...$component->only([
                'id', 'code', 'label', 'category', 'classification', 'calculation_mode', 'tax_treatment',
                'contribution_treatment', 'contribution_scheme', 'is_active',
            ]),
            'effective_from' => $component->effective_from->toDateString(),
            'effective_until' => $component->effective_until?->toDateString(),
            'value' => $component->value(),
        ];
    }

    private function save(SavePayrollComponentRequest $request, ?PayrollComponent $component): RedirectResponse
    {
        $company = Company::current();
        /** @var array{code?: string, category?: string, effective_from: string, effective_until?: string|null, value?: string|null, contribution_scheme?: string|null} $attributes */
        $attributes = $request->validated();

        $record = DB::transaction(function () use ($company, $component, $attributes): PayrollComponent {
            Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();
            $record = $component === null ? new PayrollComponent : PayrollComponent::query()
                ->where('company_id', $company->id)->lockForUpdate()->findOrFail($component->id);
            $record->company_id = $company->id;
            $record->code = $attributes['code'] ?? $record->code;
            $record->fill($attributes);
            $record->classification = PayrollComponent::classificationFor($record->category);
            $record->setAttribute('effective_until', $attributes['effective_until'] ?? null);
            $record->contribution_scheme = $attributes['contribution_scheme'] ?? null;
            $record->value_units = isset($attributes['value'])
                ? (string) BigDecimal::of($attributes['value'])->toScale(PayrollComponent::VALUE_SCALE)->getUnscaledValue()
                : null;

            $versions = PayrollComponent::query()->where('company_id', $company->id)->where('code', $record->code)
                ->when($record->exists, fn ($query) => $query->whereKeyNot($record->id));
            if ((clone $versions)->where('category', '!=', $record->category)->exists()) {
                throw ValidationException::withMessages(['category' => 'All versions of a component code must use the same category.']);
            }

            $overlaps = $versions->where(fn ($query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $attributes['effective_from']))
                ->when($record->effective_until !== null, fn ($query) => $query->whereDate('effective_from', '<=', $record->effective_until))
                ->exists();
            if ($overlaps) {
                throw ValidationException::withMessages(['effective_from' => 'This interval overlaps another version of the component code.']);
            }

            if ($record->isDirty()) {
                $event = $record->exists ? 'updated' : 'created';
                $record->save();
                ActivityLogger::record("hr.payroll.component.{$event}", $record, 'Payroll component saved.');
            }

            return $record;
        }, attempts: 3);

        Inertia::flash('message', 'Payroll component saved.');

        return to_route('hr.payroll-components.show', $record);
    }
}
