<?php

namespace App\Http\Controllers\HumanResources;

use App\Http\Controllers\Controller;
use App\Http\Requests\HumanResources\SaveEmploymentClassificationRequest;
use App\Models\Company;
use App\Models\EmploymentClassification;
use App\Support\ActivityLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class EmploymentClassificationController extends Controller
{
    public function index(): Response
    {
        $classifications = EmploymentClassification::query()->where('company_id', Company::current()->id)
            ->orderBy('code')->paginate(20, ['id', 'code', 'name', 'is_active']);

        return Inertia::render('hr/employment-classifications', ['classifications' => $classifications]);
    }

    public function store(SaveEmploymentClassificationRequest $request): RedirectResponse
    {
        return $this->save($request, null);
    }

    public function update(SaveEmploymentClassificationRequest $request, EmploymentClassification $classification): RedirectResponse
    {
        return $this->save($request, $classification);
    }

    private function save(SaveEmploymentClassificationRequest $request, ?EmploymentClassification $classification): RedirectResponse
    {
        $company = Company::current();
        $attributes = $request->validated();

        try {
            DB::transaction(function () use ($company, $attributes, $classification): void {
                $record = $classification === null
                    ? new EmploymentClassification
                    : EmploymentClassification::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($classification->id);
                $record->company_id = $company->id;
                $record->fill($attributes);

                if ($record->isDirty()) {
                    $event = $record->exists ? 'updated' : 'created';
                    $record->save();
                    ActivityLogger::record("hr.classification.{$event}", $record, 'Employment classification saved.');
                }
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            if ($classification !== null) {
                throw $exception;
            }

            throw ValidationException::withMessages(['code' => 'Another employment classification already uses this code.']);
        }

        Inertia::flash('message', 'Employment classification saved.');

        return back(fallback: route('hr.employment-classifications.index'));
    }
}
