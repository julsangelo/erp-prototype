<?php

namespace App\Accounting;

use App\Accounting\Enums\MappingScope;
use App\Models\AccountingSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Legacy account values the chart could not take as they were, kept on accounting_settings.legacy_review and shown
 * on Account mapping until the role is mapped for that scope (or the item is dismissed):
 *  - invalid_code: a category column, reason code or settings JSON held a code that is not digits only. Resolution
 *    falls back to the parents or the company default meanwhile.
 *  - conflict: Inventory and Purchasing settings held different overrides for the same role; Inventory's was kept
 *    (kept holds "<code> from <source>").
 *
 * @phpstan-type ReviewItem array{key: string, kind: string, scope: string, scope_id: int, role: string, code: string, source: string, kept: string|null}
 */
final class LegacyReview
{
    public const string INVALID_CODE = 'invalid_code';

    public const string CONFLICT = 'conflict';

    public static function record(int $companyId, string $kind, MappingScope $scope, int $scopeId, string $role, string $code, string $source, ?string $kept = null): void
    {
        $item = [
            'key' => implode('|', [$kind, $scope->value, $scopeId, $role, $code]),
            'kind' => $kind,
            'scope' => $scope->value,
            'scope_id' => $scopeId,
            'role' => $role,
            'code' => $code,
            'source' => $source,
            'kept' => $kept,
        ];
        $added = DB::transaction(function () use ($companyId, $item): bool {
            $settings = self::locked($companyId);
            $items = self::items($settings);

            foreach ($items as $existing) {
                if ($existing['key'] === $item['key']) {
                    return false;
                }
            }

            $settings->forceFill(['legacy_review' => [...$items, $item]])->save();

            return true;
        }, attempts: 3);

        if (! $added) {
            return;
        }

        Log::warning('Accounting chart: '.self::message($item), ['company_id' => $companyId, 'role' => $role, 'scope' => $scope->value, 'scope_id' => $scopeId, 'code' => $code]);
    }

    /** Mapping the role for the scope settles its review items. */
    public static function settle(int $companyId, string $role, MappingScope $scope, int $scopeId): void
    {
        self::remove($companyId, fn (array $item): bool => $item['role'] === $role && $item['scope'] === $scope->value && $item['scope_id'] === $scopeId);
    }

    public static function dismiss(int $companyId, string $key): bool
    {
        return self::remove($companyId, fn (array $item): bool => $item['key'] === $key);
    }

    /**
     * Open items with their message, oldest first.
     *
     * @return list<array{key: string, kind: string, scope: string, scope_id: int, role: string, code: string, source: string, kept: string|null, message: string}>
     */
    public static function open(int $companyId): array
    {
        return array_map(fn (array $item): array => [...$item, 'message' => self::message($item)], self::items(AccountingSetting::forCompany($companyId)));
    }

    /** @param  ReviewItem  $item */
    public static function message(array $item): string
    {
        return $item['kind'] === self::CONFLICT
            ? "{$item['source']} used account '{$item['code']}' for {$item['role']}, but {$item['kept']} was kept. Check the mapping of {$item['role']}."
            : "{$item['source']} used account '{$item['code']}', which is not a valid chart code. Map {$item['role']} for it.";
    }

    /** @param  callable(ReviewItem): bool  $match */
    private static function remove(int $companyId, callable $match): bool
    {
        return DB::transaction(function () use ($companyId, $match): bool {
            $settings = self::locked($companyId);
            $items = self::items($settings);
            $kept = array_values(array_filter($items, fn (array $item): bool => ! $match($item)));

            if (count($kept) === count($items)) {
                return false;
            }

            $settings->forceFill(['legacy_review' => $kept === [] ? null : $kept])->save();

            return true;
        }, attempts: 3);
    }

    /** The settings row, locked for the read-modify-write so concurrent saves never drop an item. */
    private static function locked(int $companyId): AccountingSetting
    {
        $id = AccountingSetting::forCompany($companyId)->id;

        return AccountingSetting::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    /** @return list<ReviewItem> */
    private static function items(AccountingSetting $settings): array
    {
        $items = [];

        foreach ((array) ($settings->legacy_review ?? []) as $row) {
            if (! is_array($row) || ! isset($row['key'], $row['kind'], $row['scope'], $row['role'], $row['code'], $row['source'])) {
                continue;
            }

            $items[] = [
                'key' => (string) $row['key'],
                'kind' => (string) $row['kind'],
                'scope' => (string) $row['scope'],
                'scope_id' => (int) ($row['scope_id'] ?? 0),
                'role' => (string) $row['role'],
                'code' => (string) $row['code'],
                'source' => (string) $row['source'],
                'kept' => isset($row['kept']) ? (string) $row['kept'] : null,
            ];
        }

        return $items;
    }
}
