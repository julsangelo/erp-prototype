<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveUserRequest;
use App\Models\Role;
use App\Models\User;
use App\Notifications\SetUpAccount;
use App\Support\ActivityLogger;
use App\UserStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class UserController extends Controller
{
    private const array PAGE_SIZES = [10, 20, 30, 40, 50];

    private const string MANAGE_USERS = 'users.manage';

    public function index(Request $request): Response|RedirectResponse
    {
        Gate::authorize('viewAny', User::class);

        $filters = $this->filters($request);
        $pattern = '%'.$filters['search'].'%';
        $users = User::query()
            ->with('role:id,name')
            ->when($filters['search'] !== '', fn (Builder $query) => $query->where(
                fn (Builder $query) => $query->whereLike('name', $pattern)->orWhereLike('email', $pattern),
            ))
            ->latest()
            ->orderByDesc('id')
            ->paginate($filters['per_page'], ['id', 'name', 'email', 'role_id', 'status', 'created_at'], 'page', $filters['page']);

        if ($users->currentPage() > $users->lastPage()) {
            return to_route('users.index', [...$filters, 'page' => $users->lastPage()]);
        }

        return Inertia::render('users/index', [
            'filters' => $filters,
            'pageSizes' => self::PAGE_SIZES,
            'users' => $users->through($this->userDetails(...)),
            'roles' => $this->roleOptions(),
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('create', User::class);

        return Inertia::render('users/create', [
            'filters' => $this->filters($request),
            'roles' => $this->roleOptions(),
        ]);
    }

    public function store(SaveUserRequest $request): RedirectResponse
    {
        $user = new User($request->validated());
        $user->forceFill(['password' => Str::random(64), 'setup_pending' => true]);
        $this->saveUser($user);
        ActivityLogger::record('user.created', $user, "Created user {$user->email}.", [
            'after' => $this->auditSnapshot($user),
        ]);

        $status = $this->sendSetupLink($user);
        Inertia::flash('userAction', [
            'type' => $status === Password::RESET_LINK_SENT ? 'success' : 'warning',
            'message' => $status === Password::RESET_LINK_SENT
                ? 'User created. A password setup link was sent.'
                : 'User created. '.($status === null
                    ? 'Email delivery failed. Wait a moment, then use Resend setup link.'
                    : __($status)),
        ]);

        return to_route('users.show', ['user' => $user, ...$this->filters($request)]);
    }

    public function show(Request $request, User $user): Response
    {
        Gate::authorize('view', $user);

        return Inertia::render('users/show', [
            'user' => $this->userDetails($user),
            'filters' => $this->filters($request),
            'setupPending' => $user->setup_pending,
            'roles' => $this->roleOptions(),
        ]);
    }

    public function edit(Request $request, User $user): Response
    {
        Gate::authorize('update', $user);

        return Inertia::render('users/edit', [
            'user' => $this->userDetails($user),
            'filters' => $this->filters($request),
            'roles' => $this->roleOptions(),
        ]);
    }

    public function update(SaveUserRequest $request, User $user): RedirectResponse
    {
        $user = DB::transaction(function () use ($request, $user): User {
            $activeAdmins = $this->lockActiveAdministrators();
            $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $originalUser = clone $user;
            $before = $this->auditSnapshot($user);
            $user->fill($request->validated());

            if (! $this->roleManagesUsers($user->role_id) || $user->status !== UserStatus::Active) {
                $this->ensureAdministratorRemains($activeAdmins, $user);
            }

            if ($user->isDirty('email')) {
                Password::deleteToken($originalUser);
                $user->email_verified_at = null;
            }

            if ($user->isDirty('status') && $user->status === UserStatus::Inactive) {
                $user->remember_token = null;
            }

            $this->saveUser($user);
            $after = $this->auditSnapshot($user);

            if ($before !== $after) {
                ActivityLogger::record('user.updated', $user, "Updated user {$user->email}.", [
                    'before' => $before,
                    'after' => $after,
                ]);
            }

            return $user;
        }, attempts: 3);

        Inertia::flash('userAction', ['type' => 'success', 'message' => 'User updated.']);

        if ($request->user()?->is($user) && ! Gate::forUser($user)->allows('view', $user)) {
            return to_route('home');
        }

        return to_route('users.show', ['user' => $user, ...$this->filters($request)]);
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('delete', $user);

        DB::transaction(function () use ($user): void {
            $activeAdmins = $this->lockActiveAdministrators();
            $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $this->ensureAdministratorRemains($activeAdmins, $user);

            ActivityLogger::record('user.deleted', $user, "Deleted user {$user->email}.", [
                'before' => $this->auditSnapshot($user),
            ]);
            Password::deleteToken($user);
            $user->delete();
        }, attempts: 3);

        Inertia::flash('userAction', ['type' => 'success', 'message' => 'User deleted.']);

        if ($request->user()?->is($user)) {
            return to_route('login');
        }

        return to_route('users.index', $this->filters($request));
    }

    public function resendSetupLink(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('update', $user);
        abort_unless($user->setup_pending, 404);

        $status = $this->sendSetupLink($user);
        Inertia::flash('message', match ($status) {
            Password::RESET_LINK_SENT => 'Password setup link sent.',
            null => 'Email delivery failed. Wait a moment, then try sending the setup link again.',
            default => __($status),
        });

        return to_route('users.show', ['user' => $user, ...$this->filters($request)]);
    }

    private function saveUser(User $user): void
    {
        try {
            $user->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => SaveUserRequest::duplicateEmailMessage()]);
        }
    }

    private function sendSetupLink(User $user): ?string
    {
        try {
            return Password::sendResetLink(
                ['id' => $user->id, 'setup_pending' => true],
                fn (User $recipient, string $token) => $recipient->notify(new SetUpAccount($token)),
            );
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    private function roleManagesUsers(int $roleId): bool
    {
        return in_array($roleId, Role::idsWithPermission(self::MANAGE_USERS), true);
    }

    /**
     * Active, set-up users whose role can manage users.
     *
     * @return Collection<int, User>
     */
    private function lockActiveAdministrators(): Collection
    {
        return User::query()
            ->whereIn('role_id', Role::idsWithPermission(self::MANAGE_USERS))
            ->where('status', UserStatus::Active)
            ->where('setup_pending', false)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
    }

    /** @param Collection<int, User> $activeAdmins */
    private function ensureAdministratorRemains(Collection $activeAdmins, User $user): void
    {
        if ($activeAdmins->count() === 1 && $activeAdmins->contains($user)) {
            throw ValidationException::withMessages([
                'user' => 'Keep at least one active administrator with a password.',
            ]);
        }
    }

    /** @return array{search: string, per_page: int, page: int} */
    private function filters(Request $request): array
    {
        $search = $request->query('search');
        $pageSize = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);
        $page = filter_var($request->query('page'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, max(self::PAGE_SIZES))],
        ]);

        return [
            'search' => is_string($search) ? Str::substr(trim($search), 0, 254) : '',
            'per_page' => in_array($pageSize, self::PAGE_SIZES, true) ? $pageSize : self::PAGE_SIZES[0],
            'page' => $page ?: 1,
        ];
    }

    /** @return list<array{id: int, name: string}> */
    private function roleOptions(): array
    {
        $options = [];

        foreach (Role::query()->orderBy('id')->get(['id', 'name']) as $role) {
            $options[] = ['id' => $role->id, 'name' => $role->name];
        }

        return $options;
    }

    /** @return array{name: string, email: string, role_id: int, status: string} */
    private function auditSnapshot(User $user): array
    {
        return [
            'name' => $user->name,
            'email' => $user->email,
            'role_id' => $user->role_id,
            'status' => $user->status->value,
        ];
    }

    /** @return array{id: int, name: string, email: string, role_id: int, role_name: string, status: string, created_at: string|null} */
    private function userDetails(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role_id' => $user->role_id,
            'role_name' => $user->role->name ?? '',
            'status' => $user->status->value,
            'created_at' => $user->created_at?->toDateString(),
        ];
    }
}
