<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['employee_id'])]
class EmployeeSensitiveRecord extends Model
{
    protected $hidden = ['private_details', 'payroll_details'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'private_details' => 'encrypted:array',
            'payroll_details' => 'encrypted:array',
        ];
    }
}
