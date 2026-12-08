<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Notifications\SetUpAccount;
use App\UserStatus;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guests_and_viewers_cannot_access_user_management(): void
    {
        $member = User::factory()->create();
        $target = User::factory()->create();

        $this->get(route('users.index'))->assertRedirectToRoute('login');
        $this->actingAs($member)->get(route('users.index'))->assertForbidden();
        $this->get(route('users.show', $target))->assertForbidden();
        $this->get(route('users.create'))->assertForbidden();
        $this->get(route('users.edit', $target))->assertForbidden();
        $this->post(route('users.store'), $this->accountInput())->assertForbidden();
        $this->put(route('users.update', $target), $this->accountInput())->assertForbidden();
        $this->delete(route('users.destroy', $target))->assertForbidden();
    }

    #[DataProvider('pageSizes')]
    public function test_the_backend_returns_only_the_requested_page(?string $size, int $expected): void
    {
        $this->withoutVite();
        $admin = User::factory()->admin()->create(['created_at' => now()->subDay()]);
        $users = User::factory()->count(51)->create(['created_at' => now()]);
        $parameters = $size === null ? [] : ['per_page' => $size];

        $this->actingAs($admin)->get(route('users.index', $parameters))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('users/index')
                ->has('users.data', $expected)
                ->where('users.data.0.id', $users->last()->id)
                ->missing('users.data.0.password')
                ->where('users.per_page', $expected)
                ->where('users.total', 52)
                ->where('users.current_page', 1));
    }

    /** @return array<string, array{?string, int}> */
    public static function pageSizes(): array
    {
        return [
            'default' => [null, 10],
            '10 rows' => ['10', 10],
            '20 rows' => ['20', 20],
            '30 rows' => ['30', 30],
            '40 rows' => ['40', 40],
            '50 rows' => ['50', 50],
            'invalid increment' => ['15', 10],
            'above maximum' => ['60', 10],
        ];
    }

    public function test_search_is_applied_before_pagination_and_out_of_range_pages_redirect(): void
    {
        $this->withoutVite();
        $admin = User::factory()->admin()->create();
        User::factory()->count(20)->create(['name' => 'Directory Match']);
        $emailMatch = User::factory()->create(['email' => 'directory-match@example.com']);

        $this->actingAs($admin)
            ->get(route('users.index', ['search' => 'directory-match', 'per_page' => 20]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('users.total', 1)
                ->where('users.data.0.id', $emailMatch->id));

        $filters = ['search' => 'Directory Match', 'per_page' => 10, 'page' => 3];
        $this->get(route('users.index', $filters))
            ->assertRedirectToRoute('users.index', [...$filters, 'page' => 2]);

        $this->get(route('users.index', [...$filters, 'page' => 2]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('users.total', 20)
                ->where('users.current_page', 2)
                ->where('users.last_page', 2)
                ->has('users.data', 10));
    }

    public function test_an_admin_can_create_view_edit_and_delete_a_user(): void
    {
        Notification::fake();
        $this->withoutVite();
        $this->actingAs(User::factory()->admin()->create());

        $this->get(route('users.create'))->assertInertia(
            fn (AssertableInertia $page) => $page->component('users/create'),
        );
        $input = $this->accountInput();
        $created = $this->post(route('users.store'), $input);
        $user = User::where('email', $input['email'])->firstOrFail();
        $created->assertRedirectToRoute('users.show', ['user' => $user, 'search' => '', 'per_page' => 10, 'page' => 1])
            ->assertInertiaFlash('userAction.type', 'success')
            ->assertInertiaFlash('userAction.message', 'User created. A password setup link was sent.');
        Notification::assertSentTo($user, SetUpAccount::class);

        $this->get(route('users.show', $user))->assertInertia(fn (AssertableInertia $page) => $page
            ->component('users/show')
            ->where('user.name', $input['name'])
            ->where('user.role_id', Role::forKey('viewer')->id)
            ->where('user.role_name', 'Viewer')
            ->missing('user.role')
            ->where('setupPending', true)
            ->has('roles', 10)
            ->where('roles.0', ['id' => Role::forKey('admin')->id, 'name' => 'Administrator'])
            ->missing('user.password'));

        $this->get(route('users.edit', $user))->assertInertia(
            fn (AssertableInertia $page) => $page->component('users/edit')->where('user.email', $input['email'])->has('roles', 10),
        );
        $clerkRoleId = Role::forKey('warehouse_clerk')->id;
        $this->put(route('users.update', $user), [...$input, 'name' => 'Updated Name', 'role_id' => $clerkRoleId])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('userAction.message', 'User updated.');
        $this->assertDatabaseHas('users', ['id' => $user->id, 'name' => 'Updated Name', 'role_id' => $clerkRoleId]);

        $this->delete(route('users.destroy', ['user' => $user, 'search' => 'Name', 'per_page' => 20, 'page' => 2]))
            ->assertRedirectToRoute('users.index', ['search' => 'Name', 'per_page' => 20, 'page' => 2])
            ->assertInertiaFlash('userAction.message', 'User deleted.');
        $this->assertModelMissing($user);

        $this->assertSame(
            ['user.created', 'user.updated', 'user.deleted'],
            ActivityLog::query()->where('subject_id', $user->id)->orderBy('id')->pluck('event')->all(),
        );
    }

    public function test_updating_a_user_writes_an_activity_log_entry_with_before_and_after(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create(['name' => 'Old Name']);
        $clerkRoleId = Role::forKey('warehouse_clerk')->id;

        $this->actingAs($admin)->put(route('users.update', $user), [
            ...$this->accountInput(), 'name' => 'New Name', 'role_id' => $clerkRoleId,
        ])->assertSessionHasNoErrors();

        $entry = ActivityLog::query()->where('event', 'user.updated')->sole();
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame($user->getMorphClass(), $entry->subject_type);
        $this->assertSame($user->id, $entry->subject_id);
        // assertEquals: MySQL's json type re-orders object keys, so only the content is compared.
        $this->assertEquals([
            'before' => ['name' => 'Old Name', 'email' => $user->email, 'role_id' => Role::forKey('viewer')->id, 'status' => 'active'],
            'after' => ['name' => 'New Name', 'email' => 'maya.chen@example.com', 'role_id' => $clerkRoleId, 'status' => 'active'],
        ], $entry->properties);
    }

    public function test_writes_validate_email_role_and_status(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->post(route('users.store'), [
            ...$this->accountInput(), 'email' => $admin->email, 'role_id' => 999999, 'status' => 'unknown',
        ])->assertSessionHasErrors([
            'email' => 'A user with this email address already exists.',
            'role_id' => 'Select a valid role.',
            'status' => 'Select a valid status.',
        ]);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_updating_to_an_existing_email_returns_the_email_error(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();

        $this->actingAs($admin)->put(route('users.update', $user), [
            ...$this->accountInput(), 'email' => $admin->email,
        ])->assertSessionHasErrors(['email' => 'A user with this email address already exists.']);

        $this->assertSame($user->email, $user->fresh()->email);
    }

    public function test_user_creation_reports_a_warning_if_email_delivery_fails(): void
    {
        $admin = User::factory()->admin()->create();
        Password::shouldReceive('sendResetLink')->once()->andThrow(new TransportException('Transport unavailable'));

        $this->actingAs($admin)->post(route('users.store'), $this->accountInput())
            ->assertRedirect()
            ->assertInertiaFlash('userAction.type', 'warning')
            ->assertInertiaFlash('userAction.message', 'User created. Email delivery failed. Wait a moment, then use Resend setup link.');

        $this->assertDatabaseHas('users', ['email' => $this->accountInput()['email'], 'setup_pending' => true]);
    }

    public function test_user_write_exceptions_return_a_safe_message_to_inertia(): void
    {
        $admin = User::factory()->admin()->create();
        User::creating(fn () => throw new RuntimeException('Internal database details'));

        $this->actingAs($admin)->withHeader('X-Inertia', 'true')
            ->post(route('users.store'), $this->accountInput())
            ->assertInternalServerError()
            ->assertExactJson([
                'userActionError' => 'Could not create the user. The request could not be completed. Refresh the directory to check the result before trying again.',
            ]);

        $this->assertDatabaseCount('users', 1);
    }

    public function test_an_inertia_delete_request_reports_a_missing_user(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->withHeader('X-Inertia', 'true')
            ->delete(route('users.destroy', 999))
            ->assertNotFound()
            ->assertJsonPath('userActionError', 'Could not delete the user. This user no longer exists. Return to the directory and refresh the list.');
    }

    public function test_an_inertia_write_request_reports_an_expired_session(): void
    {
        $this->withHeader('X-Inertia', 'true')
            ->post(route('users.store'), $this->accountInput())
            ->assertUnauthorized()
            ->assertJsonPath('userActionError', 'Could not create the user. Your session has expired. Open the sign-in page and try again.');
    }

    public function test_the_last_active_administrator_with_a_password_is_protected(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->admin()->create(['setup_pending' => true]);

        $this->actingAs($admin)->delete(route('users.destroy', $admin))
            ->assertSessionHasErrors(['user' => 'Keep at least one active administrator with a password.']);
        $this->put(route('users.update', $admin), [
            ...$this->accountInput(), 'email' => $admin->email, 'role_id' => Role::forKey('admin')->id, 'status' => 'inactive',
        ])->assertSessionHasErrors('user');
        $this->put(route('users.update', $admin), [
            ...$this->accountInput(), 'email' => $admin->email, 'role_id' => Role::forKey('viewer')->id,
        ])->assertSessionHasErrors('user');

        $this->assertDatabaseHas('users', ['id' => $admin->id, 'role_id' => Role::forKey('admin')->id, 'status' => 'active']);
    }

    public function test_any_role_with_users_manage_counts_as_an_administrator(): void
    {
        $admin = User::factory()->admin()->create();
        $custom = Role::create(['key' => 'people_ops', 'name' => 'People Ops', 'is_system' => false]);
        $custom->permissions()->attach(Permission::query()->where('key', 'users.manage')->value('id'));
        User::factory()->create(['role_id' => $custom->id]);

        $this->actingAs($admin)->put(route('users.update', $admin), [
            ...$this->accountInput(), 'email' => $admin->email, 'role_id' => Role::forKey('viewer')->id,
        ])->assertSessionHasNoErrors()->assertRedirectToRoute('home');

        $this->assertSame(Role::forKey('viewer')->id, $admin->fresh()?->role_id);
    }

    public function test_inactive_accounts_cannot_sign_in_or_keep_using_existing_sessions(): void
    {
        $inactive = User::factory()->create(['status' => UserStatus::Inactive]);

        $this->post(route('sign-in.store'), ['email' => $inactive->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->actingAs($inactive)->get(route('home'))->assertRedirectToRoute('login');
        $this->assertGuest();
    }

    public function test_an_invited_user_can_set_a_password_once_and_sign_in(): void
    {
        $this->withoutVite();
        $user = User::factory()->unverified()->create(['setup_pending' => true]);
        $token = Password::createToken($user);

        $this->get(route('password.reset', ['token' => $token, 'email' => $user->email]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('auth/password-setup')
                ->where('email', $user->email));

        $this->post(route('sign-in.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');

        $credentials = [
            'email' => $user->email,
            'token' => $token,
            'password' => 'a long workspace password',
            'password_confirmation' => 'a long workspace password',
        ];

        $this->post(route('password.setup'), $credentials)
            ->assertSessionHasNoErrors()
            ->assertRedirectToRoute('login');
        $this->assertFalse($user->refresh()->setup_pending);
        $this->assertNotNull($user->email_verified_at);
        $this->post(route('password.setup'), $credentials)->assertSessionHasErrors('email');

        $this->post(route('sign-in.store'), ['email' => $user->email, 'password' => $credentials['password']])
            ->assertRedirectToRoute('home');
        $this->assertAuthenticatedAs($user);
    }

    /** @return array{name: string, email: string, role_id: int, status: string} */
    private function accountInput(): array
    {
        return [
            'name' => 'Maya Chen',
            'email' => 'maya.chen@example.com',
            'role_id' => Role::forKey('viewer')->id,
            'status' => 'active',
        ];
    }
}
