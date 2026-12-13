<?php

namespace App\Support;

use App\Models\Company;
use App\Models\PayrollComponent;
use App\Models\PayrollRun;
use App\Models\PayrollStatutoryRuleVersion;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

final class PayrollStatutoryRules
{
    /** @return Builder<PayrollStatutoryRuleVersion> */
    public function versions(Company $company): Builder
    {
        return PayrollStatutoryRuleVersion::query()->where('company_id', $company->id);
    }

    /** @return Builder<PayrollComponent> */
    public function earnings(Company $company): Builder
    {
        return PayrollComponent::query()->where('company_id', $company->id)->where('classification', 'earning');
    }

    /** @return Collection<int, PayrollStatutoryRuleVersion> */
    public function overlapping(Company $company, PayrollStatutoryRuleVersion $version): Collection
    {
        return $this->versions($company)->whereKeyNot($version->id)
            ->where('status', PayrollStatutoryRuleVersion::Verified)
            ->where('agency', $version->agency)->where('table_frequency', $version->table_frequency)
            ->where('effective_from', '<=', $version->effective_until)
            ->where('effective_until', '>=', $version->effective_from)->get();
    }

    /** @return array<string, string> */
    public function verificationErrors(PayrollStatutoryRuleVersion $version): array
    {
        $errors = StatutoryRuleTable::errors($version->agency, $version->brackets);
        foreach (['source_url', 'source_reference', 'source_published_on', 'source_effective_on', 'source_coverage_until'] as $field) {
            if (blank($version->getAttribute($field))) {
                $errors[$field] = 'Record the official publication and the dates you verified.';
            }
        }

        if ($version->source_effective_on !== null && $version->source_effective_on > $version->effective_from) {
            $errors['source_effective_on'] = 'The source must be effective by the start of the rule interval.';
        }
        if ($version->source_coverage_until !== null && $version->source_coverage_until < $version->effective_until) {
            $errors['source_coverage_until'] = 'Verified source coverage must extend through the end of the rule interval.';
        }
        if ($version->source_published_on !== null && $version->source_published_on > now()->toDateString()) {
            $errors['source_published_on'] = 'The source publication date must have occurred.';
        }
        if ($version->agency !== 'bir') {
            if (! str_ends_with($version->effective_from, '-01')) {
                $errors['effective_from'] = 'A monthly contribution version must start on the first day of a month.';
            }
            if ($version->effective_until !== CarbonImmutable::parse($version->effective_until)->endOfMonth()->toDateString()) {
                $errors['effective_until'] = 'A monthly contribution version must end on the last day of a month.';
            }
        }

        return $errors;
    }

    /** @return list<string> */
    public function readinessIssues(Company $company, PayrollRun $run): array
    {
        $payDate = $run->pay_date->toDateString();
        $cutoffStart = $run->period->cutoff_start;
        $cutoffEnd = $run->period->cutoff_end;
        $months = [];
        for ($month = $cutoffStart->startOfMonth(); $month->lte($cutoffEnd); $month = $month->addMonth()) {
            $months[] = [
                'date' => $month->toDateString(),
                'label' => $month->format('Y-m'),
                'start' => max($month->toDateString(), $cutoffStart->toDateString()),
                'end' => min($month->endOfMonth()->toDateString(), $cutoffEnd->toDateString()),
            ];
        }
        $versions = $this->versions($company)->where('status', PayrollStatutoryRuleVersion::Verified)
            ->whereNotNull('verified_at')
            ->where('effective_from', '<=', max($payDate, $cutoffEnd->toDateString()))
            ->where('effective_until', '>=', min($payDate, $cutoffStart->startOfMonth()->toDateString()))
            ->get()->groupBy('agency');
        $earnings = $this->earnings($company)->where('is_active', true)
            ->where('effective_from', '<=', $cutoffEnd->toDateString())
            ->where(fn (Builder $query) => $query->whereNull('effective_until')
                ->orWhere('effective_until', '>=', $cutoffStart->toDateString()))
            ->get(['id', 'effective_from', 'effective_until']);

        $issues = [];
        foreach (PayrollStatutoryRuleVersion::AGENCIES as $agency => $label) {
            $frequency = $agency === 'bir' ? $run->group->frequency : 'monthly';
            $windows = $agency === 'bir' ? [[
                'date' => $payDate, 'label' => $payDate,
                'start' => $cutoffStart->toDateString(), 'end' => $cutoffEnd->toDateString(),
            ]] : $months;

            foreach ($windows as $window) {
                $applicable = $versions->get($agency, collect())->where('table_frequency', $frequency)
                    ->where('effective_from', '<=', $window['date'])->where('effective_until', '>=', $window['date']);
                if ($applicable->count() !== 1) {
                    $issues[] = $applicable->isEmpty()
                        ? "{$label} has no verified {$frequency} statutory rule for {$window['label']}."
                        : "{$label} has overlapping verified {$frequency} statutory rules for {$window['label']}.";

                    continue;
                }

                $earningIds = $earnings->filter(fn (PayrollComponent $earning): bool => $earning->effective_from->toDateString() <= $window['end']
                    && ($earning->effective_until === null || $earning->effective_until->toDateString() >= $window['start']))
                    ->modelKeys();
                $version = $applicable->first();
                if (array_diff($earningIds, array_column($version->earning_treatments, 'component_id')) !== []) {
                    $issues[] = "{$label} has earning components without verified statutory treatment for {$window['label']}.";
                }
            }
        }

        return $issues;
    }
}
