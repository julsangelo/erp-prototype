<?php

namespace App\Models;

use App\Purchasing\Enums\RecordStatus;
use Carbon\CarbonInterface;
use Database\Factories\DepartmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $company_id
 * @property string $code
 * @property string $name
 * @property RecordStatus $status
 * @property int|null $head_user_id
 * @property int|null $deputy_user_id
 * @property string|null $cost_centre_code
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read User|null $head
 * @property-read User|null $deputy
 * @property-read Collection<int, User> $members
 */
#[Fillable(['code', 'name', 'status', 'head_user_id', 'deputy_user_id', 'cost_centre_code'])]
class Department extends Model
{
    /** @use HasFactory<DepartmentFactory> */
    use HasFactory;

    protected $attributes = [
        'status' => RecordStatus::Active->value,
    ];

    /** @return BelongsTo<User, $this> */
    public function head(): BelongsTo
    {
        return $this->belongsTo(User::class, 'head_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function deputy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deputy_user_id');
    }

    /** @return HasMany<User, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** @return array{id: int, code: string, name: string, status: string} */
    public function toOption(): array
    {
        return ['id' => $this->id, 'code' => $this->code, 'name' => $this->name, 'status' => $this->status->value];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'status' => RecordStatus::class,
            'head_user_id' => 'integer',
            'deputy_user_id' => 'integer',
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }
}
