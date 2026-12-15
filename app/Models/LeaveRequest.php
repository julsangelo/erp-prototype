<?php

namespace App\Models;

use App\Approvals\AssignedApprovable;
use App\Purchasing\Enums\ApprovalDocumentType;
use App\Support\LeaveRequests;
use Carbon\CarbonImmutable;
use Database\Factories\LeaveRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $company_id
 * @property int $employee_id
 * @property int $leave_type_id
 * @property int|null $requested_by
 * @property string $status
 * @property int $revision
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property list<array{date: string, portion: 'first'|'second'}> $half_days
 * @property array<string, int>|null $working_days
 * @property array<string, int>|null $payroll_groups_by_date
 * @property int|null $duration_units
 * @property list<array{event: string, revision: int, actor_id: int, at: string, reason?: string, starts_on?: string, ends_on?: string, half_days?: list<array{date: string, portion: 'first'|'second'}>, duration_units?: int, leave_type_id?: int, assigned_user_id?: int}> $history
 * @property-read Employee $employee
 * @property-read LeaveType $leaveType
 */
#[Fillable(['leave_type_id', 'starts_on', 'ends_on', 'half_days'])]
class LeaveRequest extends Model implements AssignedApprovable
{
    /** @use HasFactory<LeaveRequestFactory> */
    use HasFactory;

    public const string Draft = 'draft';

    public const string Submitted = 'submitted';

    public const string Approved = 'approved';

    public const string Rejected = 'rejected';

    public const string Cancelled = 'cancelled';

    protected $attributes = [
        'status' => self::Draft,
        'revision' => 1,
        'half_days' => '[]',
        'history' => '[]',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'employee_id' => 'integer',
            'leave_type_id' => 'integer',
            'requested_by' => 'integer',
            'revision' => 'integer',
            'starts_on' => 'immutable_date:Y-m-d',
            'ends_on' => 'immutable_date:Y-m-d',
            'duration_units' => 'integer',
            'half_days' => 'array',
            'working_days' => 'array',
            'payroll_groups_by_date' => 'array',
            'history' => 'array',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<LeaveType, $this> */
    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    public function approvalDocumentType(): ApprovalDocumentType
    {
        return ApprovalDocumentType::LeaveRequest;
    }

    public function resolveRouteBinding(mixed $value, mixed $field = null): ?self
    {
        return self::query()->where('company_id', Company::current()->id)
            ->where($field ?? $this->getRouteKeyName(), $value)->first();
    }

    public function permitsAssignedApprover(User $user): bool
    {
        return $this->status === self::Submitted && app(LeaveRequests::class)->isDirectManager($this, $user);
    }

    public function approvalDocumentId(): int
    {
        return $this->id;
    }

    public function approvalRevision(): int
    {
        return $this->revision;
    }

    public function approvalAmount(): string
    {
        return '0';
    }

    public function approvalDepartmentId(): ?int
    {
        return null;
    }

    public function approvalBlockedUserIds(): array
    {
        return array_values(array_unique(array_filter([$this->requested_by, $this->employee->user_id])));
    }

    public function approvalLabel(): string
    {
        return "Leave request #{$this->id}";
    }

    public function approvalUrl(): string
    {
        return route('hr.leave-requests.show', $this);
    }

    public function onFullyApproved(User $approver): void
    {
        app(LeaveRequests::class)->finishReview($this, $approver, self::Approved);
    }

    public function onRejected(User $approver, string $comment): void
    {
        app(LeaveRequests::class)->finishReview($this, $approver, self::Rejected, $comment);
    }
}
