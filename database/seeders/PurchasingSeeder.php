<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Department;
use App\Models\PurchasingSetting;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Purchasing\Enums\LineType;
use App\Purchasing\Enums\MatchMode;
use App\Purchasing\Enums\VatStatus;
use Illuminate\Database\Seeder;

/**
 * Purchasing demo data: departments, suppliers from the mockups, the default approval
 * matrix and (local/testing only) one demo user per purchasing role.
 */
class PurchasingSeeder extends Seeder
{
    /** @var array<string, string> code => name */
    private const array DEPARTMENTS = [
        'PROD' => 'Production',
        'WH' => 'Warehouse',
        'QA' => 'Quality assurance',
        'PUR' => 'Purchasing',
        'ADM' => 'Administration',
    ];

    public function run(): void
    {
        PurchasingSetting::current();
        (new DefaultApprovalMatrixSeeder)->run();

        $companyId = Company::current()->id;

        foreach (self::DEPARTMENTS as $code => $name) {
            $department = Department::query()->firstOrNew(['company_id' => $companyId, 'code' => $code]);
            $department->company_id = $companyId;
            $department->fill(['code' => $code, 'name' => $name]);
            $department->save();
        }

        foreach ($this->suppliers() as $attributes) {
            $supplier = Supplier::query()->firstOrNew(['company_id' => $companyId, 'code' => $attributes['code']]);
            $supplier->company_id = $companyId;
            $supplier->fill($attributes);
            $supplier->save();
        }

        $this->demoUsers();

        if (app()->environment('local')) {
            $this->call(PurchasingDemoDocumentsSeeder::class);
            $this->call(PurchasingDemoBillingSeeder::class);
        }
    }

    /** @return list<array<string, mixed>> */
    private function suppliers(): array
    {
        return [
            [
                'code' => 'DFC', 'name' => 'Davao Fruits Corp', 'trade_name' => 'Fruit purées and fresh produce',
                'tin' => '123-456-789-00000', 'vat_status' => VatStatus::Vat, 'city' => 'Davao City',
                'address' => 'Km 7 McArthur Highway, Bangkal', 'contact_person' => 'Lorna Bautista',
                'email' => 'orders@davaofruits.example', 'phone' => '+63 82 234 5678',
                'default_ewt_atc' => 'WC158', 'default_ewt_rate' => '1', 'service_ewt_atc' => 'WC160', 'service_ewt_rate' => '2',
                'payment_terms_days' => 30, 'currency' => 'PHP', 'match_mode' => MatchMode::ThreeWay,
                'default_line_type' => LineType::Stock, 'is_preferred' => true,
                'notes' => 'QC hold for food items on receipt.',
            ],
            [
                'code' => 'PPS', 'name' => 'Pacific Pack & Supply Inc.', 'trade_name' => 'Bottles, labels and packaging',
                'tin' => '234-567-891-00000', 'vat_status' => VatStatus::Vat, 'city' => 'Valenzuela City',
                'contact_person' => 'Marco Lim', 'email' => 'sales@pacificpack.example', 'phone' => '+63 2 8292 1100',
                'default_ewt_atc' => 'WC158', 'default_ewt_rate' => '1', 'service_ewt_atc' => 'WC160', 'service_ewt_rate' => '2',
                'payment_terms_days' => 30, 'currency' => 'PHP', 'match_mode' => MatchMode::ThreeWay,
                'qty_tolerance_pct' => '2', 'price_tolerance_pct' => '1',
                'default_line_type' => LineType::Stock, 'is_preferred' => true,
            ],
            [
                'code' => 'SWC', 'name' => 'Sweet Co', 'trade_name' => 'Cane sugar',
                'tin' => '345-678-912-00000', 'vat_status' => VatStatus::Vat, 'city' => 'Bacolod City',
                'contact_person' => 'Ana Villanueva', 'email' => 'trade@sweetco.example',
                'default_ewt_atc' => 'WC158', 'default_ewt_rate' => '1',
                'payment_terms_days' => 30, 'currency' => 'PHP', 'match_mode' => MatchMode::ThreeWay,
                'default_line_type' => LineType::Stock, 'is_preferred' => false,
            ],
            [
                'code' => 'CPS', 'name' => 'CleanPro Services', 'trade_name' => 'Plant sanitation services',
                'tin' => '456-789-123-00000', 'vat_status' => VatStatus::Vat, 'city' => 'Quezon City',
                'contact_person' => 'Ramon Garcia', 'email' => 'billing@cleanpro.example',
                'service_ewt_atc' => 'WC160', 'service_ewt_rate' => '2',
                'payment_terms_days' => 15, 'currency' => 'PHP', 'match_mode' => MatchMode::TwoWay,
                'default_line_type' => LineType::Service, 'is_preferred' => false,
            ],
            [
                'code' => 'OTE', 'name' => 'Orient Tomato Exports', 'trade_name' => 'Tomato paste (import)',
                'tin' => null, 'vat_status' => VatStatus::NonVat, 'city' => 'Tianjin',
                'address' => 'Binhai New Area, Tianjin, China', 'contact_person' => 'Li Wei',
                'email' => 'export@orienttomato.example',
                'payment_terms_days' => 60, 'currency' => 'USD', 'match_mode' => MatchMode::ThreeWay,
                'default_line_type' => LineType::Stock, 'is_preferred' => false,
                'notes' => 'Import supplier: landed cost applies.',
            ],
        ];
    }

    private function demoUsers(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }

        $users = [
            'j.reyes@example.com' => ['J. Reyes', 'buyer'],
            'm.santos@example.com' => ['M. Santos', 'department_head'],
            'r.cruz@example.com' => ['R. Cruz', 'ops_head'],
            'l.tan@example.com' => ['L. Tan', 'finance'],
            'a.lim@example.com' => ['A. Lim', 'accountant'],
        ];

        foreach ($users as $email => [$name, $roleKey]) {
            User::query()->firstOrCreate(['email' => $email], [
                'name' => $name,
                'role_id' => Role::forKey($roleKey)->id,
                'password' => 'strongpassword',
            ]);
        }
    }
}
