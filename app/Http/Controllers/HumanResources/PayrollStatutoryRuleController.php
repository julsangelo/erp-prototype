<?php

namespace App\Http\Controllers\HumanResources;

use App\Http\Controllers\Controller;
use App\Http\Requests\HumanResources\SavePayrollStatutoryRuleRequest;
use App\Models\Company;
use App\Models\PayrollStatutoryRuleVersion;
use App\Models\User;
use App\Support\ActivityLogger;
use App\Support\PayrollPolicy;
use App\Support\PayrollStatutoryRules;
use App\Support\StatutoryRuleTable;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PayrollStatutoryRuleController extends Controller
{
    public function __construct(private readonly PayrollStatutoryRules $rules) {}

    public function index(): Response
    {
        return $this->render(null);
    }

    public function show(PayrollStatutoryRuleVersion $payrollStatutoryRuleVersion): Response
    {
        abort_unless($payrollStatutoryRuleVersion->company_id === Company::current()->id, 404);

        return $this->render($payrollStatutoryRuleVersion);
    }

    public function store(SavePayrollStatutoryRuleRequest $request): RedirectResponse
    {
        return $this->save($request, null);
    }

    public function update(SavePayrollStatutoryRuleRequest $request, PayrollStatutoryRuleVersion $payrollStatutoryRuleVersion): RedirectResponse
    {
        return $this->save($request, $payrollStatutoryRuleVersion);
    }

    public function verify(Request $request, PayrollStatutoryRuleVersion $payrollStatutoryRuleVersion): RedirectResponse
    {
        $company = Company::current();
        abort_unless($payrollStatutoryRuleVersion->company_id === $company->id, 404);
        /** @var User $reviewer */
        $reviewer = $request->user();
        $input = $request->validate([
            'verification_notes' => ['required', 'string', 'max:2000'],
            'revision' => ['required', 'integer'],
            'replace_version_id' => ['nullable', 'integer', 'min:0'],
        ]);

        DB::transaction(function () use ($company, $payrollStatutoryRuleVersion, $reviewer, $input): void {
            $version = $this->lockVersion($company, $payrollStatutoryRuleVersion);
            $this->assertDraft($version, (int) $input['revision']);

            $errors = $this->rules->verificationErrors($version);
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $overlapping = $this->rules->overlapping($company, $version);
            $replacement = (int) ($input['replace_version_id'] ?? 0) > 0
                ? $this->rules->versions($company)->findOrFail((int) $input['replace_version_id'])
                : null;

            if ($replacement !== null) {
                if ($overlapping->count() !== 1 || ! $overlapping->first()?->is($replacement)
                    || $replacement->effective_from !== $version->effective_from
                    || $replacement->effective_until !== $version->effective_until) {
                    throw ValidationException::withMessages(['verification_notes' => 'A correction must replace one verified version covering the same interval.']);
                }
                $this->retireVersion($replacement, $reviewer);
                $version->replaces_version_id = $replacement->id;
            } elseif ($overlapping->isNotEmpty()) {
                throw ValidationException::withMessages(['verification_notes' => 'The interval overlaps a verified version for this agency and frequency.']);
            }

            $version->status = PayrollStatutoryRuleVersion::Verified;
            $version->verified_by = $reviewer->id;
            $version->verified_at = now();
            $version->verification_notes = $input['verification_notes'];
            $version->save();
            ActivityLogger::record('hr.payroll.rules.verified', $version, 'Statutory payroll rule verified.');
        }, attempts: 3);

        Inertia::flash('message', 'Statutory payroll rule verified.');

        return $this->redirectToVersion($payrollStatutoryRuleVersion);
    }

    public function retire(Request $request, PayrollStatutoryRuleVersion $payrollStatutoryRuleVersion): RedirectResponse
    {
        $company = Company::current();
        /** @var User $reviewer */
        $reviewer = $request->user();

        DB::transaction(function () use ($company, $payrollStatutoryRuleVersion, $reviewer): void {
            $version = $this->lockVersion($company, $payrollStatutoryRuleVersion);
            if ($version->status !== PayrollStatutoryRuleVersion::Verified) {
                throw ValidationException::withMessages(['status' => 'Only a verified version can be retired.']);
            }
            $this->retireVersion($version, $reviewer);
        }, attempts: 3);

        Inertia::flash('message', 'Statutory payroll rule retired.');

        return $this->redirectToVersion($payrollStatutoryRuleVersion);
    }

    private function render(?PayrollStatutoryRuleVersion $version): Response
    {
        $company = Company::current();
        $metadata = ['id', 'agency', 'table_frequency', 'effective_from', 'effective_until', 'status'];
        $canManage = Gate::allows('hr.payroll.rules.manage');

        return Inertia::render('hr/payroll-rules', [
            'versions' => $this->rules->versions($company)->orderBy('agency')->orderByDesc('effective_from')->orderByDesc('id')
                ->paginate(20, $metadata),
            'version' => $version?->only([
                ...$metadata, 'rule_type', 'rounding_mode', 'rounding_scale', 'distribution', 'brackets',
                'earning_treatments', 'source_url', 'source_reference', 'source_published_on',
                'source_effective_on', 'source_coverage_until', 'verified_at', 'verified_by',
                'verification_notes', 'retired_at', 'retired_by', 'replaces_version_id', 'revision',
            ]),
            'earnings' => $canManage ? $this->rules->earnings($company)->orderBy('code')->orderBy('effective_from')
                ->get(['id', 'code', 'label', 'effective_from', 'effective_until'])
                ->map(fn ($earning): array => [
                    'id' => $earning->id,
                    'label' => "{$earning->code} · {$earning->label} · {$earning->effective_from->toDateString()}",
                ]) : [],
            'replacement' => $canManage && $version?->status === PayrollStatutoryRuleVersion::Draft
                ? $this->rules->overlapping($company, $version)->first(
                    fn (PayrollStatutoryRuleVersion $candidate): bool => $candidate->effective_from === $version->effective_from
                        && $candidate->effective_until === $version->effective_until,
                )?->id : null,
            'options' => [
                'agencies' => PayrollStatutoryRuleVersion::AGENCIES,
                'basis' => PayrollStatutoryRuleVersion::BASIS,
                'frequencies' => PayrollPolicy::FREQUENCIES,
                'distributions' => PayrollStatutoryRuleVersion::DISTRIBUTIONS,
                'rounding' => PayrollStatutoryRuleVersion::ROUNDING,
            ],
        ]);
    }

    private function save(SavePayrollStatutoryRuleRequest $request, ?PayrollStatutoryRuleVersion $existing): RedirectResponse
    {
        $company = Company::current();
        $attributes = $request->validated();

        $version = DB::transaction(function () use ($company, $existing, $attributes): PayrollStatutoryRuleVersion {
            if ($existing === null) {
                Company::query()->lockForUpdate()->findOrFail($company->id);
                $version = new PayrollStatutoryRuleVersion;
                $version->company_id = $company->id;
            } else {
                $version = $this->lockVersion($company, $existing);
                $this->assertDraft($version, (int) $attributes['revision']);
                $version->revision++;
            }

            $treatments = [];
            $caps = [];
            foreach ($attributes['earning_treatments'] ?? [] as $index => $row) {
                $treatment = ['component_id' => (int) $row['component_id'], 'treatment' => (string) $row['treatment']];
                if ($treatment['treatment'] === 'annual_exemption') {
                    $group = (string) $row['exemption_group'];
                    $cap = (string) BigDecimal::of($row['annual_cap'])->toScale(2);
                    if (isset($caps[$group]) && $cap !== $caps[$group]) {
                        throw ValidationException::withMessages(["earning_treatments.{$index}.annual_cap" => 'All earnings in a shared exemption group must use the same annual cap.']);
                    }
                    $caps[$group] = $cap;
                    $treatment['exemption_group'] = $group;
                    $treatment['annual_cap'] = $cap;
                }
                $treatments[] = $treatment;
            }
            $componentIds = array_column($treatments, 'component_id');
            abort_unless($this->rules->earnings($company)->whereKey($componentIds)->count() === count($componentIds), 404);

            $version->fill(array_diff_key($attributes, ['revision' => true, 'earning_treatments' => true, 'brackets' => true]));
            foreach (['source_url', 'source_reference', 'source_published_on', 'source_effective_on', 'source_coverage_until'] as $field) {
                $version->setAttribute($field, $attributes[$field] ?? null);
            }
            $version->brackets = $attributes['brackets'] ?? [];
            $version->earning_treatments = $treatments;
            $version->rule_type = $version->agency === 'bir' ? 'compensation_withholding' : 'contribution';

            if ($version->brackets !== [] && ($errors = StatutoryRuleTable::errors($version->agency, $version->brackets)) !== []) {
                throw ValidationException::withMessages($errors);
            }

            $version->save();
            ActivityLogger::record('hr.payroll.rules.saved', $version, 'Statutory payroll rule draft saved.');

            return $version;
        }, attempts: 3);

        Inertia::flash('message', 'Statutory payroll rule draft saved.');

        return $this->redirectToVersion($version);
    }

    private function redirectToVersion(PayrollStatutoryRuleVersion $version): RedirectResponse
    {
        return Gate::allows('hr.payroll.rules.view') ? to_route('hr.payroll-rules.show', $version) : to_route('home');
    }

    private function lockVersion(Company $company, PayrollStatutoryRuleVersion $version): PayrollStatutoryRuleVersion
    {
        Company::query()->lockForUpdate()->findOrFail($company->id);

        return $this->rules->versions($company)->lockForUpdate()->findOrFail($version->id);
    }

    private function assertDraft(PayrollStatutoryRuleVersion $version, int $revision): void
    {
        if ($version->status !== PayrollStatutoryRuleVersion::Draft || $version->revision !== $revision) {
            throw ValidationException::withMessages(['revision' => 'The version changed or is already published. Reload the page before continuing.']);
        }
    }

    private function retireVersion(PayrollStatutoryRuleVersion $version, User $reviewer): void
    {
        $version->status = PayrollStatutoryRuleVersion::Retired;
        $version->retired_by = $reviewer->id;
        $version->retired_at = now();
        $version->save();
        ActivityLogger::record('hr.payroll.rules.retired', $version, 'Statutory payroll rule retired.');
    }
}
