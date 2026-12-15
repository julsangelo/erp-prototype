<?php

namespace App\Models;

use App\Accounting\ChartResolver;
use App\Inventory\Enums\AccountRole;
use App\Inventory\Enums\BusinessProfile;
use App\Inventory\Enums\CostingMethod;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\RecostMode;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $company_id
 * @property BusinessProfile $business_profile
 * @property array<string, bool> $features
 * @property CostingMethod $default_costing_method
 * @property CarbonInterface|null $stock_frozen_until
 * @property string $over_receipt_tolerance_pct
 * @property int $retention_years
 * @property array<string, string>|null $default_accounts Legacy company default codes keyed by role (seed source for the chart mapping).
 * @property RecostMode $recost_mode
 * @property int $recost_horizon_days
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Company|null $company
 * @property-read User|null $updatedBy
 */
#[Fillable([
    'company_id', 'business_profile', 'features', 'default_costing_method', 'stock_frozen_until',
    'over_receipt_tolerance_pct', 'retention_years', 'default_accounts', 'recost_mode', 'recost_horizon_days',
])]
class InventorySetting extends Model
{
    public const array RETENTION_OPTIONS = [10, 5];

    public const int RECOST_HORIZON_DEFAULT = 90;

    public const int RECOST_HORIZON_MAX = 366;

    /**
     * Settings of the current company, created with the Manufacturing preset on first use.
     */
    public static function current(): self
    {
        $profile = BusinessProfile::Manufacturing;

        return self::query()->firstOrCreate(
            ['company_id' => Company::current()->id],
            fn (): array => [
                'business_profile' => $profile,
                'features' => Feature::map($profile->presetFeatures()),
                'default_costing_method' => CostingMethod::MovingAverage,
                'over_receipt_tolerance_pct' => 5,
                'retention_years' => 10,
                'recost_mode' => RecostMode::defaultFor(self::purchasingProfile()),
                'recost_horizon_days' => self::RECOST_HORIZON_DEFAULT,
            ],
        );
    }

    /** The company's recost mode, read-only: no settings row is created (the default applies until one exists). */
    public static function recostMode(): RecostMode
    {
        $mode = self::query()->where('company_id', Company::current()->id)->toBase()->value('recost_mode');

        return (is_string($mode) ? RecostMode::tryFrom($mode) : null) ?? RecostMode::defaultFor(self::purchasingProfile());
    }

    /** Business profile stored in Purchasing settings (the only place a Services profile exists), if any. */
    private static function purchasingProfile(): ?string
    {
        $profile = PurchasingSetting::query()->where('company_id', Company::current()->id)->toBase()->value('business_profile');

        return is_string($profile) ? $profile : null;
    }

    public function enabled(Feature $feature): bool
    {
        return $this->featureMap()[$feature->value];
    }

    /**
     * Company default account codes per AccountRole, from the chart of accounts mapping ('' when a role has no
     * account). default_accounts itself is a legacy seed source only.
     *
     * @return array<string, string>
     */
    public function defaultAccounts(): array
    {
        $chart = app(ChartResolver::class);
        $accounts = [];

        foreach (AccountRole::cases() as $role) {
            $accounts[$role->value] = $chart->companyAccount($role->value)->code ?? '';
        }

        return $accounts;
    }

    /** @return array<string, bool> */
    public function featureMap(): array
    {
        $stored = $this->features;
        $map = [];

        foreach (Feature::cases() as $feature) {
            $map[$feature->value] = ($stored[$feature->value] ?? false) === true;
        }

        return $map;
    }

    /**
     * @return array{business_profile: string, features: array<string, bool>, default_costing_method: string, stock_frozen_until: string|null, over_receipt_tolerance_pct: float, retention_years: int, recost_mode: string, recost_horizon_days: int}
     */
    public function toSettingsArray(): array
    {
        return [
            'business_profile' => $this->business_profile->value,
            'features' => $this->featureMap(),
            'default_costing_method' => $this->default_costing_method->value,
            'stock_frozen_until' => $this->stock_frozen_until?->toDateString(),
            'over_receipt_tolerance_pct' => (float) $this->over_receipt_tolerance_pct,
            'retention_years' => $this->retention_years,
            'recost_mode' => $this->recost_mode->value,
            'recost_horizon_days' => $this->recost_horizon_days,
        ];
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** @return BelongsTo<User, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'business_profile' => BusinessProfile::class,
            'features' => 'array',
            'default_costing_method' => CostingMethod::class,
            'stock_frozen_until' => 'date',
            'over_receipt_tolerance_pct' => 'decimal:2',
            'retention_years' => 'integer',
            'default_accounts' => 'array',
            'recost_mode' => RecostMode::class,
            'recost_horizon_days' => 'integer',
            'updated_by' => 'integer',
        ];
    }
}
