<?php

namespace App\Support;

use App\Models\ActivityLog;
use Illuminate\Support\Str;

class ActivityPrivacy
{
    public static function isRestricted(string $event): bool
    {
        return Str::startsWith(strtolower($event), ['hr.', 'payroll.']);
    }

    public static function mask(ActivityLog $entry): void
    {
        $event = $entry->event ?? '';
        if ($event === '' || self::isRestricted($event)) {
            // The general audit trail retains only the event, actor, time and origin.
            $entry->subject_type = null;
            $entry->subject_id = null;
            $entry->properties = null;
        } else {
            $properties = $entry->properties ?? [];
            $visible = self::publicProperties($properties);
            if ($visible === $properties) {
                return;
            }
            $entry->properties = $visible ?: null;
        }

        $entry->description = Str::headline(str_replace('.', ' ', $event));
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function publicProperties(array $values, string $parent = ''): array
    {
        $visible = [];
        foreach ($values as $key => $value) {
            $field = $parent.Str::snake((string) $key);
            if (preg_match('/salary|compensation|(?:gross|net|basic)_pay|(?:hourly|daily|pay)_rate|wage|gov(?:ernment|t)_?id|national_id|passport|bank|account_(?:number|no)|iban|phil_?health|pag_?ibig|(?:^|_)(?:sss|tin)(?:_|$)|tax_id|(?:document|file)s?_.*(?:content|body|data|bytes|base64)|attachment/i', $field)) {
                continue;
            }

            if (is_array($value)) {
                $items = self::publicProperties($value, $field.'_');
                if ($items !== [] || $value === []) {
                    $visible[$key] = $items;
                }
            } else {
                $visible[$key] = $value;
            }
        }

        return $visible;
    }
}
