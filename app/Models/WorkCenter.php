<?php

namespace App\Models;

use App\Inventory\Enums\RecordStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * A line or station with an hourly labour cost, an hourly overhead rate and a daily capacity.
 *
 * @property int $id
 * @property int $company_id
 * @property string $code
 * @property string $name
 * @property string $cost_per_hour
 * @property string $overhead_per_hour
 * @property string $capacity_hours_per_day
 * @property string $efficiency_pct
 * @property RecordStatus $status
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class WorkCenter extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['status' => 'active'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'cost_per_hour' => 'decimal:4',
            'overhead_per_hour' => 'decimal:4',
            'capacity_hours_per_day' => 'decimal:2',
            'efficiency_pct' => 'decimal:2',
            'status' => RecordStatus::class,
        ];
    }
}
