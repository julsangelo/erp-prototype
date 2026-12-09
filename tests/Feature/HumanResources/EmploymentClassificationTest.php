<?php

namespace Tests\Feature\HumanResources;

use App\Models\Company;
use App\Models\EmploymentClassification;
use App\Models\User;
use App\Support\EmploymentClassificationAssignment;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class EmploymentClassificationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_hr_configures_labels_separately_from_pay_basis_and_employee_lifecycle(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->withRole('hr_officer')->create());

        $this->post(route('hr.employment-classifications.store'), [
            'code' => ' prob ', 'name' => 'Probationary', 'is_active' => true,
            'pay_basis' => 'monthly', 'employee_status' => 'draft',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $classification = EmploymentClassification::query()->where('code', 'PROB')->sole();
        $this->assertSame(Company::current()->id, $classification->company_id);

        $this->patch(route('hr.employment-classifications.update', $classification), [
            'name' => 'Regular', 'is_active' => false,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->get(route('hr.employment-classifications.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('hr/employment-classifications')
                ->where('classifications.data.0.code', 'PROB')
                ->where('classifications.data.0.name', 'Regular')
                ->where('classifications.data.0.is_active', false)
                ->missing('classifications.data.0.pay_basis')
                ->missing('classifications.data.0.employee_status'));
        $this->assertDatabaseHas('employment_classifications', ['id' => $classification->id, 'is_active' => false]);
    }

    public function test_classification_codes_are_company_unique_and_foreign_rows_are_hidden(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $other = Company::create(['name' => 'Other company']);
        $foreign = EmploymentClassification::factory()->create(['company_id' => $other->id, 'code' => 'REG']);
        $payload = ['code' => 'REG', 'name' => 'Regular', 'is_active' => true];

        $this->post(route('hr.employment-classifications.store'), $payload)->assertSessionHasNoErrors();
        $this->post(route('hr.employment-classifications.store'), [...$payload, 'code' => ' reg '])->assertSessionHasErrors('code');
        $this->patch(route('hr.employment-classifications.update', $foreign), [])->assertNotFound();

        $this->get(route('hr.employment-classifications.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('classifications.total', 1)
                ->where('classifications.data.0.code', 'REG'));
    }

    public function test_assignments_require_an_active_classification(): void
    {
        $classification = EmploymentClassification::factory()->create(['name' => 'Separated']);
        $inactive = EmploymentClassification::factory()->inactive()->create(['name' => 'Active']);
        $assignment = app(EmploymentClassificationAssignment::class);

        $this->assertTrue($assignment->requireActive($classification->id)->is($classification));
        $this->expectException(ValidationException::class);

        $assignment->requireActive($inactive->id);
    }
}
