<?php

namespace Database\Seeders;

use App\Inventory\InventoryBootstrapper;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(DemoUserSeeder::class);
        $this->call(InventoryDemoSeeder::class);
        app(InventoryBootstrapper::class)->ensureForCompany(Company::current());
        $this->call(PurchasingSeeder::class);

        $testEmail = 'test@example.com';

        User::firstOrCreate(
            ['email' => $testEmail],
            fn (): array => User::factory()->raw(['name' => 'Test User', 'email' => $testEmail]),
        );
    }
}
