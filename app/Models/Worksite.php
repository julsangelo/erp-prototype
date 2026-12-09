<?php

namespace App\Models;

use Database\Factories\WorksiteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $company_id
 * @property string $code
 * @property string $name
 * @property string $address
 * @property string $timezone
 * @property bool $is_active
 * @property int|null $created_by
 * @property int|null $updated_by
 */
#[Fillable(['code', 'name', 'address', 'timezone', 'is_active'])]
class Worksite extends Model
{
    /** @use HasFactory<WorksiteFactory> */
    use HasFactory;

    protected $attributes = ['is_active' => true];

    /** @param Builder<Worksite> $query */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['company_id' => 'integer', 'is_active' => 'boolean'];
    }
}
