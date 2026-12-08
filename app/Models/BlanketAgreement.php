<?php

namespace App\Models;

use App\Purchasing\Enums\BlanketAgreementStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $company_id
 * @property string $number
 * @property int $supplier_id
 * @property CarbonInterface $valid_from
 * @property CarbonInterface $valid_to
 * @property string $currency
 * @property BlanketAgreementStatus $status
 * @property string|null $notes
 * @property int|null $activated_by
 * @property CarbonInterface|null $activated_at
 * @property int|null $closed_by
 * @property CarbonInterface|null $closed_at
 * @property string|null $close_reason
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Supplier|null $supplier
 * @property-read Collection<int, BlanketAgreementLine> $lines
 */
class BlanketAgreement extends Model
{
    protected $attributes = [
        'status' => 'draft',
        'currency' => 'PHP',
    ];

    /** Active and the date falls inside the validity period. */
    public function isUsableOn(CarbonInterface $date): bool
    {
        $day = $date->toDateString();

        return $this->status === BlanketAgreementStatus::Active
            && $this->valid_from->toDateString() <= $day
            && $this->valid_to->toDateString() >= $day;
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return HasMany<BlanketAgreementLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(BlanketAgreementLine::class, 'agreement_id')->orderBy('id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'supplier_id' => 'integer',
            'valid_from' => 'date',
            'valid_to' => 'date',
            'status' => BlanketAgreementStatus::class,
            'activated_by' => 'integer',
            'activated_at' => 'datetime',
            'closed_by' => 'integer',
            'closed_at' => 'datetime',
        ];
    }
}
