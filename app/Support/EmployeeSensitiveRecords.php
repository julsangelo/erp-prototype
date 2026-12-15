<?php

namespace App\Support;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeSensitiveRecord;
use Illuminate\Support\Facades\DB;

class EmployeeSensitiveRecords
{
    public const string PRIVATE_DETAILS = 'private_details';

    public const string PAYROLL_DETAILS = 'payroll_details';

    public const array FIELDS = [
        self::PRIVATE_DETAILS => [
            'home_address' => 'Home address',
            'emergency_contact_name' => 'Emergency contact name',
            'emergency_contact_relationship' => 'Emergency contact relationship',
            'emergency_contact_phone' => 'Emergency contact phone',
        ],
        self::PAYROLL_DETAILS => [
            'tin' => 'Tax identification number (TIN)',
            'sss' => 'SSS number',
            'philhealth' => 'PhilHealth number',
            'pag_ibig' => 'Pag-IBIG number',
            'bank_name' => 'Bank name',
            'bank_account_name' => 'Bank account holder',
            'bank_account_number' => 'Bank account number',
        ],
    ];

    /** @return array<string, string|null> */
    public function details(Employee $employee, string $section): array
    {
        $record = EmployeeSensitiveRecord::query()->where('employee_id', $employee->id)->first([$section]);
        $fields = array_fill_keys(array_keys(self::FIELDS[$section]), null);

        return array_replace($fields, array_intersect_key($record?->getAttribute($section) ?? [], $fields));
    }

    /** @return array<string, string|null> */
    public function summary(Employee $employee, string $section): array
    {
        $details = $this->details($employee, $section);
        foreach ($details as $field => $value) {
            if ($value === null) {
                continue;
            }

            $details[$field] = in_array($field, ['tin', 'sss', 'philhealth', 'pag_ibig', 'bank_account_number'], true)
                && mb_strlen($value) > 4
                ? '•••• '.mb_substr($value, -4)
                : 'On file';
        }

        return $details;
    }

    /** @param array<string, string|null> $changes */
    public function save(Employee $employee, string $section, #[\SensitiveParameter] array $changes): void
    {
        DB::transaction(function () use ($employee, $section, $changes): void {
            Employee::query()->forCompany(Company::current())->whereKey($employee->id)->lockForUpdate()->firstOrFail();
            $record = EmployeeSensitiveRecord::query()->firstOrNew(['employee_id' => $employee->id]);
            $current = $record->getAttribute($section) ?? [];
            $updated = array_filter(array_replace($current, $changes), fn (?string $value): bool => $value !== null);

            if ($current !== $updated) {
                $record->setAttribute($section, $updated)->save();
                [$event, $description] = $section === self::PRIVATE_DETAILS
                    ? ['hr.employee.private_updated', 'Private employee details updated.']
                    : ['payroll.employee.details_updated', 'Payroll employee details updated.'];
                ActivityLogger::record($event, $employee, $description);
            }
        });
    }
}
