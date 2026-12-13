<?php

namespace App\Support;

use Brick\Math\BigDecimal;

/**
 * @phpstan-type Bracket array{lower: string, upper?: string|null, basis_floor?: string|null, basis_cap?: string|null, employee_amount?: string|null, employer_amount?: string|null, employee_rate?: string|null, employer_rate?: string|null, ec_amount?: string|null, employee_mpf?: string|null, employer_mpf?: string|null}
 */
final class StatutoryRuleTable
{
    public const string Money = '/\A[0-9]{1,12}(?:\.[0-9]{1,2})?\z/';

    public const string Rate = '/\A(?:0(?:\.[0-9]{1,8})?|1(?:\.0{1,8})?)\z/';

    public const array AmountFields = ['basis_floor', 'basis_cap', 'employee_amount', 'employer_amount', 'ec_amount', 'employee_mpf', 'employer_mpf'];

    public const array RateFields = ['employee_rate', 'employer_rate'];

    /** @return list<string> */
    public static function fields(string $agency): array
    {
        return match ($agency) {
            'sss' => ['employee_amount', 'employer_amount', 'ec_amount', 'employee_mpf', 'employer_mpf'],
            'philhealth' => ['basis_floor', 'basis_cap', 'employee_rate', 'employer_rate'],
            'pag_ibig' => ['basis_cap', 'employee_rate', 'employer_rate'],
            'bir' => ['employee_amount', 'employee_rate'],
            default => throw new \InvalidArgumentException('Unsupported statutory agency.'),
        };
    }

    /**
     * @param  list<Bracket>  $brackets
     * @return array<string, string>
     */
    public static function errors(string $agency, array $brackets): array
    {
        if ($brackets === []) {
            return ['brackets' => 'Enter a complete bracket table before verification.'];
        }

        $fields = self::fields($agency);
        $errors = [];
        $expectedLower = '0';
        foreach ($brackets as $index => $bracket) {
            $prefix = "brackets.{$index}";
            $lower = BigDecimal::of($bracket['lower']);
            $upper = $bracket['upper'] ?? null;
            if ($expectedLower === null || ! $lower->isEqualTo($expectedLower)) {
                $errors["{$prefix}.lower"] = 'Start at zero and match each preceding exclusive upper bound.';
            }
            if ($upper !== null && $lower->isGreaterThanOrEqualTo($upper)) {
                $errors["{$prefix}.upper"] = 'The upper bound must exceed the lower bound.';
            }
            if (($index === count($brackets) - 1) !== ($upper === null)) {
                $errors["{$prefix}.upper"] = 'Only the final bracket must have an open upper bound.';
            }
            $expectedLower = $upper;

            foreach ([...self::AmountFields, ...self::RateFields] as $field) {
                $required = in_array($field, $fields, true);
                if ($required !== isset($bracket[$field])) {
                    $errors["{$prefix}.{$field}"] = $required
                        ? 'Enter the source value, including zero where applicable.'
                        : 'This field does not apply to the selected agency.';
                }
            }

            if (isset($bracket['basis_floor'], $bracket['basis_cap'])
                && BigDecimal::of($bracket['basis_floor'])->isGreaterThan($bracket['basis_cap'])) {
                $errors["{$prefix}.basis_cap"] = 'The basis cap must be at least the basis floor.';
            }
            if (isset($bracket['basis_cap']) && BigDecimal::of($bracket['basis_cap'])->isZero()) {
                $errors["{$prefix}.basis_cap"] = 'The basis cap must be positive.';
            }
        }

        return $errors;
    }

    /**
     * @param  list<Bracket>  $brackets
     * @return Bracket|null
     */
    public static function bracketFor(array $brackets, string $basis): ?array
    {
        $amount = BigDecimal::of($basis);
        foreach ($brackets as $bracket) {
            if ($amount->isGreaterThanOrEqualTo($bracket['lower'])
                && (! isset($bracket['upper']) || $amount->isLessThan($bracket['upper']))) {
                return $bracket;
            }
        }

        return null;
    }
}
