<?php

namespace Tests\Feature\HumanResources;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\EmployeeSensitiveRecord;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EmployeeSensitiveRecordsTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_general_employee_view_excludes_sensitive_pages_and_props(): void
    {
        $employee = Employee::factory()->create();
        $this->actingAs(User::factory()->admin()->create());
        $this->patch(route('hr.employees.private.update', $employee), ['home_address' => 'Private address marker'])->assertSessionHasNoErrors();
        $this->patch(route('hr.employees.payroll-details.update', $employee), ['tin' => '001234567'])->assertSessionHasNoErrors();
        $this->actingAs($this->userWith(['hr.employees.view']));

        $this->get(route('hr.employees.show', $employee))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('hr/employee-profile')->missing('summary')->missing('documents')
                ->missing('record.private_details')->missing('record.payroll_details'))
            ->assertDontSee('Private address marker')->assertDontSee('001234567');
        $this->get(route('hr.employees.index'))->assertOk()
            ->assertDontSee('Private address marker')->assertDontSee('001234567');

        foreach (['private', 'payroll-details'] as $section) {
            $this->get(route("hr.employees.{$section}.show", $employee))->assertForbidden();
            $this->getJson(route("hr.employees.{$section}.reveal", $employee))->assertForbidden();
            $this->patch(route("hr.employees.{$section}.update", $employee))->assertForbidden();
        }
    }

    public function test_hr_and_payroll_roles_see_only_their_own_section_and_explicitly_reveal_full_values(): void
    {
        $employee = Employee::factory()->create();
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $this->patch(route('hr.employees.private.update', $employee), [
            'home_address' => 'Private address marker',
            'emergency_contact_phone' => '09170000123',
            'tin' => 'forged TIN',
        ])->assertRedirectToRoute('hr.employees.private.show', $employee)->assertSessionHasNoErrors();
        EmployeeDocument::factory()->create(['employee_id' => $employee->id, 'category' => 'medical']);

        $this->get(route('hr.employees.private.show', $employee))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('hr/employee-sensitive-record')->where('summary.home_address', 'On file')
                ->missing('summary.tin')->where('documents.0.category', 'medical'))
            ->assertDontSee('Private address marker')->assertDontSee('09170000123');
        $response = $this->getJson(route('hr.employees.private.reveal', $employee))->assertOk()
            ->assertJsonPath('home_address', 'Private address marker')
            ->assertJsonPath('emergency_contact_phone', '09170000123')->assertJsonMissingPath('tin');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->getJson(route('hr.employees.payroll-details.reveal', $employee))->assertForbidden();
        $this->patch(route('hr.employees.payroll-details.update', $employee), ['tin' => '001234567'])->assertForbidden();

        $this->actingAs(User::factory()->withRole('payroll_officer')->create());
        $this->patch(route('hr.employees.payroll-details.update', $employee), [
            'tin' => '001234567',
            'bank_account_number' => '00023456',
            'home_address' => 'Forged address',
        ])->assertRedirectToRoute('hr.employees.payroll-details.show', $employee)->assertSessionHasNoErrors();

        $this->get(route('hr.employees.payroll-details.show', $employee))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('summary.tin', '•••• 4567')->where('summary.bank_account_number', '•••• 3456')
                ->missing('summary.home_address')->missing('documents')->missing('categories'))
            ->assertDontSee('001234567')->assertDontSee('00023456')->assertDontSee('Private address marker');
        $this->getJson(route('hr.employees.payroll-details.reveal', $employee))->assertOk()
            ->assertJsonPath('tin', '001234567')
            ->assertJsonPath('bank_account_number', '00023456')->assertJsonMissingPath('home_address');
        $this->get(route('hr.employees.private.show', $employee))->assertForbidden();
        $this->getJson(route('hr.employees.private.reveal', $employee))->assertForbidden();
        $this->patch(route('hr.employees.private.update', $employee))->assertForbidden();
    }

    public function test_manage_only_can_update_without_reading_and_view_only_cannot_update(): void
    {
        $employee = Employee::factory()->create();
        $this->actingAs($this->userWith(['hr.employees.private.manage']));
        $this->patch(route('hr.employees.private.update', $employee), ['home_address' => 'Restricted address'])
            ->assertRedirectToRoute('hr.employees.private.show', $employee)->assertSessionHasNoErrors();

        $this->get(route('hr.employees.private.show', $employee))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('summary')->missing('documents'))
            ->assertDontSee('Restricted address');
        $this->getJson(route('hr.employees.private.reveal', $employee))->assertForbidden();

        $this->actingAs($this->userWith(['hr.employees.private.view']));
        $this->getJson(route('hr.employees.private.reveal', $employee))->assertJsonPath('home_address', 'Restricted address');
        $this->patch(route('hr.employees.private.update', $employee), ['home_address' => 'Denied'])->assertForbidden();
    }

    public function test_values_are_encrypted_hidden_and_updated_without_overwriting_other_fields(): void
    {
        $employee = Employee::factory()->create();
        $this->actingAs(User::factory()->admin()->create());
        $this->patch(route('hr.employees.private.update', $employee), ['home_address' => 'Private address marker'])
            ->assertSessionHasNoErrors();
        $this->patch(route('hr.employees.payroll-details.update', $employee), [
            'tin' => '001234567',
            'sss' => '00123456',
            'philhealth' => '001234567890',
            'pag_ibig' => '000765432109',
            'bank_name' => 'Bank record marker',
            'bank_account_name' => 'Account holder marker',
            'bank_account_number' => '00043210',
        ])->assertSessionHasNoErrors();
        $this->patch(route('hr.employees.payroll-details.update', $employee), ['tin' => '000123456', 'sss' => null])
            ->assertSessionHasNoErrors();

        $record = EmployeeSensitiveRecord::query()->where('employee_id', $employee->id)->sole();
        $private = $record->getRawOriginal('private_details');
        $payroll = $record->getRawOriginal('payroll_details');
        $this->assertStringNotContainsString('Private address marker', $private);
        $this->assertStringNotContainsString('000123456', $payroll);
        $this->assertStringNotContainsString('Bank record marker', $payroll);
        $this->assertSame(['home_address' => 'Private address marker'], json_decode(Crypt::decryptString($private), true));
        $this->assertSame([
            'tin' => '000123456',
            'philhealth' => '001234567890',
            'pag_ibig' => '000765432109',
            'bank_name' => 'Bank record marker',
            'bank_account_name' => 'Account holder marker',
            'bank_account_number' => '00043210',
        ], json_decode(Crypt::decryptString($payroll), true));
        $this->assertArrayNotHasKey('private_details', $record->toArray());
        $this->assertArrayNotHasKey('payroll_details', $record->toArray());
    }

    public function test_invalid_requests_do_not_flash_details_or_show_them_on_debug_pages(): void
    {
        config(['app.debug' => true]);
        $employee = Employee::factory()->create();
        $this->actingAs(User::factory()->admin()->create());

        $this->from(route('hr.employees.payroll-details.show', $employee))
            ->patch(route('hr.employees.payroll-details.update', $employee), [
                'tin' => 12345,
                'bank_account_number' => '0001234556',
                'ignored' => 'private marker',
            ])->assertSessionHasErrors('tin')->assertSessionMissing('_old_input');

        $this->actingAs($this->userWith(['hr.employees.view']));
        $this->patch(route('hr.employees.payroll-details.update', $employee), ['tin' => '000123456789'])
            ->assertForbidden()->assertDontSee('000123456789');
        $this->assertDatabaseMissing('employee_sensitive_records', ['employee_id' => $employee->id]);
    }

    public function test_sensitive_record_audits_contain_no_values_or_changes_in_activity_csv(): void
    {
        $employee = Employee::factory()->create(['legal_name' => 'Restricted Employee Marker']);
        $this->actingAs(User::factory()->admin()->create());
        $this->patch(route('hr.employees.private.update', $employee), ['home_address' => 'Private address marker'])
            ->assertSessionHasNoErrors();
        $this->patch(route('hr.employees.payroll-details.update', $employee), ['tin' => '000444555'])
            ->assertSessionHasNoErrors();
        $this->getJson(route('hr.employees.payroll-details.reveal', $employee))->assertOk();

        foreach (['hr.employee.private_updated', 'payroll.employee.details_updated', 'payroll.employee.details_revealed'] as $event) {
            $this->assertDatabaseHas('activity_log', [
                'event' => $event,
                'subject_type' => null,
                'subject_id' => null,
                'properties' => null,
            ]);
        }

        $csv = $this->get(route('activity.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString('hr.employee.private_updated', $csv);
        $this->assertStringContainsString('payroll.employee.details_revealed', $csv);
        foreach (['home_address', 'Private address marker', '000444555', 'Restricted Employee Marker'] as $value) {
            $this->assertStringNotContainsString($value, $csv);
        }
    }

    /** @return array<string, array{string}> */
    public static function sections(): array
    {
        return ['private' => ['private'], 'payroll' => ['payroll-details']];
    }

    #[DataProvider('sections')]
    public function test_foreign_employee_sensitive_records_are_not_found(string $section): void
    {
        $employee = Employee::factory()->create(['company_id' => Company::create(['name' => 'Other company'])->id]);
        $this->actingAs(User::factory()->admin()->create());

        $this->get(route("hr.employees.{$section}.show", $employee))->assertNotFound();
        $this->getJson(route("hr.employees.{$section}.reveal", $employee))->assertNotFound();
        $this->patch(route("hr.employees.{$section}.update", $employee))->assertNotFound();
    }

    /** @param list<string> $keys */
    private function userWith(array $keys): User
    {
        $suffix = Role::query()->count();
        $role = Role::create(['key' => 'sensitive_test_'.$suffix, 'name' => 'Sensitive test '.$suffix, 'is_system' => false]);
        $role->permissions()->sync(Permission::query()->whereIn('key', $keys)->pluck('id'));

        return User::factory()->create(['role_id' => $role->id]);
    }
}
