<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\EmployeeDocumentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $employee_id
 * @property string $category
 * @property bool $is_required
 * @property string|null $storage_name
 * @property string|null $mime_type
 * @property int|null $size_bytes
 * @property CarbonInterface|null $received_at
 */
class EmployeeDocument extends Model
{
    /** @use HasFactory<EmployeeDocumentFactory> */
    use HasFactory;

    public const array CATEGORIES = [
        'identity' => 'Identity',
        'employment' => 'Employment',
        'personal' => 'Personal',
        'medical' => 'Medical',
        'disciplinary' => 'Disciplinary',
        'other' => 'Other',
    ];

    protected $hidden = ['storage_name'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'employee_id' => 'integer',
            'is_required' => 'boolean',
            'size_bytes' => 'integer',
            'received_at' => 'immutable_datetime',
        ];
    }
}
