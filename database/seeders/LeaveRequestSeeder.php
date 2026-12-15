<?php

namespace Database\Seeders;

use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Database\Seeder;

class LeaveRequestSeeder extends Seeder
{
    public function run(): void
    {
        LeaveRequest::factory()->create(['requested_by' => User::factory()->withRole('hr_officer')]);
    }
}
