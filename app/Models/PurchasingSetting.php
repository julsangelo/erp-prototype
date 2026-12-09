<?php

namespace App\Models;

use App\Accounting\AccountRoles;
use App\Accounting\ChartResolver;
use App\Purchasing\Enums\MatchMode;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\PurchasingProfile;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $company_id
 * @property PurchasingProfile $business_profile
 * @property array<string, bool> $features
 * @property MatchMode $default_match_mode
 * @property string $qty_tolerance_pct
 * @property string $price_tolerance_pct
 * @property string $price_tolerance_amount
 * @property bool $prices_include_vat
 * @property bool $ewt_enabled
 * @property int|null $updated_by
 * @property array<string, string>|null $default_accounts
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Company|null $company
 * @property-read User|null $updatedBy
 */
#[Fillable([
    'company_id', 'business_profile', 'features', 'default_match_mode', 'qty_tolerance_pct',
    'price_tolerance_pct', 'price_tolerance_amount', 'prices_include_vat', 'ewt_enabled', 'default_accounts',
])]
class PurchasingSetting extends Model
{
    /**
     * Purchasing settings of the current company, created with the Manufacturing preset on first use.
     */
    public static function current(): self
    {
        $profile = PurchasingProfile::Manufacturing;

        return self::query()->firstOrCreate(
            ['company_id' => Company::current()->id],
            [
                'business_profile' => $profile,
                'features' => PurchasingFeature::map($profile->presetFeatures()),
                'default_match_mode' => $profile->defaultMatchMode(),
                'qty_tolerance_pct' => '2',
                'price_tolerance_pct' => '1',
                'price_tolerance_amount' => '500',
                'prices_include_vat' => false,
                'ewt_enabled' => true,
            ],
        );
    }

    /** Legacy default codes: a seed source for the chart of accounts mapping, no longer read for postings. */
    public const array DEFAULT_ACCOUNTS = [
        'grni' => '2110',
        'ap' => '2100',
        'input_vat' => '1410',
        'ewt_payable' => '2160',
        'ppv' => '5180',
        'asset_clearing' => '1590',
        'accrued_import' => '2120',
    ];

    /**
     * Account code for a role such as `grni` or `ap`, from the chart of accounts mapping (`accrued_import` is an
     * alias of `accrued_landed_cost`). A role with no account throws "No account is mapped to <role>…".
     */
    public function account(string $role): string
    {
        if (! AccountRoles::exists($role)) {
            throw new \InvalidArgumentException("Unknown purchasing account role [{$role}].");
        }

        return app(ChartResolver::class)->code($role);
    }

    public function enabled(PurchasingFeature $feature): bool
    {
        return $this->featureMap()[$feature->value];
    }

    /** @return array<string, bool> */
    public function featureMap(): array
    {
        $stored = $this->features;
        $map = [];

        foreach (PurchasingFeature::cases() as $feature) {
            $map[$feature->value] = ($stored[$feature->value] ?? false) === true;
        }

        return $map;
    }

    /**
     * @return array{business_profile: string, features: array<string, bool>, default_match_mode: string, qty_tolerance_pct: string, price_tolerance_pct: string, price_tolerance_amount: string, prices_include_vat: bool, ewt_enabled: bool}
     */
    public function toSettingsArray(): array
    {
        return [
            'business_profile' => $this->business_profile->value,
            'features' => $this->featureMap(),
            'default_match_mode' => $this->default_match_mode->value,
            'qty_tolerance_pct' => $this->qty_tolerance_pct,
            'price_tolerance_pct' => $this->price_tolerance_pct,
            'price_tolerance_amount' => $this->price_tolerance_amount,
            'prices_include_vat' => $this->prices_include_vat,
            'ewt_enabled' => $this->ewt_enabled,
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
            'business_profile' => PurchasingProfile::class,
            'features' => 'array',
            'default_accounts' => 'array',
            'default_match_mode' => MatchMode::class,
            'qty_tolerance_pct' => 'decimal:4',
            'price_tolerance_pct' => 'decimal:4',
            'price_tolerance_amount' => 'decimal:4',
            'prices_include_vat' => 'boolean',
            'ewt_enabled' => 'boolean',
            'updated_by' => 'integer',
        ];
    }
}
