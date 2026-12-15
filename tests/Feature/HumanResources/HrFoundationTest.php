<?php

namespace Tests\Feature\HumanResources;

use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use App\Support\ActivityLogger;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class HrFoundationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_hr_home_uses_the_authorized_overview_and_removes_setup(): void
    {
        $this->withoutVite();
        $company = Company::current();
        $this->actingAs(User::factory()->withRole('hr_officer')->create());

        $this->get(route('home'))->assertRedirectToRoute('hr.overview');
        $this->get(route('hr.overview'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('hr/overview')->where('companyName', $company->name));
        $this->assertFalse(Route::has('hr.setup'));
        $this->get('/hr/setup')->assertNotFound();

        $this->actingAs(User::factory()->withRole('payroll_officer')->create());
        $this->get(route('home'))->assertRedirectToRoute('activity.index', ['module' => 'payroll']);
        $this->get(route('hr.overview'))->assertForbidden();
    }

    /** @return array<string, array{string, list<string>, list<string>}> */
    public static function auditors(): array
    {
        return [
            'HR' => ['hr_officer', ['hr'], ['hr']],
            'payroll' => ['payroll_officer', ['payroll'], ['payroll']],
            'inventory' => ['accountant', ['inventory'], ['inventory', 'role', 'user']],
            'combined' => ['admin', ['payroll', 'hr', 'inventory'], ['hr', 'inventory', 'payroll', 'role', 'user']],
        ];
    }

    /** @param list<string> $events @param list<string> $modules */
    #[DataProvider('auditors')]
    public function test_audit_grants_scope_results_options_search_and_downloads(string $role, array $events, array $modules): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->withRole($role)->create());
        foreach (['inventory', 'hr', 'payroll'] as $module) {
            ActivityLogger::record($module.'.updated', null, 'Updated record');
        }
        DB::table('activity_log')->insert([
            'event' => 'hr.foreign', 'description' => 'Foreign event', 'company_id' => Company::create(['name' => 'Other company'])->id,
        ]);

        $this->get(route('activity.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('entries.total', count($events))
            ->where('entries.data', fn ($data): bool => collect($data)->pluck('module')->all() === $events)
            ->where('modules', fn ($data): bool => collect($data)->pluck('value')->sort()->values()->all() === $modules));

        foreach (['inventory', 'hr', 'payroll'] as $module) {
            $visible = in_array($module, $events, true);
            foreach ([['module' => $module], ['search' => $module.'.updated']] as $filter) {
                $this->get(route('activity.index', $filter))->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('entries.total', $visible ? 1 : 0));
                $csv = $this->get(route('activity.export', $filter))->assertOk()->streamedContent();
                $this->assertCount($visible ? 2 : 1, explode("\n", trim($csv)));
                if ($visible) {
                    $this->assertStringContainsString($module.'.updated', $csv);
                }
            }
        }
    }

    public function test_namespaced_payroll_events_require_the_payroll_ability_and_are_masked(): void
    {
        $this->withoutVite();
        DB::table('activity_log')->insert([
            'event' => 'hr.payroll.payment.updated',
            'description' => 'Private payroll information',
            'properties' => json_encode(['salary' => 99999], JSON_THROW_ON_ERROR),
            'company_id' => Company::current()->id,
        ]);

        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $this->get(route('activity.index', ['module' => 'payroll']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('entries.total', 0));

        $this->actingAs(User::factory()->withRole('payroll_officer')->create());
        $this->get(route('activity.index', ['module' => 'hr']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('entries.total', 0));
        $this->get(route('activity.index', ['module' => 'payroll']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('entries.total', 1)
                ->where('entries.data.0.module', 'payroll')->where('entries.data.0.changes', [])
                ->where('entries.data.0.description', 'Hr Payroll Payment Updated'));
    }

    public function test_private_payloads_are_masked_on_write_and_legacy_entries_are_masked_on_read(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->admin()->create());
        $subject = User::factory()->create(['name' => 'Confidential subject']);
        $properties = ['after' => ['salary' => 78910, 'identifiers' => ['tin' => 'secret-id'], 'bank_account' => 'secret-bank', 'document_content' => 'secret-file']];
        foreach (['hr.record.updated', 'payroll.record.updated', 'supplier.updated'] as $event) {
            $entry = ActivityLogger::record($event, $subject, 'Private contents', $properties);
            $this->assertDatabaseHas('activity_log', ['id' => $entry->id, 'properties' => null]);
            $this->assertDatabaseMissing('activity_log', ['id' => $entry->id, 'description' => 'Private contents']);
        }

        DB::table('activity_log')->insert([
            'event' => 'hr.record.imported', 'description' => 'Private contents', 'properties' => json_encode($properties, JSON_THROW_ON_ERROR),
            'subject_type' => $subject->getMorphClass(), 'subject_id' => $subject->id, 'company_id' => Company::current()->id,
        ]);
        $this->get(route('activity.index', ['search' => 'Private contents']))->assertInertia(fn (AssertableInertia $page) => $page->where('entries.total', 0));
        $this->get(route('activity.index', ['search' => 'hr.record.imported']))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('entries.data.0.description', 'Hr Record Imported')
            ->where('entries.data.0.subject', null)->where('entries.data.0.changes', []));
        $csv = $this->get(route('activity.export', ['module' => 'hr']))->assertOk()->streamedContent();
        foreach (['Private contents', '78910', 'secret-id', 'secret-bank', 'secret-file', $subject->name] as $private) {
            $this->assertStringNotContainsString($private, $csv);
        }
    }

    public function test_a_private_event_cannot_be_logged_against_a_foreign_department(): void
    {
        $department = Department::factory()->create(['company_id' => Company::create(['name' => 'Other company'])->id]);

        $this->expectException(NotFoundHttpException::class);
        ActivityLogger::record('hr.department.updated', $department, 'Department updated');
    }
}
