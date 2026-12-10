<?php

namespace Tests\Feature\HumanResources;

use App\Models\ActivityLog;
use App\Models\ApprovalStep;
use App\Models\Company;
use App\Models\Employee;
use App\Models\HolidayCalendarEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayrollGroup;
use App\Models\PayrollPeriod;
use App\Models\User;
use App\Purchasing\Enums\ApprovalStepStatus;
use App\Support\LeaveBalance;
use App\Support\LeaveRequests;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LeaveRequestFixtures;
use Tests\TestCase;

class LeaveRequestTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string Monday = '2027-01-11';

    private const string Tuesday = '2027-01-12';

    private User $requester;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2027-01-04 12:00:00', 'Asia/Manila'));
        $this->requester = User::factory()->withRole('hr_officer')->create();
        $this->manager = User::factory()->withRole('department_head')->create();
    }

    public function test_happy_lifecycle_reserves_and_consumes_once_under_duplicate_actions(): void
    {
        $fixture = $this->paidDraft(4);
        HolidayCalendarEntry::factory()->create(['date' => self::Tuesday]);
        $this->actingAs($this->requester)->post(route('hr.leave-requests.store'), [
            'employee_id' => $fixture->employee_id,
            ...$this->details($fixture, self::Monday, self::Tuesday),
            'half_days' => [['date' => self::Monday, 'portion' => 'second']],
        ])->assertSessionHasNoErrors();
        $leave = LeaveRequest::query()->latest('id')->firstOrFail();

        $this->submit($leave);
        $this->post(route('hr.leave-requests.submit', $leave), ['revision' => 1])->assertSessionHasErrors('status');
        $this->assertSame([4, 0, 1], $this->totals($leave));
        $this->assertSame(1, app(LeaveRequests::class)->steps($leave)->count());
        $step = $this->step($leave);

        $this->actingAs($this->manager)->get(route('hr.leave-requests.index', ['tab' => 'assigned']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('tab', 'assigned')
                ->has('requests.data', 1)->where('requests.data.0.id', $leave->id));
        $this->actingAs($this->manager)->get(route('hr.leave-requests.show', $leave))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('hr/leave-requests/show')
                ->where('leave.duration_units', 1)->where('reviewStep', $step->id)
                ->where('assignment.name', $this->manager->name)->has('history', 2));
        $this->approve($leave, $step);
        $this->post(route('hr.leave-requests.approve', $leave), ['revision' => 1, 'step' => $step->id])->assertSessionHasErrors('status');

        $this->assertSame(LeaveRequest::Approved, $leave->refresh()->status);
        $this->assertSame([4, 1, 0], $this->totals($leave));
        $this->assertSame($this->manager->id, $step->refresh()->approver_id);
        $this->assertDatabaseCount('leave_balance_entries', 3);
    }

    public function test_overlapping_halves_and_insufficient_remaining_balance_are_rejected(): void
    {
        $first = $this->paidDraft(2);
        $first->update(['half_days' => [['date' => self::Monday, 'portion' => 'first']]]);
        $this->submit($first);
        $opposite = $this->sameEmployeeDraft($first, self::Monday);
        $opposite->update(['half_days' => [['date' => self::Monday, 'portion' => 'second']]]);
        $this->submit($opposite);

        $overlap = $this->sameEmployeeDraft($first, self::Monday);
        $this->post(route('hr.leave-requests.submit', $overlap), ['revision' => 1])->assertSessionHasErrors('starts_on');
        $insufficient = $this->sameEmployeeDraft($first, self::Tuesday);
        $this->post(route('hr.leave-requests.submit', $insufficient), ['revision' => 1])->assertSessionHasErrors('days');

        $this->assertSame(LeaveRequest::Draft, $insufficient->refresh()->status);
        $this->assertSame(0, app(LeaveRequests::class)->steps($insufficient)->count());
        $this->assertSame([2, 0, 2], $this->totals($first));
    }

    public function test_half_day_on_a_holiday_cannot_be_submitted(): void
    {
        $leave = $this->paidDraft(4);
        HolidayCalendarEntry::factory()->create(['date' => self::Tuesday]);
        $leave->update([
            'ends_on' => self::Tuesday,
            'half_days' => [['date' => self::Tuesday, 'portion' => 'first']],
        ]);

        $this->actingAs($this->requester)->post(route('hr.leave-requests.submit', $leave), ['revision' => 1])->assertSessionHasErrors('half_days');
        $this->assertSame([4, 0, 0], $this->totals($leave));
    }

    /** @return array<string, array{bool, string}> */
    public static function inactiveSetup(): array
    {
        return [
            'employee' => [true, 'employee_id'],
            'leave type' => [false, 'leave_type_id'],
        ];
    }

    #[DataProvider('inactiveSetup')]
    public function test_submission_requires_an_active_employee_and_type(bool $inactiveEmployee, string $field): void
    {
        $leave = LeaveRequestFixtures::draft($this->requester, $this->manager);
        if ($inactiveEmployee) {
            $leave->employee->forceFill(['status' => Employee::INACTIVE])->save();
        } else {
            $leave->leaveType->update(['is_active' => false]);
        }

        $this->actingAs($this->requester)->post(route('hr.leave-requests.submit', $leave), ['revision' => 1])->assertSessionHasErrors($field);
        $this->assertDatabaseCount('approval_steps', 0);
        $this->assertDatabaseCount('leave_balance_entries', 0);
    }

    public function test_unrelated_approvers_cannot_see_or_decide_the_request_and_admin_cannot_self_approve(): void
    {
        $this->requester = User::factory()->admin()->create();
        $leave = LeaveRequestFixtures::draft($this->requester, $this->manager);
        $this->submit($leave);
        $step = $this->step($leave);
        $unrelated = User::factory()->withRole('department_head')->create();

        $this->actingAs($unrelated)->get(route('hr.leave-requests.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('requests.data', 0)->has('employees', 0));
        $this->get(route('hr.leave-requests.show', $leave))->assertNotFound();
        $this->post(route('hr.leave-requests.approve', $leave), ['revision' => 1, 'step' => $step->id])->assertNotFound();

        $this->actingAs($this->requester)->post(route('hr.leave-requests.approve', $leave), ['revision' => 1, 'step' => $step->id])
            ->assertForbidden();
        $this->post(route('purchasing.approvals.approve', $step))->assertNotFound();

        $subject = User::factory()->admin()->create();
        $leave->employee->update(['user_id' => $subject->id]);
        $step->forceFill(['assigned_user_id' => $subject->id])->save();
        $this->actingAs($subject)->post(route('hr.leave-requests.approve', $leave), ['revision' => 1, 'step' => $step->id])->assertForbidden();
        $this->assertSame(ApprovalStepStatus::Waiting, $step->refresh()->status);
    }

    public function test_submission_reports_missing_or_conflicted_approval_setup(): void
    {
        $admin = User::factory()->admin()->create();
        $selfAssigned = LeaveRequestFixtures::draft($admin, $admin);
        $this->actingAs($admin)->post(route('hr.leave-requests.submit', $selfAssigned), ['revision' => 1])->assertSessionHasErrors('approval');
        $noManager = LeaveRequest::factory()->for(Employee::factory()->active())->create(['requested_by' => $admin->id]);
        $this->post(route('hr.leave-requests.submit', $noManager), ['revision' => 1])->assertSessionHasErrors('approval');

        $this->assertDatabaseCount('approval_steps', 0);
        $this->assertDatabaseCount('leave_balance_entries', 0);
    }

    public function test_revision_withdraws_the_old_step_and_requires_a_fresh_review(): void
    {
        $leave = $this->paidDraft(2);
        $this->submit($leave);
        $original = $this->step($leave);

        $this->patch(route('hr.leave-requests.update', $leave), [
            ...$this->details($leave, self::Tuesday, self::Tuesday), 'revision' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertSame(ApprovalStepStatus::Skipped, $original->refresh()->status);
        $this->assertSame([2, 0, 0], $this->totals($leave));
        $this->submit($leave, 2);

        $this->actingAs($this->manager)->post(route('hr.leave-requests.approve', $leave), ['revision' => 1, 'step' => $original->id])
            ->assertSessionHasErrors('revision');
        $this->post(route('hr.leave-requests.approve', $leave), ['revision' => 2, 'step' => $original->id])->assertSessionHasErrors('revision');
        $this->assertSame([2, 0, 2], $this->totals($leave));
        $this->approve($leave, $this->step($leave, 2), 2);
        $this->assertSame(self::Monday, $leave->refresh()->history[0]['starts_on']);
        $this->assertSame(LeaveRequest::Approved, $leave->status);
    }

    public function test_a_new_manager_cannot_inherit_an_old_approval_step(): void
    {
        $leave = LeaveRequestFixtures::draft($this->requester, $this->manager);
        $this->submit($leave);
        $oldStep = $this->step($leave);
        $replacement = User::factory()->withRole('department_head')->create();
        $manager = Employee::factory()->active()->create(['user_id' => $replacement->id]);
        $leave->employee->employmentAssignments()->update(['manager_id' => $manager->id]);

        foreach ([$this->manager, $replacement] as $reviewer) {
            $this->actingAs($reviewer)->post(route('hr.leave-requests.approve', $leave), ['revision' => 1, 'step' => $oldStep->id])
                ->assertNotFound();
        }
        $this->assertSame(ApprovalStepStatus::Waiting, $oldStep->refresh()->status);

        $this->actingAs($this->requester)->patch(route('hr.leave-requests.update', $leave), [
            ...$this->details($leave, self::Monday, self::Monday), 'revision' => 1,
        ])->assertSessionHasNoErrors();
        $this->submit($leave, 2);
        $this->assertSame($replacement->id, $this->step($leave, 2)->assigned_user_id);
    }

    public function test_rejection_requires_a_reason_and_releases_the_reservation(): void
    {
        $leave = $this->paidDraft(2);
        $this->submit($leave);
        $step = $this->step($leave);
        $url = route('hr.leave-requests.reject', $leave);
        $this->actingAs($this->manager)->post($url, ['revision' => 1, 'step' => $step->id, 'reason' => '  '])->assertSessionHasErrors('reason');
        $this->assertSame([2, 0, 2], $this->totals($leave));
        $reason = 'Coverage is unavailable.';
        $this->post($url, ['revision' => 1, 'step' => $step->id, 'reason' => $reason])->assertSessionHasNoErrors();
        $this->post($url, ['revision' => 1, 'step' => $step->id, 'reason' => $reason])->assertSessionHasErrors('status');

        $this->assertSame(LeaveRequest::Rejected, $leave->refresh()->status);
        $this->assertSame($reason, $step->refresh()->comment);
        $this->assertSame([2, 0, 0], $this->totals($leave));
        $this->assertDatabaseCount('leave_balance_entries', 3);
        $this->assertDatabaseHas(ActivityLog::class, [
            'event' => 'hr.leave.request.rejected', 'company_id' => $leave->company_id, 'user_id' => $this->manager->id,
            'properties' => null, 'subject_id' => null,
        ]);
    }

    public function test_cancellation_releases_submitted_leave_and_approved_leave_requires_recorded_reversal(): void
    {
        $pending = $this->paidDraft(2);
        $this->submit($pending);
        $this->post(route('hr.leave-requests.cancel', $pending), ['revision' => 1])->assertSessionHasNoErrors();
        $this->assertSame(ApprovalStepStatus::Skipped, $this->step($pending)->status);
        $this->assertSame([2, 0, 0], $this->totals($pending));

        $approved = $this->sameEmployeeDraft($pending, self::Monday);
        $this->submit($approved);
        $this->approve($approved, $this->step($approved));
        $this->post(route('hr.leave-requests.reverse', $approved), ['revision' => 1, 'reason' => 'Change of plans.'])->assertForbidden();
        $this->actingAs($this->requester)->post(route('hr.leave-requests.cancel', $approved), ['revision' => 1])->assertSessionHasErrors('status');
        $url = route('hr.leave-requests.reverse', $approved);
        $this->post($url, ['revision' => 1])->assertSessionHasErrors('reason');
        $this->assertSame([2, 2, 0], $this->totals($approved));
        $this->post($url, ['revision' => 1, 'reason' => 'Change of plans.'])->assertSessionHasNoErrors();
        $this->post($url, ['revision' => 1, 'reason' => 'Change of plans.'])->assertSessionHasErrors('status');

        $this->assertSame(LeaveRequest::Cancelled, $approved->refresh()->status);
        $this->assertSame('Change of plans.', $approved->history[2]['reason']);
        $this->assertSame([2, 0, 0], $this->totals($approved));
    }

    public function test_locked_cutoff_blocks_submission_review_and_approved_reversal(): void
    {
        $approved = $this->paidDraft(6);
        $this->submit($approved);
        $this->approve($approved, $this->step($approved));
        $submitted = $this->sameEmployeeDraft($approved, self::Tuesday);
        $this->submit($submitted);
        $step = $this->step($submitted);

        $period = PayrollPeriod::factory()->create([
            'payroll_group_id' => $approved->employee->payroll_group_id,
            'cutoff_start' => '2027-01-01', 'cutoff_end' => '2027-01-15', 'pay_date' => '2027-01-20',
        ]);
        $this->actingAs(User::factory()->withRole('payroll_officer')->create())
            ->post(route('hr.payroll-groups.periods.lock', [$period->payroll_group_id, $period]))->assertSessionHasNoErrors();

        $this->actingAs($this->manager)->post(route('hr.leave-requests.approve', $submitted), ['revision' => 1, 'step' => $step->id])
            ->assertSessionHasErrors('payroll');
        $this->assertSame(ApprovalStepStatus::Waiting, $step->refresh()->status);
        $this->actingAs($this->requester)->post(route('hr.leave-requests.reverse', $approved), ['revision' => 1, 'reason' => 'Correction'])
            ->assertSessionHasErrors('payroll');
        $draft = $this->sameEmployeeDraft($approved, '2027-01-13');
        $this->post(route('hr.leave-requests.submit', $draft), ['revision' => 1])->assertSessionHasErrors('payroll');
        $newGroup = PayrollGroup::factory()->create();
        $approved->employee->employmentAssignments()->update(['payroll_group_id' => $newGroup->id]);
        $this->post(route('hr.leave-requests.reverse', $approved), ['revision' => 1, 'reason' => 'Correction after transfer'])
            ->assertSessionHasErrors('payroll');

        $this->assertSame(LeaveRequest::Approved, $approved->refresh()->status);
        $this->assertSame(LeaveRequest::Submitted, $submitted->refresh()->status);
        $this->assertSame([6, 2, 2], $this->totals($approved));
    }

    public function test_hr_can_cancel_a_pending_request_after_the_requester_account_is_deleted(): void
    {
        $leave = $this->paidDraft(2);
        $this->submit($leave);
        $requesterId = $this->requester->id;
        $this->requester->delete();
        $this->assertNull($leave->refresh()->requested_by);
        $this->assertSame($requesterId, $leave->history[0]['actor_id']);

        $this->actingAs(User::factory()->withRole('hr_officer')->create())
            ->post(route('hr.leave-requests.cancel', $leave), ['revision' => 1])->assertSessionHasNoErrors();

        $this->assertSame(LeaveRequest::Cancelled, $leave->refresh()->status);
        $this->assertSame([2, 0, 0], $this->totals($leave));
    }

    public function test_foreign_company_identifiers_are_not_found(): void
    {
        $foreign = Company::create(['name' => 'Other company']);
        $leave = LeaveRequest::factory()->create(['company_id' => $foreign->id, 'requested_by' => $this->requester->id]);
        $this->actingAs($this->requester)->get(route('hr.leave-requests.show', $leave))->assertNotFound();
        $this->post(route('hr.leave-requests.submit', $leave))->assertNotFound();
        $this->post(route('hr.leave-requests.store'), [
            'employee_id' => $leave->employee_id,
            ...$this->details($leave, self::Monday, self::Monday),
        ])->assertNotFound();
    }

    private function paidDraft(int $units): LeaveRequest
    {
        $leave = LeaveRequestFixtures::draft($this->requester, $this->manager, LeaveType::factory()->create());
        app(LeaveBalance::class)->recordManual($leave->employee, $leave->leaveType, 'opening', $units, '2027-01-01', 'Opening balance', 'opening', $this->requester->id);

        return $leave;
    }

    private function sameEmployeeDraft(LeaveRequest $leave, string $date): LeaveRequest
    {
        return LeaveRequest::factory()->for($leave->employee)->for($leave->leaveType)->create([
            'requested_by' => $this->requester->id, 'starts_on' => $date, 'ends_on' => $date,
        ]);
    }

    /** @return array{leave_type_id: int, starts_on: string, ends_on: string, half_days: list<never>} */
    private function details(LeaveRequest $leave, string $starts, string $ends): array
    {
        return ['leave_type_id' => $leave->leave_type_id, 'starts_on' => $starts, 'ends_on' => $ends, 'half_days' => []];
    }

    private function step(LeaveRequest $leave, int $revision = 1): ApprovalStep
    {
        return app(LeaveRequests::class)->steps($leave)->where('revision', $revision)->sole();
    }

    private function submit(LeaveRequest $leave, int $revision = 1): void
    {
        $this->actingAs($this->requester)->post(route('hr.leave-requests.submit', $leave), ['revision' => $revision])
            ->assertRedirectToRoute('hr.leave-requests.show', $leave)->assertSessionHasNoErrors();
    }

    private function approve(LeaveRequest $leave, ApprovalStep $step, int $revision = 1): void
    {
        $this->actingAs($this->manager)->post(route('hr.leave-requests.approve', $leave), ['revision' => $revision, 'step' => $step->id])
            ->assertRedirectToRoute('hr.leave-requests.show', $leave)->assertSessionHasNoErrors();
    }

    /** @return array{int, int, int} */
    private function totals(LeaveRequest $leave): array
    {
        $bank = app(LeaveBalance::class)->totals($leave->employee)->firstWhere('leave_type_id', $leave->leave_type_id);
        $this->assertNotNull($bank);

        return [$bank->credit_units, $bank->consumed_units, $bank->reserved_units];
    }
}
