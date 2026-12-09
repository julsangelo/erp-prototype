<?php

namespace App\Http\Controllers\HumanResources;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Department;
use App\Models\Worksite;
use App\Purchasing\Enums\RecordStatus;
use Inertia\Inertia;
use Inertia\Response;

class SetupController extends Controller
{
    public function __invoke(): Response
    {
        $company = Company::current();

        return Inertia::render('hr/setup', [
            'companyName' => $company->name,
            'defaults' => ['country' => 'Philippines', 'currency' => 'PHP', 'timezone' => 'Asia/Manila'],
            'activeWorksites' => Worksite::query()->where('company_id', $company->id)->active()->count(),
            'activeDepartments' => Department::query()->where('company_id', $company->id)->where('status', RecordStatus::Active)->count(),
        ]);
    }
}
