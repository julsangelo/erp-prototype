<?php

namespace Tests\Feature;

use App\Auth\PermissionCatalogue;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PurchasingRouteFixtures;
use Tests\TestCase;

/**
 * Every authenticated route must be listed here with the permission key that guards it.
 * `test_every_authenticated_route_is_in_the_matrix` fails when a new route is added without a row.
 */
class RoutePermissionMatrixTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @return array<string, array{string, string}> route name => [method, permission key] */
    public static function matrix(): array
    {
        return [
            'users.index' => ['get', 'users.manage'],
            'users.create' => ['get', 'users.manage'],
            'users.store' => ['post', 'users.manage'],
            'users.show' => ['get', 'users.manage'],
            'users.edit' => ['get', 'users.manage'],
            'users.update' => ['put', 'users.manage'],
            'users.destroy' => ['delete', 'users.manage'],
            'users.resend-setup' => ['post', 'users.manage'],
            'roles.index' => ['get', 'users.manage'],
            'roles.edit' => ['get', 'users.manage'],
            'roles.update' => ['put', 'users.manage'],
            'inventory.settings.edit' => ['get', 'inventory.settings.manage'],
            'inventory.settings.update' => ['put', 'inventory.settings.manage'],
            'activity.index' => ['get', 'inventory.audit.view'],
            'activity.export' => ['get', 'inventory.audit.view'],
            ...PurchasingRouteFixtures::matrix(),
        ];
    }

    /** Routes any signed-in user may open; they do their own routing by permission. */
    private const array AUTHENTICATED_WITHOUT_KEY = ['home'];

    public function test_every_authenticated_route_is_in_the_matrix(): void
    {
        $uncovered = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! $this->requiresSignIn($route)) {
                continue;
            }

            $name = (string) $route->getName();

            if (! array_key_exists($name, self::matrix()) && ! in_array($name, self::AUTHENTICATED_WITHOUT_KEY, true)) {
                $uncovered[] = $route->methods()[0].' /'.$route->uri().' ('.($name ?: 'unnamed').')';
            }
        }

        $this->assertSame([], $uncovered, 'Add these routes to RoutePermissionMatrixTest::matrix().');
    }

    public function test_the_matrix_only_lists_real_routes_and_catalogue_keys(): void
    {
        foreach (self::matrix() as $name => [$method, $key]) {
            $this->assertTrue(Route::has($name), "Unknown route {$name}.");
            $this->assertContains(strtoupper($method), Route::getRoutes()->getByName($name)?->methods() ?? []);
            $this->assertArrayHasKey($key, PermissionCatalogue::permissions());
        }
    }

    #[DataProvider('matrix')]
    public function test_guests_are_redirected_to_sign_in(string $method, string $key): void
    {
        $name = $this->nameFor($method, $key, $this->dataName());

        $this->call(strtoupper($method), $this->url($name), $this->payload($name))->assertRedirectToRoute('login');
        $this->assertGuest();
    }

    #[DataProvider('matrix')]
    public function test_a_user_without_the_key_gets_403(string $method, string $key): void
    {
        $name = $this->nameFor($method, $key, $this->dataName());
        $everythingElse = User::factory()->create(['role_id' => $this->roleWith(array_diff(array_keys(PermissionCatalogue::permissions()), [$key]))->id]);

        $this->actingAs($everythingElse)->call(strtoupper($method), $this->url($name), $this->payload($name))->assertForbidden();
    }

    #[DataProvider('matrix')]
    public function test_a_user_with_only_the_key_is_let_in(string $method, string $key): void
    {
        Notification::fake();
        $this->withoutVite();
        $name = $this->nameFor($method, $key, $this->dataName());
        $user = User::factory()->create(['role_id' => $this->roleWith([$key])->id]);
        $this->actingAs($user);

        $response = $this->call(strtoupper($method), $this->url($name), $this->payload($name));

        if ($method === 'get' && $name !== 'activity.export') {
            $response->assertOk();
        } elseif ($name === 'activity.export') {
            $response->assertOk()->assertDownload();
        } else {
            $response->assertRedirect();
            $response->assertSessionHasNoErrors();
        }
    }

    #[DataProvider('matrix')]
    public function test_setup_pending_admins_are_forbidden_everywhere(string $method, string $key): void
    {
        $name = $this->nameFor($method, $key, $this->dataName());
        $pending = User::factory()->admin()->create(['setup_pending' => true]);

        $this->actingAs($pending)->call(strtoupper($method), $this->url($name), $this->payload($name))->assertForbidden();
    }

    private function requiresSignIn(LaravelRoute $route): bool
    {
        return in_array('auth', $route->gatherMiddleware(), true);
    }

    private function nameFor(string $method, string $key, int|string $dataName): string
    {
        $this->assertIsString($dataName);
        $this->assertSame($method, self::matrix()[$dataName][0]);
        $this->assertSame($key, self::matrix()[$dataName][1]);

        return $dataName;
    }

    private function url(string $name): string
    {
        return match (true) {
            str_starts_with($name, 'roles.') && $name !== 'roles.index' => route($name, Role::forKey('viewer')),
            in_array($name, ['users.show', 'users.edit', 'users.update', 'users.destroy', 'users.resend-setup'], true) => route($name, User::factory()->create(['setup_pending' => true])),
            str_starts_with($name, 'purchasing.') => PurchasingRouteFixtures::url($name),
            default => route($name),
        };
    }

    /** @return array<string, mixed> */
    private function payload(string $name): array
    {
        return match ($name) {
            'users.store' => ['name' => 'New Person', 'email' => 'new.person@example.com', 'role_id' => Role::forKey('viewer')->id, 'status' => 'active'],
            'users.update' => ['name' => 'Renamed', 'email' => 'renamed@example.com', 'role_id' => Role::forKey('viewer')->id, 'status' => 'active'],
            'roles.update' => ['name' => 'Viewer', 'permissions' => ['inventory.items.view']],
            'inventory.settings.update' => [
                'business_profile' => 'manufacturing',
                'features' => ['lots'],
                'default_costing_method' => 'moving_average',
                'stock_frozen_until' => null,
                'over_receipt_tolerance_pct' => 5,
                'retention_years' => 10,
            ],
            default => str_starts_with($name, 'purchasing.') ? PurchasingRouteFixtures::payload($name) : [],
        };
    }

    /** @param iterable<string> $keys */
    private function roleWith(iterable $keys): Role
    {
        $role = Role::create(['key' => 'custom_'.Role::query()->count(), 'name' => 'Custom '.Role::query()->count(), 'is_system' => false]);
        $role->permissions()->attach(Permission::query()->whereIn('key', [...$keys])->pluck('id')->all());

        return $role;
    }
}
