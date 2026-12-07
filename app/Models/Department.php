<?php

namespace App\Models;

use App\Purchasing\Enums\RecordStatus;
use Carbon\CarbonInterface;
use Database\Factories\DepartmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $company_id
 * @property string $code
 * @property string $name
 * @property RecordStatus $status
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
#[Fillable(['code', 'name', 'status'])]
class Department extends Model
{
    /** @use HasFactory<DepartmentFactory> */
    use HasFactory;

    protected $attributes = [
        'status' => RecordStatus::Active->value,
    ];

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
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }
}
