<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\DemoUserSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guests_land_on_the_sign_in_page(): void
    {
        $this->withoutVite();

        $this->get('/')->assertOk()->assertInertia(
            fn (AssertableInertia $page) => $page->component('auth/sign-in'),
        );
    }

    public function test_the_default_seeder_creates_a_demo_administrator_who_can_sign_in(): void
    {
        $this->seed();

        $response = $this->post('/sign-in', [
            'email' => 'system.admin@example.com',
            'password' => 'strongpassword',
        ]);

        $response->assertRedirectToRoute('home');
        $this->assertAuthenticatedAs(User::where('email', 'system.admin@example.com')->where('name', 'System Admin')->firstOrFail());
        $this->get(route('home'))->assertRedirectToRoute('inventory.overview');
    }

    public function test_reseeding_renames_the_existing_demo_user_and_preserves_the_password(): void
    {
        $user = User::factory()->create([
            'email' => 'john.doe@example.com',
            'role_id' => Role::forKey('viewer')->id,
        ]);
        $passwordHash = $user->password;

        $this->seed(DemoUserSeeder::class);

        $user->refresh();
        $this->assertSame(Role::forKey('admin')->id, $user->role_id);
        $this->assertSame('System Admin', $user->name);
        $this->assertSame('system.admin@example.com', $user->email);
        $this->assertSame($passwordHash, $user->password);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_a_wrong_password_leaves_the_visitor_signed_out(): void
    {
        $user = User::factory()->create();

        $response = $this->from('/')->post('/sign-in', [
            'email' => $user->email,
            'password' => 'incorrect-password',
        ]);

        $response->assertRedirect('/')->assertSessionHasErrors(['email' => __('auth.failed')]);
        $this->assertGuest();
    }

    public function test_sign_in_requires_an_email_and_password(): void
    {
        $this->from('/')->post('/sign-in')
            ->assertRedirect('/')
            ->assertSessionHasErrors([
                'email' => 'Enter your email address.',
                'password' => 'Enter your password.',
            ]);
    }

    public function test_the_server_rejects_malformed_credentials(): void
    {
        $response = $this->from('/')->post('/sign-in', [
            'email' => 'invalid-email',
            'password' => ['not-a-string'],
        ]);

        $response->assertRedirect('/')->assertSessionHasErrors([
            'email' => 'Enter a valid email address.',
            'password' => __('validation.string', ['attribute' => 'password']),
        ]);
        $this->assertGuest();
    }

    public function test_repeated_failed_attempts_temporarily_block_sign_in(): void
    {
        $user = User::factory()->create();
        $this->freezeTime();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post('/sign-in', ['email' => $user->email, 'password' => 'incorrect-password']);
        }

        $response = $this->from('/')->post('/sign-in', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response->assertRedirect('/')->assertSessionHasErrors([
            'email' => __('auth.throttle', ['seconds' => 60, 'minutes' => 1]),
        ]);
        $this->assertGuest();
    }

    public function test_signed_in_users_land_on_home(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/')->assertRedirectToRoute('home');
    }

    public function test_home_redirects_guests_to_sign_in(): void
    {
        $this->get('/home')->assertRedirect('/');
    }

    public function test_sign_in_links_redirect_to_the_landing_page(): void
    {
        $this->get('/sign-in')->assertRedirect('/');
        $this->get('/login')->assertRedirect('/');
    }

    public function test_public_registration_is_unavailable(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register')->assertNotFound();
    }
}
