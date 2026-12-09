<?php

namespace App\Http\Controllers\HumanResources;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\EmploymentClassification;
use Inertia\Inertia;
use Inertia\Response;

class OverviewController extends Controller
{
    public function __invoke(): Response
    {
        $company = Company::current();

        return Inertia::render('hr/overview', [
            'companyName' => $company->name,
            'hasActiveEmploymentClassification' => EmploymentClassification::query()->where('company_id', $company->id)
                ->where('is_active', true)->exists(),
        ]);
    }
}
