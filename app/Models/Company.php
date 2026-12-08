<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $name
 * @property string|null $tin
 * @property string|null $branch_code
 * @property string|null $address
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
#[Fillable(['name', 'tin', 'branch_code', 'address'])]
class Company extends Model
{
    /**
     * The single company this installation runs for.
     */
    public static function current(): self
    {
        return self::query()->orderBy('id')->firstOrFail();
    }
}
