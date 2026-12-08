<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $company_id
 * @property string $prefix
 * @property int $year
 * @property int $next_number
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
#[Fillable(['company_id', 'prefix', 'year', 'next_number'])]
class DocumentSequence extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'year' => 'integer',
            'next_number' => 'integer',
        ];
    }
}
