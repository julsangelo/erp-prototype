<?php

namespace App\Models;

use App\Inventory\Enums\ReasonAffects;
use App\Inventory\Enums\RecordStatus;
use Carbon\CarbonInterface;
use Database\Factories\ReasonCodeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $company_id
 * @property string $code
 * @property string $name
 * @property ReasonAffects $affects
 * @property string|null $gl_account Legacy database compatibility; canonical mapping is account_role_mappings.
 * @property bool $requires_approval
 * @property list<string>|null $required_attachments
 * @property bool $is_system
 * @property RecordStatus $status
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
#[Fillable(['company_id', 'code', 'name', 'affects', 'gl_account', 'requires_approval', 'required_attachments', 'is_system', 'status'])]
class ReasonCode extends Model
{
    /** @use HasFactory<ReasonCodeFactory> */
    use HasFactory;

    protected $attributes = [
        'status' => 'active',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'affects' => ReasonAffects::class,
            'requires_approval' => 'boolean',
            'required_attachments' => 'array',
            'is_system' => 'boolean',
            'status' => RecordStatus::class,
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }
}
