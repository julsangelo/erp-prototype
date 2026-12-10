<?php

namespace App\Http\Controllers\Purchasing;

use App\Approvals\Approvable;
use App\Approvals\ApprovalInbox;
use App\Approvals\ApprovalRegistry;
use App\Approvals\ApprovalService;
use App\Approvals\InboxEntry;
use App\Http\Controllers\Controller;
use App\Models\ApprovalStep;
use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use App\Purchasing\Decimal;
use App\Purchasing\Enums\ApprovalDocumentType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ApprovalController extends Controller
{
    public function index(Request $request, ApprovalInbox $inbox, ApprovalRegistry $registry, ApprovalService $approvals): Response
    {
        Gate::allowIf(Gate::any(['purchasing.requests.approve', 'purchasing.orders.approve', 'purchasing.returns.manage']));

        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $entries = $inbox->for($user, [ApprovalDocumentType::LeaveRequest]);
        $counts = $inbox->counts($entries);
        unset($counts[ApprovalDocumentType::LeaveRequest->value]);
        $type = $request->query('type');
        $type = is_string($type) && array_key_exists($type, $counts) ? $type : 'all';
        $visible = array_values(array_filter(
            $entries,
            fn (InboxEntry $entry): bool => $type === 'all' || $entry->step->document_type->value === $type,
        ));

        $names = $this->names($visible);
        $showAmounts = Gate::allows('purchasing.prices.view');
        $items = array_map(fn (InboxEntry $entry): array => $this->item($entry, $names, $approvals, $showAmounts), $visible);

        $selectedId = filter_var($request->query('step'), FILTER_VALIDATE_INT);
        $selected = null;

        foreach ($visible as $position => $entry) {
            if ($selected === null && ($selectedId === false || $entry->step->id === $selectedId)) {
                $selected = [...$items[$position], 'steps' => $this->timeline($approvals, $entry->document)];
            }
        }

        $tabs = [['value' => 'all', 'label' => 'All', 'count' => count($entries)]];

        foreach ($registry->types() as $documentType) {
            if ($documentType === ApprovalDocumentType::LeaveRequest) {
                continue;
            }
            $tabs[] = ['value' => $documentType->value, 'label' => $documentType->pluralLabel(), 'count' => $counts[$documentType->value] ?? 0];
        }

        return Inertia::render('purchasing/approvals/index', [
            'filters' => ['type' => $type],
            'tabs' => $tabs,
            'items' => $items,
            'selected' => $selected,
        ]);
    }

    public function approve(Request $request, ApprovalStep $step, ApprovalRegistry $registry, ApprovalService $approvals): RedirectResponse
    {
        $validated = $request->validate([
            'comment' => ['nullable', 'string', 'max:1000'],
        ], ['comment.max' => 'Keep the comment under 1,000 characters.']);

        [$user, $document] = $this->resolve($request, $step, $registry);
        $comment = $validated['comment'] ?? null;
        $approvals->approve($document, $user, is_string($comment) ? $comment : null, $step);

        Inertia::flash('message', "Approved {$document->approvalLabel()}.");

        return to_route('purchasing.approvals.index');
    }

    public function reject(Request $request, ApprovalStep $step, ApprovalRegistry $registry, ApprovalService $approvals): RedirectResponse
    {
        $validated = $request->validate([
            'comment' => ['required', 'string', 'max:1000'],
        ], [
            'comment.required' => 'Give a reason for rejecting.',
            'comment.max' => 'Keep the reason under 1,000 characters.',
        ]);

        [$user, $document] = $this->resolve($request, $step, $registry);
        $approvals->reject($document, $user, (string) $validated['comment'], $step);

        Inertia::flash('message', "Rejected {$document->approvalLabel()}.");

        return to_route('purchasing.approvals.index');
    }

    /** @return array{User, Approvable} */
    private function resolve(Request $request, ApprovalStep $step, ApprovalRegistry $registry): array
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        abort_unless($step->company_id === Company::current()->id && $step->document_type !== ApprovalDocumentType::LeaveRequest, 404);

        $document = $registry->resolve($step);
        abort_if($document === null, 404);

        return [$user, $document];
    }

    /**
     * Requester and department names for the visible entries, loaded in two queries.
     *
     * @param  list<InboxEntry>  $entries
     * @return array{users: array<int, string>, departments: array<int, string>}
     */
    private function names(array $entries): array
    {
        $userIds = array_filter(array_map(fn (InboxEntry $entry): ?int => $this->requesterId($entry->document), $entries));
        $departmentIds = array_filter(array_map(fn (InboxEntry $entry): ?int => $entry->document->approvalDepartmentId(), $entries));

        return [
            'users' => User::query()->whereKey(array_unique($userIds))->pluck('name', 'id')->map(strval(...))->all(),
            'departments' => Department::query()->whereKey(array_unique($departmentIds))->pluck('name', 'id')->map(strval(...))->all(),
        ];
    }

    /**
     * @param  array{users: array<int, string>, departments: array<int, string>}  $names
     * @return array{step_id: int, document_type: string, document_type_label: string, label: string, url: string, amount: string|null, revision: int, step: int, steps_total: int, approver_role: string|null, requested_by: string|null, department: string|null, waiting_since: string|null}
     */
    private function item(InboxEntry $entry, array $names, ApprovalService $approvals, bool $showAmounts): array
    {
        $step = $entry->step;
        $document = $entry->document;
        $departmentId = $document->approvalDepartmentId();

        return [
            'step_id' => $step->id,
            'document_type' => $step->document_type->value,
            'document_type_label' => $step->document_type->label(),
            'label' => $document->approvalLabel(),
            'url' => $document->approvalUrl(),
            // Amounts are prices: hidden without purchasing.prices.view.
            'amount' => $showAmounts ? (string) Decimal::trim($document->approvalAmount()) : null,
            'revision' => $step->revision,
            'step' => $step->step,
            'steps_total' => $approvals->steps($document)->count(),
            'approver_role' => $step->approverRole?->name,
            'requested_by' => $names['users'][$this->requesterId($document) ?? 0] ?? null,
            'department' => $departmentId === null ? null : ($names['departments'][$departmentId] ?? null),
            'waiting_since' => $step->updated_at?->toIso8601String(),
        ];
    }

    /** Whoever raised what is being approved: the first blocked user (the amendment author for an amendment). */
    private function requesterId(Approvable $document): ?int
    {
        return $document->approvalBlockedUserIds()[0] ?? null;
    }

    /** @return list<array{step: int, role_name: string|null, approver_name: string|null, status: string, status_label: string, acted_at: string|null, comment: string|null}> */
    private function timeline(ApprovalService $approvals, Approvable $document): array
    {
        return array_values($approvals->steps($document)->map(fn (ApprovalStep $step): array => [
            'step' => $step->step,
            'role_name' => $step->approverRole?->name,
            'approver_name' => $step->approver?->name,
            'status' => $step->status->value,
            'status_label' => $step->status->label(),
            'acted_at' => $step->acted_at?->toIso8601String(),
            'comment' => $step->comment,
        ])->all());
    }
}
