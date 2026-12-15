<?php

namespace App\Approvals;

use App\Models\ApprovalStep;
use App\Models\Company;
use App\Models\User;
use App\Purchasing\Enums\ApprovalDocumentType;
use App\Purchasing\Enums\ApprovalStepStatus;
use Illuminate\Database\Eloquent\Builder;

/**
 * Waiting steps a user can act on from the purchasing approval inbox.
 * Leave requests use their own assigned review queue.
 */
class ApprovalInbox
{
    private const string ADMIN_FALLBACK = 'users.manage';

    public function __construct(
        private readonly ApprovalRegistry $registry,
        private readonly ApprovalService $approvals,
    ) {}

    /** @return list<InboxEntry> */
    public function for(User $user): array
    {
        $types = array_values(array_filter(
            $this->types(),
            fn (ApprovalDocumentType $type): bool => $user->hasPermission($type->approvePermission()),
        ));

        if ($types === []) {
            return [];
        }

        $steps = ApprovalStep::query()
            ->with(['approverRole:id,name', 'fallbackRole:id,name', 'assignedUser:'.ApprovalService::ASSIGNEE_COLUMNS])
            ->where('company_id', Company::current()->id)
            ->where('status', ApprovalStepStatus::Waiting)
            ->whereIn('document_type', $types)
            // Candidates: steps assigned to me; unassigned steps for my role; assigned steps whose fallback role is
            // mine (they are mine when the assignee can no longer act); everything for users.manage holders.
            // canAct() below has the final say (assignee availability, maker-checker).
            ->when(! $user->hasPermission(self::ADMIN_FALLBACK), fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('assigned_user_id', $user->id)
                ->orWhere(fn (Builder $query) => $query
                    ->whereNull('assigned_user_id')
                    ->where(fn (Builder $query) => $query->whereNull('approver_role_id')->orWhere('approver_role_id', $user->role_id)))
                ->orWhere(fn (Builder $query) => $query
                    ->whereNotNull('assigned_user_id')
                    ->where(fn (Builder $query) => $query->whereNull('fallback_role_id')->orWhere('fallback_role_id', $user->role_id)))))
            ->orderBy('id')
            ->get();

        $entries = [];

        foreach ($steps->groupBy(fn (ApprovalStep $step): string => $step->document_type->value) as $type => $group) {
            $ids = array_values(array_unique($group->map(fn (ApprovalStep $step): int => $step->document_id)->all()));
            $documents = $this->registry->findMany(ApprovalDocumentType::from((string) $type), $ids);

            foreach ($group as $step) {
                $document = $documents[$step->document_id] ?? null;

                if ($document === null || $document->approvalRevision() !== $step->revision || ($document instanceof CanBecomeStale && $document->approvalIsStale())) {
                    continue;
                }

                if ($this->approvals->canAct($user, $step, $document)) {
                    $entries[] = new InboxEntry($step, $document);
                }
            }
        }

        usort($entries, fn (InboxEntry $a, InboxEntry $b): int => $a->step->id <=> $b->step->id);

        return $entries;
    }

    /**
     * Number of entries per document type, for the inbox tab chips.
     *
     * @param  list<InboxEntry>  $entries
     * @return array<string, int>
     */
    public function counts(array $entries): array
    {
        $counts = [];

        foreach ($this->types() as $type) {
            $counts[$type->value] = 0;
        }

        foreach ($entries as $entry) {
            $type = $entry->step->document_type->value;
            $counts[$type] = ($counts[$type] ?? 0) + 1;
        }

        return $counts;
    }

    /** @return list<ApprovalDocumentType> */
    private function types(): array
    {
        return array_values(array_filter(
            $this->registry->types(),
            fn (ApprovalDocumentType $type): bool => $type !== ApprovalDocumentType::LeaveRequest,
        ));
    }
}
