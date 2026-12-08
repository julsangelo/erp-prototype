<?php

namespace App\Models;

use App\Purchasing\Enums\LineType;
use App\Purchasing\Enums\MatchMode;
use App\Purchasing\Enums\RecordStatus;
use App\Purchasing\Enums\VatStatus;
use Carbon\CarbonInterface;
use Database\Factories\SupplierFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $company_id
 * @property string $code
 * @property string $name
 * @property string|null $trade_name
 * @property string|null $tin
 * @property VatStatus $vat_status
 * @property string|null $address
 * @property string|null $city
 * @property string|null $contact_person
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $default_ewt_atc
 * @property string|null $default_ewt_rate
 * @property string|null $service_ewt_atc
 * @property string|null $service_ewt_rate
 * @property int $payment_terms_days
 * @property string $currency
 * @property MatchMode $match_mode
 * @property string|null $qty_tolerance_pct
 * @property string|null $price_tolerance_pct
 * @property string|null $price_tolerance_amount
 * @property LineType $default_line_type
 * @property bool $is_preferred
 * @property bool $is_subcontractor
 * @property int|null $subcontract_location_id
 * @property string|null $notes
 * @property RecordStatus $status
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
#[Fillable([
    'code', 'name', 'trade_name', 'tin', 'vat_status', 'address', 'city', 'contact_person', 'email',
    'phone', 'default_ewt_atc', 'default_ewt_rate', 'service_ewt_atc', 'service_ewt_rate',
    'payment_terms_days', 'currency', 'match_mode', 'qty_tolerance_pct', 'price_tolerance_pct',
    'price_tolerance_amount', 'default_line_type', 'is_preferred', 'is_subcontractor', 'notes',
])]
class Supplier extends Model
{
    /** @use HasFactory<SupplierFactory> */
    use HasFactory;

    public const string TIN_PATTERN = '/^\d{3}-\d{3}-\d{3}-\d{5}$/';

    protected $attributes = [
        'status' => RecordStatus::Active->value,
        'vat_status' => VatStatus::Vat->value,
        'match_mode' => MatchMode::ThreeWay->value,
        'default_line_type' => LineType::Stock->value,
        'currency' => 'PHP',
        'payment_terms_days' => 30,
        'is_preferred' => false,
        'is_subcontractor' => false,
    ];

    /**
     * Matching tolerances of this supplier; a null column falls back to the company setting.
     *
     * @return array{qty_pct: string, price_pct: string, price_amount: string, from_settings: array{qty_pct: bool, price_pct: bool, price_amount: bool}}
     */
    public function effectiveTolerance(?PurchasingSetting $settings = null): array
    {
        $settings ??= PurchasingSetting::current();

        return [
            'qty_pct' => $this->qty_tolerance_pct ?? $settings->qty_tolerance_pct,
            'price_pct' => $this->price_tolerance_pct ?? $settings->price_tolerance_pct,
            'price_amount' => $this->price_tolerance_amount ?? $settings->price_tolerance_amount,
            'from_settings' => [
                'qty_pct' => $this->qty_tolerance_pct === null,
                'price_pct' => $this->price_tolerance_pct === null,
                'price_amount' => $this->price_tolerance_amount === null,
            ],
        ];
    }

    public function isArchived(): bool
    {
        return $this->status === RecordStatus::Archived;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'vat_status' => VatStatus::class,
            'default_ewt_rate' => 'decimal:4',
            'service_ewt_rate' => 'decimal:4',
            'payment_terms_days' => 'integer',
            'match_mode' => MatchMode::class,
            'qty_tolerance_pct' => 'decimal:4',
            'price_tolerance_pct' => 'decimal:4',
            'price_tolerance_amount' => 'decimal:4',
            'default_line_type' => LineType::class,
            'is_preferred' => 'boolean',
            'is_subcontractor' => 'boolean',
            'subcontract_location_id' => 'integer',
            'status' => RecordStatus::class,
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }
}
