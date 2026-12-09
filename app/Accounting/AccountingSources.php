<?php

namespace App\Accounting;

use Closure;

/**
 * Registry of accounting_journal_entries source types (free strings such as 'payment_voucher'). A module registers
 * its type once from its own service provider (AccountingJournal::registerSource()); Journal entries, the general
 * ledger and Post to GL then show the label, the document number and a link without knowing the module.
 * An unregistered type still works and shows as "<type> #<id>" with no link.
 */
final class AccountingSources
{
    /** @var array<string, array{label: string, url: Closure(int): ?string, numbers: (Closure(list<int>): array<int, string>)|null, group: string}> */
    private static array $sources = [];

    /**
     * @param  callable(int): ?string  $urlResolver  link to the source document, or null
     * @param  (callable(list<int>): array<int, string>)|null  $numberResolver  document numbers by id, one call per type
     * @param  string  $group  Source filter group on Journal entries (e.g. Payables, Assets, Manual)
     */
    public static function register(string $type, string $label, callable $urlResolver, ?callable $numberResolver = null, string $group = 'Accounting'): void
    {
        self::$sources[$type] = [
            'label' => $label,
            'url' => Closure::fromCallable($urlResolver),
            'numbers' => $numberResolver === null ? null : Closure::fromCallable($numberResolver),
            'group' => $group,
        ];
    }

    public static function has(string $type): bool
    {
        return isset(self::$sources[$type]);
    }

    public static function label(string $type): string
    {
        return self::$sources[$type]['label'] ?? $type;
    }

    public static function group(string $type): string
    {
        return self::$sources[$type]['group'] ?? 'Accounting';
    }

    /** @return list<string> distinct Source filter groups of the registered types */
    public static function groups(): array
    {
        return array_values(array_unique(array_map(fn (array $source): string => $source['group'], self::$sources)));
    }

    /**
     * Registered types of a group.
     *
     * @return list<string>
     */
    public static function typesOf(string $group): array
    {
        return array_keys(array_filter(self::$sources, fn (array $source): bool => $source['group'] === $group));
    }

    /**
     * Label and link per source: the registered number (else "<label> #<id>") and URL.
     *
     * @param  iterable<array{0: string, 1: int}>  $sources  [type, id] pairs
     * @return array<string, array{label: string, href: string|null}> keyed "type#id"
     */
    public static function describe(iterable $sources): array
    {
        $byType = [];

        foreach ($sources as [$type, $id]) {
            $byType[$type][$id] = true;
        }

        $result = [];

        foreach ($byType as $type => $ids) {
            $ids = array_map('intval', array_keys($ids));
            $source = self::$sources[$type] ?? null;
            $numbers = $source !== null && $source['numbers'] !== null ? ($source['numbers'])($ids) : [];

            foreach ($ids as $id) {
                $result["{$type}#{$id}"] = [
                    'label' => isset($numbers[$id]) ? (string) $numbers[$id] : self::label($type)." #{$id}",
                    'href' => $source !== null ? ($source['url'])($id) : null,
                ];
            }
        }

        return $result;
    }

    /** Test helper: forget registrations made by a test. */
    public static function forget(string $type): void
    {
        unset(self::$sources[$type]);
    }
}
