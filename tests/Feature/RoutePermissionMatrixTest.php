<?php

namespace Tests\Feature;

use App\Auth\PermissionCatalogue;
use App\Inventory\DocumentService;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\InventoryBootstrapper;
use App\Manufacturing\BomService;
use App\Manufacturing\ProductionOrderService;
use App\Models\Bom;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\Location;
use App\Models\Permission;
use App\Models\ProductionOrder;
use App\Models\Role;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\WorkCenter;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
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
            'inventory.overview' => ['get', 'inventory.items.view'],
            'inventory.stock.index' => ['get', 'inventory.items.view'],
            'inventory.movements.index' => ['get', 'inventory.items.view'],
            'inventory.items.index' => ['get', 'inventory.items.view'],
            'inventory.items.show' => ['get', 'inventory.items.view'],
            'inventory.items.create' => ['get', 'inventory.items.manage'],
            'inventory.items.store' => ['post', 'inventory.items.manage'],
            'inventory.items.update' => ['put', 'inventory.items.manage'],
            'inventory.items.archive' => ['post', 'inventory.items.manage'],
            'inventory.documents.index' => ['get', 'inventory.items.view'],
            'inventory.documents.show' => ['get', 'inventory.items.view'],
            'inventory.documents.create' => ['get', 'inventory.documents.create'],
            'inventory.documents.store' => ['post', 'inventory.documents.create'],
            'inventory.documents.update' => ['put', 'inventory.documents.create'],
            'inventory.documents.submit' => ['post', 'inventory.documents.create'],
            'inventory.documents.cancel' => ['post', 'inventory.documents.create'],
            'inventory.documents.post' => ['post', 'inventory.documents.post'],
            'inventory.documents.reverse' => ['post', 'inventory.documents.post'],
            'inventory.documents.receive' => ['post', 'inventory.documents.post'],
            'inventory.documents.approve' => ['post', 'inventory.adjustments.approve'],
            'activity.index' => ['get', 'inventory.audit.view'],
            'activity.export' => ['get', 'inventory.audit.view'],
            'manufacturing.boms.index' => ['get', 'manufacturing.view'],
            'manufacturing.boms.show' => ['get', 'manufacturing.view'],
            'manufacturing.boms.create' => ['get', 'manufacturing.bom.manage'],
            'manufacturing.boms.store' => ['post', 'manufacturing.bom.manage'],
            'manufacturing.boms.update' => ['put', 'manufacturing.bom.manage'],
            'manufacturing.boms.new-version' => ['post', 'manufacturing.bom.manage'],
            'manufacturing.boms.activate' => ['post', 'manufacturing.bom.manage'],
            'manufacturing.orders.index' => ['get', 'manufacturing.view'],
            'manufacturing.orders.show' => ['get', 'manufacturing.view'],
            'manufacturing.orders.create' => ['get', 'manufacturing.orders.manage'],
            'manufacturing.orders.store' => ['post', 'manufacturing.orders.manage'],
            'manufacturing.orders.release' => ['post', 'manufacturing.orders.manage'],
            'manufacturing.orders.issue' => ['post', 'manufacturing.orders.manage'],
            'manufacturing.orders.output' => ['post', 'manufacturing.orders.manage'],
            'manufacturing.orders.return' => ['post', 'manufacturing.orders.manage'],
            'manufacturing.orders.hours' => ['post', 'manufacturing.orders.manage'],
            'manufacturing.orders.cancel' => ['post', 'manufacturing.orders.manage'],
            'manufacturing.orders.close' => ['post', 'manufacturing.orders.complete'],
            'manufacturing.work-centers.index' => ['get', 'manufacturing.view'],
            'manufacturing.work-centers.store' => ['post', 'manufacturing.bom.manage'],
            'manufacturing.work-centers.update' => ['put', 'manufacturing.bom.manage'],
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

        $this->actingAs($everythingElse)->call(strtoupper($method), $this->url($name, $everythingElse), $this->payload($name))->assertForbidden();
    }

    #[DataProvider('matrix')]
    public function test_a_user_with_only_the_key_is_let_in(string $method, string $key): void
    {
        Notification::fake();
        $this->withoutVite();
        $name = $this->nameFor($method, $key, $this->dataName());
        $user = User::factory()->create(['role_id' => $this->roleWith([$key])->id]);
        $this->actingAs($user);

        $response = $this->call(strtoupper($method), $this->url($name, $user), $this->payload($name));

        if (str_starts_with($name, 'inventory.items.') || str_starts_with($name, 'inventory.documents.') || str_starts_with($name, 'manufacturing.')) {
            // Writes may legitimately answer 302/422 (status rules, separation of duties); the key must not be the blocker.
            $this->assertNotSame(403, $response->getStatusCode());
            $method === 'get' && $response->assertOk();
        } elseif ($method === 'get' && $name !== 'activity.export') {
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

        $this->actingAs($pending)->call(strtoupper($method), $this->url($name, $pending), $this->payload($name))->assertForbidden();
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

    private function url(string $name, ?User $actor = null): string
    {
        if (str_starts_with($name, 'inventory.items.') && in_array($name, ['inventory.items.show', 'inventory.items.update', 'inventory.items.archive'], true)) {
            return route($name, $this->inventoryFixtures()['item']);
        }

        if (str_starts_with($name, 'inventory.documents.') && ! in_array($name, ['inventory.documents.index', 'inventory.documents.create', 'inventory.documents.store'], true)) {
            // The creator is the actor so the cancel policy (creator or post key) is decided by the matrix key alone;
            // approve needs a different creator (separation of duties).
            $creator = $name === 'inventory.documents.approve' || $actor === null ? $this->inventoryFixtures()['clerk'] : $actor;

            return route($name, $this->inventoryDraft($creator));
        }

        if (str_starts_with($name, 'manufacturing.')) {
            return $this->manufacturingUrl($name);
        }

        return match (true) {
            str_starts_with($name, 'roles.') && $name !== 'roles.index' => route($name, Role::forKey('viewer')),
            in_array($name, ['users.show', 'users.edit', 'users.update', 'users.destroy', 'users.resend-setup'], true) => route($name, User::factory()->create(['setup_pending' => true])),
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
            'inventory.items.store' => ['sku' => 'MATRIX-1', 'name' => 'Matrix item', 'type' => 'stockable', 'item_class' => 'raw_material', 'base_uom_id' => $this->inventoryFixtures()['item']->base_uom_id, 'tracking' => 'none', 'costing_method' => 'moving_average', 'status' => 'active'],
            'inventory.items.update' => ['sku' => 'MATRIX-2', 'name' => 'Renamed item'],
            'inventory.documents.store' => $this->documentPayload() + ['doc_type' => 'adjustment'],
            'inventory.documents.update' => $this->documentPayload(),
            'inventory.documents.approve', 'inventory.documents.post', 'inventory.documents.reverse', 'inventory.documents.receive' => ['idempotency_key' => 'matrix-key'],
            'inventory.items.store' => ['sku' => 'MATRIX-1', 'name' => 'Matrix item', 'type' => 'stockable', 'item_class' => 'raw_material', 'base_uom_id' => $this->inventoryFixtures()['item']->base_uom_id, 'tracking' => 'none', 'costing_method' => 'moving_average', 'status' => 'active'],
            'inventory.items.update' => ['sku' => 'MATRIX-2', 'name' => 'Renamed item'],
            'inventory.documents.store' => $this->documentPayload() + ['doc_type' => 'adjustment'],
            'inventory.documents.update' => $this->documentPayload(),
            'inventory.documents.approve', 'inventory.documents.post', 'inventory.documents.reverse', 'inventory.documents.receive' => ['idempotency_key' => 'matrix-key'],
            'manufacturing.boms.store', 'manufacturing.boms.update' => $this->bomPayload($name === 'manufacturing.boms.store'),
            'manufacturing.orders.store' => ['item_id' => $this->manufacturingFixtures()['product']->id, 'planned_qty' => '1', 'planned_date' => now()->toDateString(), 'source_location_id' => $this->inventoryFixtures()['location']->id, 'output_location_id' => $this->inventoryFixtures()['location']->id],
            'manufacturing.orders.output' => ['good_qty' => '1'],
            'manufacturing.orders.issue' => ['lines' => [['material_id' => 0, 'qty' => '0']]],
            'manufacturing.orders.return' => ['return_lines' => [['material_id' => 0, 'qty' => '0']]],
            'manufacturing.orders.hours' => ['operations' => [['id' => 0, 'actual_hours' => '0']]],
            'manufacturing.work-centers.store' => ['code' => 'WC-NEW', 'name' => 'New', 'cost_per_hour' => '1', 'overhead_per_hour' => '1', 'capacity_hours_per_day' => '8', 'efficiency_pct' => '100'],
            'manufacturing.work-centers.update' => ['code' => 'WC-M', 'name' => 'Renamed', 'capacity_hours_per_day' => '8', 'efficiency_pct' => '100'],
            'inventory.settings.update' => [
                'business_profile' => 'manufacturing',
                'features' => ['lots'],
                'default_costing_method' => 'moving_average',
                'stock_frozen_until' => null,
                'over_receipt_tolerance_pct' => 5,
                'retention_years' => 10,
            ],
            default => [],
        };
    }

    /** @param iterable<string> $keys */
    private function roleWith(iterable $keys): Role
    {
        $role = Role::create(['key' => 'custom_'.Role::query()->count(), 'name' => 'Custom '.Role::query()->count(), 'is_system' => false]);
        $role->permissions()->attach(Permission::query()->whereIn('key', [...$keys])->pluck('id')->all());

        return $role;
    }

    /** @var array{item: Item, clerk: User, location: Location}|null */
    private ?array $fixtures = null;

    /** @return array{item: Item, clerk: User, location: Location} */
    private function inventoryFixtures(): array
    {
        if ($this->fixtures === null) {
            app(InventoryBootstrapper::class)->ensureForCompany(Company::current());
            $this->fixtures = [
                'item' => Item::factory()->create(),
                'clerk' => User::factory()->withRole('warehouse_clerk')->create(),
                'location' => Location::query()->where('code', 'MAIN/STOCK')->firstOrFail(),
            ];
        }

        return $this->fixtures;
    }

    /** @return array<string, mixed> */
    private function documentPayload(): array
    {
        $fixtures = $this->inventoryFixtures();

        return [
            'posting_date' => now()->toDateString(),
            'lines' => [['item_id' => $fixtures['item']->id, 'qty' => '1', 'uom_id' => $fixtures['item']->base_uom_id, 'direction' => 'gain', 'to_location_id' => $fixtures['location']->id]],
        ];
    }

    /** @var array{product: Item, draft: Bom, order: ProductionOrder, center: WorkCenter}|null */
    private ?array $manufacturing = null;

    /** @return array{product: Item, draft: Bom, order: ProductionOrder, center: WorkCenter} */
    private function manufacturingFixtures(): array
    {
        if ($this->manufacturing === null) {
            $fixtures = $this->inventoryFixtures();
            $settings = InventorySetting::current();
            $settings->features = [...$settings->featureMap(), Feature::Manufacturing->value => true];
            $settings->save();
            $planner = User::factory()->withRole('production_planner')->create();
            $boms = app(BomService::class);
            $product = Item::factory()->create(['sku' => 'MATRIX-FG']);
            $boms->activate($boms->create($planner, $this->bomPayload(true, $product)), $planner);
            $draftItem = Item::factory()->create(['sku' => 'MATRIX-SF']);
            $this->manufacturing = [
                'product' => $product,
                'draft' => $boms->create($planner, $this->bomPayload(true, $draftItem)),
                'order' => app(ProductionOrderService::class)->create($planner, [
                    'item_id' => $product->id,
                    'planned_qty' => '1',
                    'planned_date' => now()->toDateString(),
                    'source_location_id' => $fixtures['location']->id,
                    'output_location_id' => $fixtures['location']->id,
                ]),
                'center' => WorkCenter::query()->create(['company_id' => Company::current()->id, 'code' => 'WC-M', 'name' => 'Matrix']),
            ];
        }

        return $this->manufacturing;
    }

    private function manufacturingUrl(string $name): string
    {
        $fixtures = $this->manufacturingFixtures();

        return match (true) {
            in_array($name, ['manufacturing.boms.show', 'manufacturing.boms.update', 'manufacturing.boms.new-version', 'manufacturing.boms.activate'], true) => route($name, $fixtures['draft']),
            str_starts_with($name, 'manufacturing.orders.') && ! in_array($name, ['manufacturing.orders.index', 'manufacturing.orders.create', 'manufacturing.orders.store'], true) => route($name, $fixtures['order']),
            $name === 'manufacturing.work-centers.update' => route($name, $fixtures['center']),
            default => route($name),
        };
    }

    /** @return array<string, mixed> */
    private function bomPayload(bool $withItem, ?Item $item = null): array
    {
        $component = $this->inventoryFixtures()['item'];
        $payload = [
            'output_qty' => '1',
            'output_uom_id' => $component->base_uom_id,
            'lines' => [['component_item_id' => $component->id, 'qty' => '1', 'uom_id' => $component->base_uom_id]],
        ];

        if ($withItem) {
            $payload['item_id'] = ($item ?? Item::factory()->create())->id;
        }

        return $payload;
    }

    private function inventoryDraft(User $creator): StockDocument
    {
        return app(DocumentService::class)->createDraft($creator, DocumentType::Adjustment, $this->documentPayload());
    }
}
