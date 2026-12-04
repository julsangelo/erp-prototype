<?php

namespace Database\Seeders;

use App\Models\User;
use App\UserRole;
use Illuminate\Database\Seeder;

class DemoUserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }

        $email = 'system.admin@example.com';
        $attributes = ['name' => 'System Admin', 'role' => UserRole::Admin];

        $user = User::where('email', $email)->first()
            ?? User::where('email', 'john.doe@example.com')->first()
            ?? User::firstOrCreate(['email' => $email], [...$attributes, 'password' => 'strongpassword']);

        $user->fill([...$attributes, 'email' => $email]);

        if ($user->isDirty()) {
            $user->save();
        }
    }
}
