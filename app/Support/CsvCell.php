<?php

namespace App\Support;

/** Stops spreadsheet apps from evaluating user-supplied text (item names, partners, lot numbers) as a formula. */
final class CsvCell
{
    public static function safe(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }
}
