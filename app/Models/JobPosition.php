<?php

namespace App\Models;

use App\Purchasing\Enums\RecordStatus;
use Database\Factories\JobPositionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $company_id
 * @property int $department_id
 * @property string $code
 * @property string $title
 * @property string|null $description
 * @property bool $is_active
 * @property-read Department $department
 */
#[Fillable(['code', 'title', 'department_id', 'description', 'is_active'])]
class JobPosition extends Model
{
    /** @use HasFactory<JobPositionFactory> */
    use HasFactory;

    protected $attributes = ['is_active' => true];

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @param Builder<JobPosition> $query */
    #[Scope]
    protected function assignableTo(Builder $query, Company $company, int $departmentId): void
    {
        $query->where('company_id', $company->id)
            ->where('department_id', $departmentId)
            ->where('is_active', true)
            ->whereHas('department', fn (Builder $department) => $department
                ->where('company_id', $company->id)->where('status', RecordStatus::Active));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['company_id' => 'integer', 'department_id' => 'integer', 'is_active' => 'boolean'];
    }
}
