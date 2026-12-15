<?php

namespace App\Models;

use App\Support\AppendOnlyQueryBuilder;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use LogicException;

/**
 * @property int $id
 * @property int $company_id
 * @property int $employee_id
 * @property int $leave_type_id
 * @property int|null $created_by
 * @property string $kind
 * @property string $transaction_key
 * @property CarbonInterface $effective_on
 * @property CarbonInterface|null $expires_on
 * @property int $quantity_units
 * @property int $credit_units
 * @property int $consumed_units
 * @property int $reserved_units
 * @property array<int, int> $allocations
 * @property string $reason
 */
class LeaveBalanceEntry extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function newBaseQueryBuilder(): Builder
    {
        $connection = $this->getConnection();

        return new AppendOnlyQueryBuilder($connection, $connection->getQueryGrammar(), $connection->getPostProcessor());
    }

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('Leave balance entries cannot be changed.'));
        static::deleting(fn (): never => throw new LogicException('Leave balance entries cannot be deleted.'));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'employee_id' => 'integer',
            'leave_type_id' => 'integer',
            'created_by' => 'integer',
            'effective_on' => 'date:Y-m-d',
            'expires_on' => 'date:Y-m-d',
            'quantity_units' => 'integer',
            'credit_units' => 'integer',
            'consumed_units' => 'integer',
            'reserved_units' => 'integer',
            'allocations' => 'array',
        ];
    }
}
