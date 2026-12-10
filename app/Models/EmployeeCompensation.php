<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Database\Factories\EmployeeCompensationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $employee_id
 * @property string $effective_from
 * @property string $pay_basis
 * @property int|string $basic_rate_units
 * @property string $currency
 * @property string $change_reason
 * @property int|null $created_by
 */
#[Fillable(['effective_from', 'pay_basis', 'basic_rate_units', 'change_reason'])]
class EmployeeCompensation extends Model
{
    /** @use HasFactory<EmployeeCompensationFactory> */
    use HasFactory;

    public const int RATE_SCALE = 4;

    protected $table = 'employee_compensations';

    protected $attributes = ['currency' => 'PHP'];

    protected $hidden = ['basic_rate_units', 'change_reason'];

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function basicRate(): string
    {
        return (string) BigDecimal::ofUnscaledValue($this->basic_rate_units, self::RATE_SCALE);
    }
}
