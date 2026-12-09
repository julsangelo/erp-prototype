<?php

namespace App\Accounting\Enums;

enum LedgerMode: string
{
    case BuiltIn = 'built_in';
    case ExternalCsv = 'external_csv';

    public function label(): string
    {
        return match ($this) {
            self::BuiltIn => 'Built-in general ledger',
            self::ExternalCsv => 'External accounting software (CSV)',
        };
    }
}
