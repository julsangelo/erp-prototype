<?php

namespace App\Purchasing;

/**
 * BIR expanded withholding tax codes (ATC) used on purchases.
 */
final class EwtCode
{
    /** @var array<string, array{string, string}> code => [label, rate %] */
    public const array CODES = [
        'WC158' => ['1% on goods (corporate)', '1.0000'],
        'WI158' => ['1% on goods (individual)', '1.0000'],
        'WC160' => ['2% on services (corporate)', '2.0000'],
        'WI160' => ['2% on services (individual)', '2.0000'],
        'WC120' => ['2% on contractors (corporate)', '2.0000'],
        'WI120' => ['2% on contractors (individual)', '2.0000'],
        'WC100' => ['5% on rentals (corporate)', '5.0000'],
    ];

    /** @return list<array{code: string, label: string, rate: string}> */
    public static function all(): array
    {
        $codes = [];

        foreach (self::CODES as $code => [$label, $rate]) {
            $codes[] = ['code' => $code, 'label' => $label, 'rate' => $rate];
        }

        return $codes;
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::CODES);
    }

    public static function exists(string $code): bool
    {
        return array_key_exists($code, self::CODES);
    }

    /**
     * Withholding rate in percent, e.g. "1.0000"; null for an unknown code.
     */
    public static function rate(string $code): ?string
    {
        return self::CODES[$code][1] ?? null;
    }
}
