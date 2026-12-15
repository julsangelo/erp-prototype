<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Role;
use App\Models\User;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Read-only audit trail screen and CSV export. There are deliberately no write actions.
 */
class ActivityLogController extends Controller
{
    private const array PAGE_SIZES = [25, 50, 100];

    /** @var array<string, string> */
    private const array MODULE_LABELS = [
        'hr' => 'Human Resources',
        'payroll' => 'Payroll',
        'user' => 'Users',
        'role' => 'Roles',
        'inventory' => 'Inventory settings',
        'item' => 'Items',
        'item_family' => 'Item families',
        'stock_document' => 'Stock documents',
        'stock_count' => 'Stock counts',
        'production_order' => 'Production',
        'bom' => 'Bills of materials',
        'mrp' => 'Material planning',
        'accounting' => 'Accounting journals',
    ];

    public function index(Request $request): Response|RedirectResponse
    {
        Gate::authorize('viewAny', ActivityLog::class);

        $filters = $this->filters($request);
        $entries = $this->query($filters)
            ->with(['user:id,name,role_id', 'user.role:id,name', 'subject'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page'])
            ->withQueryString();

        if ($entries->currentPage() > $entries->lastPage()) {
            return to_route('activity.index', [...array_filter($filters, fn (mixed $value): bool => $value !== null && $value !== ''), 'page' => $entries->lastPage()]);
        }

        return Inertia::render('activity/index', [
            'filters' => $filters,
            'users' => $this->userOptions(),
            'modules' => $this->moduleOptions(),
            'entries' => $entries->through($this->entryDetails(...)),
            'pageSizes' => self::PAGE_SIZES,
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        Gate::authorize('viewAny', ActivityLog::class);

        $query = $this->query($this->filters($request))
            ->with(['user:id,name,role_id', 'user.role:id,name', 'subject']);

        return response()->streamDownload(function () use ($query): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            fputcsv($out, ['When', 'User', 'Role', 'Event', 'Module', 'Action', 'Record', 'Description', 'Changes', 'IP address'], escape: '');

            foreach ($query->lazyByIdDesc(500) as $entry) {
                $details = $this->entryDetails($entry);
                $changes = array_map(
                    fn (array $change): string => sprintf('%s: %s → %s', $change['field'], $this->csvValue($change['before']), $this->csvValue($change['after'])),
                    $details['changes'],
                );

                fputcsv($out, array_map($this->neutraliseFormula(...), [
                    $details['created_at'] ?? '',
                    $details['user']['name'] ?? '',
                    $details['user']['role'] ?? '',
                    $details['event'],
                    $details['module'],
                    $details['action'],
                    $details['subject']['label'] ?? '',
                    $details['description'],
                    implode('; ', $changes),
                    $details['ip_address'] ?? '',
                ]), escape: '');
            }

            fclose($out);
        }, 'activity-log-'.now()->format('Y-m-d-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @param  array{search: string, user_id: int|null, module: string|null, from: string|null, to: string|null, page: int, per_page: int}  $filters
     * @return Builder<ActivityLog>
     */
    private function query(array $filters): Builder
    {
        $pattern = '%'.$filters['search'].'%';

        return $this->visibleEntries()
            ->when($filters['search'] !== '', fn (Builder $query) => $query->where(
                fn (Builder $query) => $query
                    ->where(fn (Builder $general) => $general->generalEvents()->whereLike('description', $pattern))
                    ->orWhereLike('event', $pattern)
                    ->orWhereHas('user', fn (Builder $query) => $query->whereLike('name', $pattern)->orWhereLike('email', $pattern)),
            ))
            ->when($filters['user_id'] !== null, fn (Builder $query) => $query->where('user_id', $filters['user_id']))
            ->when($filters['module'] !== null, function (Builder $query) use ($filters): void {
                if ($filters['module'] === 'payroll') {
                    $query->where(fn (Builder $payroll) => $payroll->whereLike('event', 'payroll.%')->orWhereLike('event', 'hr.payroll.%'));

                    return;
                }

                $query->whereLike('event', $filters['module'].'.%');
                if ($filters['module'] === 'hr') {
                    $query->whereNotLike('event', 'hr.payroll.%');
                }
            })
            ->when($filters['from'] !== null, fn (Builder $query) => $query->where('created_at', '>=', $filters['from'].' 00:00:00'))
            ->when($filters['to'] !== null, fn (Builder $query) => $query->where('created_at', '<=', $filters['to'].' 23:59:59'));
    }

    /** @return Builder<ActivityLog> */
    private function visibleEntries(): Builder
    {
        return ActivityLog::query()->where('company_id', Company::current()->id)
            ->where(function (Builder $query): void {
                if (Gate::allows('inventory.audit.view')) {
                    $query->where(fn (Builder $general) => $general->generalEvents());
                }
                if (Gate::allows('hr.audit.view')) {
                    $query->orWhere(fn (Builder $hr) => $hr->whereLike('event', 'hr.%')->whereNotLike('event', 'hr.payroll.%'));
                }
                if (Gate::allows('hr.payroll.audit.view')) {
                    $query->orWhere(fn (Builder $payroll) => $payroll->whereLike('event', 'payroll.%')->orWhereLike('event', 'hr.payroll.%'));
                }
            });
    }

    /** @return array{search: string, user_id: int|null, module: string|null, from: string|null, to: string|null, page: int, per_page: int} */
    private function filters(Request $request): array
    {
        $search = $request->query('search');
        $userId = filter_var($request->query('user_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $module = $request->query('module');
        $pageSize = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);
        $page = filter_var($request->query('page'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, max(self::PAGE_SIZES))],
        ]);

        return [
            'search' => is_string($search) ? Str::substr(trim($search), 0, 254) : '',
            'user_id' => $userId === false ? null : $userId,
            'module' => is_string($module) && preg_match('/^[a-z][a-z0-9_]*$/', $module) === 1 ? $module : null,
            'from' => $this->dateFilter($request->query('from')),
            'to' => $this->dateFilter($request->query('to')),
            'page' => $page ?: 1,
            'per_page' => in_array($pageSize, self::PAGE_SIZES, true) ? $pageSize : self::PAGE_SIZES[0],
        ];
    }

    private function dateFilter(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }

    /** @return list<array{id: int, name: string}> */
    private function userOptions(): array
    {
        $options = [];

        $users = User::query()->when(Gate::denies('inventory.audit.view'), fn (Builder $query) => $query
            ->whereIn('id', $this->visibleEntries()->select('user_id')));

        foreach ($users->orderBy('name')->orderBy('id')->get(['id', 'name']) as $user) {
            $options[] = ['id' => $user->id, 'name' => $user->name];
        }

        return $options;
    }

    /** @return list<array{value: string, label: string}> */
    private function moduleOptions(): array
    {
        $modules = Gate::allows('inventory.audit.view') ? ['user', 'role', 'inventory'] : [];

        foreach ($this->visibleEntries()->distinct()->pluck('event') as $event) {
            $modules[] = $this->moduleOf((string) $event);
        }

        $options = [];

        foreach (array_values(array_unique($modules)) as $module) {
            $options[] = ['value' => $module, 'label' => self::MODULE_LABELS[$module] ?? Str::headline($module)];
        }

        usort($options, fn (array $a, array $b): int => strcmp($a['label'], $b['label']));

        return $options;
    }

    private function moduleOf(string $event): string
    {
        return Str::startsWith($event, 'hr.payroll.') ? 'payroll' : Str::before($event, '.');
    }

    /**
     * @return array{id: int, created_at: string|null, user: array{id: int, name: string, role: string|null}|null, event: string, action: string, module: string, description: string, subject: array{type: string, id: int|null, label: string}|null, changes: list<array{field: string, before: string|int|float|bool|null, after: string|int|float|bool|null}>, ip_address: string|null}
     */
    private function entryDetails(ActivityLog $entry): array
    {
        $user = $entry->user;

        return [
            'id' => $entry->id,
            'created_at' => $entry->created_at?->toIso8601String(),
            'user' => $user === null ? null : [
                'id' => $user->id,
                'name' => $user->name,
                'role' => $user->role?->name,
            ],
            'event' => $entry->event,
            'action' => Str::afterLast($entry->event, '.'),
            'module' => $this->moduleOf($entry->event),
            'description' => $entry->description,
            'subject' => $this->subjectDetails($entry),
            'changes' => $this->changes($entry->properties ?? []),
            'ip_address' => $entry->ip_address,
        ];
    }

    /** @return array{type: string, id: int|null, label: string}|null */
    private function subjectDetails(ActivityLog $entry): ?array
    {
        if ($entry->subject_type === null) {
            return null;
        }

        $type = Str::snake(class_basename($entry->subject_type));
        $subject = $entry->subject;
        $properties = $entry->properties ?? [];
        $snapshot = $properties['after'] ?? $properties['before'] ?? [];
        $snapshotName = is_array($snapshot) && is_string($snapshot['name'] ?? null) ? $snapshot['name'] : null;

        $label = match (true) {
            $subject instanceof User, $subject instanceof Role => $subject->name,
            $subject instanceof InventorySetting => 'Inventory settings',
            default => $snapshotName ?? Str::headline($type).' #'.$entry->subject_id,
        };

        return ['type' => $type, 'id' => $entry->subject_id, 'label' => $label];
    }

    /**
     * Field-level differences between properties.before and properties.after. Nested maps
     * become dotted fields; lists are joined.
     *
     * @param  array<string, mixed>  $properties
     * @return list<array{field: string, before: string|int|float|bool|null, after: string|int|float|bool|null}>
     */
    private function changes(array $properties): array
    {
        $before = is_array($properties['before'] ?? null) ? $this->flatten($properties['before']) : [];
        $after = is_array($properties['after'] ?? null) ? $this->flatten($properties['after']) : [];
        $changes = [];

        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $field) {
            $old = $before[$field] ?? null;
            $new = $after[$field] ?? null;

            if ($old !== $new) {
                $changes[] = ['field' => (string) $field, 'before' => $old, 'after' => $new];
            }
        }

        return $changes;
    }

    /**
     * @param  array<mixed>  $values
     * @return array<string, string|int|float|bool|null>
     */
    private function flatten(array $values, string $prefix = ''): array
    {
        $flat = [];

        foreach ($values as $key => $value) {
            $field = $prefix.$key;

            if (is_array($value) && ! array_is_list($value)) {
                $flat = [...$flat, ...$this->flatten($value, $field.'.')];
            } elseif (is_array($value)) {
                $flat[$field] = implode(', ', array_map(fn (mixed $item): string => is_scalar($item) ? (string) $item : '', $value));
            } else {
                $flat[$field] = is_scalar($value) || $value === null ? $value : null;
            }
        }

        return $flat;
    }

    private function csvValue(string|int|float|bool|null $value): string
    {
        return match (true) {
            $value === null => '—',
            is_bool($value) => $value ? 'On' : 'Off',
            default => (string) $value,
        };
    }

    /**
     * Stop spreadsheet apps from evaluating user-supplied text as a formula.
     */
    private function neutraliseFormula(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }
}
