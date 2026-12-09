<?php

namespace App\Support;

use App\Models\Company;
use App\Models\EmploymentClassification;
use Illuminate\Validation\ValidationException;

class EmploymentClassificationAssignment
{
    public function requireActive(?int $classificationId): EmploymentClassification
    {
        $classification = $classificationId === null ? null : EmploymentClassification::query()->find($classificationId);
        abort_if($classification !== null && $classification->company_id !== Company::current()->id, 404);

        if ($classification === null || ! $classification->is_active) {
            throw ValidationException::withMessages(['employment_classification_id' => 'Select an active employment classification.']);
        }

        return $classification;
    }
}
