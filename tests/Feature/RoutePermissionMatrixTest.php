<?php

namespace Tests\Feature;

use App\Auth\PermissionCatalogue;
use App\Inventory\DocumentService;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\InventoryBootstrapper;
use App\Inventory\OpeningBalanceImporter;
use App\Inventory\StockCountService;
use App\Inventory\Variants\ItemFamilyService;
use App\Manufacturing\BomService;
use App\Manufacturing\ProductionOrderService;
use App\Models\Bom;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\EmployeeScheduleAssignment;
use App\Models\EmploymentClassification;
use App\Models\HolidayCalendarEntry;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\ItemFamily;
use App\Models\ItemUomConversion;
use App\Models\JobPosition;
use App\Models\JournalExportBatch;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Location;
use App\Models\Lot;
use App\Models\OpeningBalanceImport;
use App\Models\PayrollComponent;
use App\Models\PayrollGroup;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\PayrollStatutoryRuleVersion;
use App\Models\Permission;
use App\Models\ProductionOrder;
use App\Models\ReasonCode;
use App\Models\RecostJob;
use App\Models\Role;
use App\Models\StockCount;
use App\Models\StockDocument;
use App\Models\Uom;
use App\Models\UomCategory;
use App\Models\User;
use App\Models\WorkCenter;
use App\Models\WorkShift;
use App\Models\Worksite;
use App\Support\EmployeeDocuments;
use App\Support\LeaveRequests;
use App\Support\Timekeeping;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AccountingRouteFixtures;
use Tests\Support\AttendanceFixtures;
use Tests\Support\DepartmentRouteFixtures;
use Tests\Support\LeaveRequestFixtures;
use Tests\Support\PurchasingRouteFixtures;
use Tests\Support\TimekeepingFixtures;
use Tests\TestCase;

/**
 * Every authenticated route must be listed here with the permission key that guards it.
 * `test_every_authenticated_route_is_in_the_matrix` fails when a new route is added without a row.
 */
class RoutePermissionMatrixTest extends TestCase
{
    use LazilyRefreshDatabase;

    private ?string $cutoffRevision = null;

    private ?LeaveRequest $leaveRequest = null;

    private ?int $leaveApprovalStepId = null;

    /** @return array<string, array{string, string|list<string>}> route name => [method, permission key, or a list meaning any-of] */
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
            'inventory.counts.index' => ['get', 'inventory.items.view'],
            'inventory.counts.show' => ['get', 'inventory.items.view'],
            'inventory.counts.create' => ['get', 'inventory.documents.create'],
            'inventory.counts.store' => ['post', 'inventory.documents.create'],
            'inventory.counts.start' => ['post', 'inventory.documents.create'],
            'inventory.counts.save' => ['post', 'inventory.documents.create'],
            'inventory.counts.submit' => ['post', 'inventory.documents.create'],
            'inventory.counts.cancel' => ['post', 'inventory.documents.create'],
            'inventory.counts.approve' => ['post', 'inventory.counts.approve'],
            'inventory.counts.reject' => ['post', 'inventory.counts.approve'],
            'inventory.approvals.index' => ['get', 'inventory.items.view'],
            'inventory.approvals.approve' => ['post', 'inventory.adjustments.approve'],
            'inventory.approvals.reject' => ['post', 'inventory.adjustments.approve'],
            'inventory.lots.index' => ['get', 'inventory.items.view'],
            'inventory.lots.trace' => ['get', 'inventory.items.view'],
            'inventory.lots.recall' => ['post', 'inventory.qc.release'],
            'inventory.qc.index' => ['get', 'inventory.items.view'],
            'inventory.qc.tests' => ['put', 'inventory.qc.release'],
            'inventory.qc.release' => ['post', 'inventory.qc.release'],
            'inventory.replenishment.index' => ['get', 'inventory.items.view'],
            'inventory.replenishment.purchase-request' => ['post', 'purchasing.requests.manage'],
            'inventory.replenishment.production-orders' => ['post', 'manufacturing.orders.manage'],
            'inventory.reports.valuation' => ['get', 'inventory.reports.view'],
            'inventory.reports.write-down' => ['post', 'accounting.journals.post'],
            'inventory.reports.bir' => ['get', 'inventory.reports.view'],
            'inventory.reports.bir-export' => ['get', 'inventory.reports.view'],
            'inventory.reports.bir-declaration' => ['get', 'inventory.reports.view'],
            'inventory.reports.book' => ['get', 'inventory.reports.view'],
            'inventory.reports.book-export' => ['get', 'inventory.reports.view'],
            'inventory.reports.cost-variance' => ['get', 'inventory.reports.view'],
            'inventory.reports.cost-variance-export' => ['get', 'inventory.reports.view'],
            'accounting.journals.index' => ['get', 'inventory.reports.view'],
            'accounting.journals.post-to-gl' => ['post', 'accounting.journals.post'],
            'accounting.journals.export-csv' => ['post', 'accounting.journals.post'],
            'accounting.journals.batches.download' => ['get', 'accounting.journals.post'],
            'hr.overview' => ['get', 'hr.overview.view'],
            'hr.employees.index' => ['get', 'hr.employees.view'],
            'hr.employees.show' => ['get', ['hr.employees.view', 'hr.employees.team.view']],
            'hr.employees.create' => ['get', 'hr.employees.manage'],
            'hr.employees.store' => ['post', 'hr.employees.manage'],
            'hr.employees.edit' => ['get', 'hr.employees.manage'],
            'hr.employees.update' => ['patch', 'hr.employees.manage'],
            'hr.employees.activate' => ['patch', 'hr.employees.manage'],
            'hr.employees.deactivate' => ['patch', 'hr.employees.manage'],
            'hr.reporting-lines.index' => ['get', 'hr.employees.view'],
            'hr.my-team.index' => ['get', 'hr.employees.team.view'],
            'hr.employees.assignments.create' => ['get', 'hr.employees.manage'],
            'hr.employees.assignments.store' => ['post', 'hr.employees.manage'],
            'hr.timekeeping.index' => ['get', ['hr.timekeeping.view', 'hr.employees.team.view']],
            'hr.timekeeping.decide' => ['post', 'hr.timekeeping.approve'],
            'hr.attendance.index' => ['get', 'hr.timekeeping.view'],
            'hr.attendance.show' => ['get', 'hr.timekeeping.view'],
            'hr.attendance.create' => ['get', 'hr.timekeeping.import'],
            'hr.attendance.preview' => ['post', 'hr.timekeeping.import'],
            'hr.attendance.batch' => ['get', 'hr.timekeeping.import'],
            'hr.attendance.confirm' => ['post', 'hr.timekeeping.import'],
            'hr.attendance.correct' => ['post', 'hr.timekeeping.manage'],
            'hr.leave-types.index' => ['get', 'hr.leave.view'],
            'hr.leave-types.show' => ['get', 'hr.leave.view'],
            'hr.leave-types.store' => ['post', 'hr.leave.manage'],
            'hr.leave-types.update' => ['patch', 'hr.leave.manage'],
            'hr.leave-balances.index' => ['get', 'hr.leave.view'],
            'hr.leave-requests.index' => ['get', ['hr.leave.view', 'hr.leave.request', 'hr.leave.approve']],
            'hr.leave-requests.show' => ['get', ['hr.leave.view', 'hr.leave.request', 'hr.leave.approve']],
            'hr.leave-requests.store' => ['post', 'hr.leave.request'],
            'hr.leave-requests.update' => ['patch', 'hr.leave.request'],
            'hr.leave-requests.submit' => ['post', 'hr.leave.request'],
            'hr.leave-requests.cancel' => ['post', ['hr.leave.request', 'hr.leave.manage']],
            'hr.leave-requests.approve' => ['post', 'hr.leave.approve'],
            'hr.leave-requests.reject' => ['post', 'hr.leave.approve'],
            'hr.leave-requests.reverse' => ['post', 'hr.leave.manage'],
            'hr.employees.leave-balances.show' => ['get', 'hr.leave.view'],
            'hr.employees.leave-balances.store' => ['post', 'hr.leave.manage'],
            'hr.employees.schedule.show' => ['get', 'hr.schedules.view'],
            'hr.employees.schedule.store' => ['post', 'hr.schedules.manage'],
            'hr.employees.schedule.update' => ['patch', 'hr.schedules.manage'],
            'hr.work-schedules.index' => ['get', 'hr.schedules.view'],
            'hr.work-schedules.show' => ['get', 'hr.schedules.view'],
            'hr.work-schedules.store' => ['post', 'hr.schedules.manage'],
            'hr.work-schedules.update' => ['patch', 'hr.schedules.manage'],
            'hr.work-schedules.status' => ['patch', 'hr.schedules.manage'],
            'hr.holiday-calendars.index' => ['get', 'hr.schedules.view'],
            'hr.holiday-calendars.show' => ['get', 'hr.schedules.view'],
            'hr.holiday-calendars.store' => ['post', 'hr.schedules.manage'],
            'hr.holiday-calendars.update' => ['patch', 'hr.schedules.manage'],
            'hr.compensation.index' => ['get', ['hr.payroll.compensation.view', 'hr.payroll.compensation.manage']],
            'hr.employees.compensation.show' => ['get', ['hr.payroll.compensation.view', 'hr.payroll.compensation.manage']],
            'hr.employees.compensation.store' => ['post', 'hr.payroll.compensation.manage'],
            'hr.employees.private.show' => ['get', ['hr.employees.private.view', 'hr.employees.private.manage']],
            'hr.employees.private.reveal' => ['get', 'hr.employees.private.view'],
            'hr.employees.private.update' => ['patch', 'hr.employees.private.manage'],
            'hr.employees.private.documents.store' => ['post', 'hr.employees.private.manage'],
            'hr.employees.private.documents.update' => ['patch', 'hr.employees.private.manage'],
            'hr.employees.private.documents.download' => ['get', 'hr.employees.private.view'],
            'hr.employees.payroll-details.show' => ['get', ['hr.payroll.employee_details.view', 'hr.payroll.employee_details.manage']],
            'hr.employees.payroll-details.reveal' => ['get', 'hr.payroll.employee_details.view'],
            'hr.employees.payroll-details.update' => ['patch', 'hr.payroll.employee_details.manage'],
            'hr.worksites.index' => ['get', 'hr.worksites.view'],
            'hr.departments.index' => ['get', 'hr.departments.view'],
            'hr.worksites.store' => ['post', 'hr.worksites.manage'],
            'hr.worksites.update' => ['patch', 'hr.worksites.manage'],
            'hr.worksites.deactivate' => ['patch', 'hr.worksites.manage'],
            'hr.departments.store' => ['post', 'hr.departments.manage'],
            'hr.departments.update' => ['patch', 'hr.departments.manage'],
            'hr.departments.deactivate' => ['patch', 'hr.departments.manage'],
            'hr.positions.index' => ['get', 'hr.positions.view'],
            'hr.positions.store' => ['post', 'hr.positions.manage'],
            'hr.positions.update' => ['patch', 'hr.positions.manage'],
            'hr.positions.deactivate' => ['patch', 'hr.positions.manage'],
            'hr.employment-classifications.index' => ['get', 'hr.settings.manage'],
            'hr.employment-classifications.store' => ['post', 'hr.settings.manage'],
            'hr.employment-classifications.update' => ['patch', 'hr.settings.manage'],
            'hr.payroll-components.index' => ['get', 'hr.payroll.components.manage'],
            'hr.payroll-components.show' => ['get', 'hr.payroll.components.manage'],
            'hr.payroll-components.store' => ['post', 'hr.payroll.components.manage'],
            'hr.payroll-components.update' => ['patch', 'hr.payroll.components.manage'],
            'hr.payroll-rules.index' => ['get', 'hr.payroll.rules.view'],
            'hr.payroll-rules.show' => ['get', 'hr.payroll.rules.view'],
            'hr.payroll-rules.store' => ['post', 'hr.payroll.rules.manage'],
            'hr.payroll-rules.update' => ['patch', 'hr.payroll.rules.manage'],
            'hr.payroll-rules.verify' => ['patch', 'hr.payroll.rules.manage'],
            'hr.payroll-rules.retire' => ['patch', 'hr.payroll.rules.manage'],
            'hr.payroll-runs.index' => ['get', 'hr.payroll.runs.view'],
            'hr.payroll-runs.create' => ['get', 'hr.payroll.runs.manage'],
            'hr.payroll-runs.show' => ['get', 'hr.payroll.runs.view'],
            'hr.payroll-runs.store' => ['post', 'hr.payroll.runs.manage'],
            'hr.payroll-runs.refresh-inputs' => ['patch', 'hr.payroll.runs.manage'],
            'hr.payroll-groups.index' => ['get', 'hr.payroll.settings.manage'],
            'hr.payroll-groups.store' => ['post', 'hr.payroll.settings.manage'],
            'hr.payroll-groups.show' => ['get', 'hr.payroll.settings.manage'],
            'hr.payroll-groups.update' => ['patch', 'hr.payroll.settings.manage'],
            'hr.payroll-groups.periods.store' => ['post', 'hr.payroll.settings.manage'],
            'hr.payroll-groups.periods.update' => ['patch', 'hr.payroll.settings.manage'],
            'hr.payroll-groups.periods.cutoff' => ['get', 'hr.payroll.settings.manage'],
            'hr.payroll-groups.periods.prepare' => ['post', 'hr.payroll.settings.manage'],
            'hr.payroll-groups.periods.lock' => ['post', 'hr.payroll.settings.manage'],
            'activity.index' => ['get', ['inventory.audit.view', 'hr.audit.view', 'hr.payroll.audit.view']],
            'activity.export' => ['get', ['inventory.audit.view', 'hr.audit.view', 'hr.payroll.audit.view']],
            'inventory.warehouses.index' => ['get', 'inventory.settings.manage'],
            'inventory.warehouses.store' => ['post', 'inventory.settings.manage'],
            'inventory.warehouses.update' => ['put', 'inventory.settings.manage'],
            'inventory.locations.store' => ['post', 'inventory.settings.manage'],
            'inventory.locations.update' => ['put', 'inventory.settings.manage'],
            'inventory.locations.deactivate' => ['post', 'inventory.settings.manage'],
            'inventory.uoms.index' => ['get', 'inventory.settings.manage'],
            'inventory.uoms.store' => ['post', 'inventory.settings.manage'],
            'inventory.uoms.update' => ['put', 'inventory.settings.manage'],
            'inventory.conversions.store' => ['post', 'inventory.settings.manage'],
            'inventory.conversions.update' => ['put', 'inventory.settings.manage'],
            'inventory.categories.index' => ['get', 'inventory.settings.manage'],
            'inventory.categories.store' => ['post', 'inventory.settings.manage'],
            'inventory.categories.update' => ['put', 'inventory.settings.manage'],
            'inventory.reason-codes.index' => ['get', 'inventory.settings.manage'],
            'inventory.reason-codes.store' => ['post', 'inventory.settings.manage'],
            'inventory.reason-codes.update' => ['put', 'inventory.settings.manage'],
            'inventory.opening-balances.index' => ['get', 'inventory.settings.manage'],
            'inventory.opening-balances.template' => ['get', 'inventory.settings.manage'],
            'inventory.opening-balances.upload' => ['post', 'inventory.settings.manage'],
            'inventory.opening-balances.show' => ['get', 'inventory.settings.manage'],
            'inventory.opening-balances.errors' => ['get', 'inventory.settings.manage'],
            'inventory.opening-balances.post' => ['post', 'inventory.settings.manage'],
            ...PurchasingRouteFixtures::matrix(),
            ...DepartmentRouteFixtures::matrix(),
            'inventory.families.index' => ['get', 'inventory.items.view'],
            'inventory.families.show' => ['get', 'inventory.items.view'],
            'inventory.families.store' => ['post', 'inventory.items.manage'],
            'inventory.families.update' => ['put', 'inventory.items.manage'],
            'inventory.families.attributes.store' => ['post', 'inventory.items.manage'],
            'inventory.families.attributes.values.store' => ['post', 'inventory.items.manage'],
            'inventory.families.variants.store' => ['post', 'inventory.items.manage'],
            // Recost jobs: viewing takes either key (costs masked without inventory.costs.view).
            'accounting.recost.index' => ['get', ['inventory.costs.view', 'inventory.recost.run']],
            'accounting.recost.show' => ['get', ['inventory.costs.view', 'inventory.recost.run']],
            'accounting.recost.create' => ['get', 'inventory.recost.run'],
            'accounting.recost.store' => ['post', 'inventory.recost.run'],
            'accounting.recost.refresh' => ['post', 'inventory.recost.run'],
            'accounting.recost.discard' => ['post', 'inventory.recost.run'],
            'accounting.recost.post' => ['post', 'inventory.recost.post'],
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
            'manufacturing.planning.index' => ['get', 'manufacturing.view'],
            'manufacturing.planning.run' => ['post', 'manufacturing.planning.run'],
            'manufacturing.planning.firm' => ['post', 'manufacturing.planning.run'],
            'manufacturing.planning.forecasts.update' => ['put', 'manufacturing.planning.run'],
            'manufacturing.planning.items.update' => ['put', 'manufacturing.planning.run'],
            'accounting.accounts.index' => ['get', 'accounting.ledger.view'],
            'accounting.accounts.store' => ['post', 'accounting.accounts.manage'],
            'accounting.accounts.load-default' => ['post', ['accounting.accounts.manage', 'accounting.settings.manage']],
            'accounting.accounts.update' => ['put', 'accounting.accounts.manage'],
            'accounting.accounts.review' => ['post', 'accounting.accounts.manage'],
            'accounting.accounts.archive' => ['post', 'accounting.accounts.manage'],
            'accounting.mapping.index' => ['get', 'accounting.ledger.view'],
            'accounting.mapping.update' => ['put', 'accounting.accounts.manage'],
            'accounting.mapping.dismiss-review' => ['post', 'accounting.accounts.manage'],
            'accounting.settings.edit' => ['get', 'accounting.settings.manage'],
            'accounting.settings.update' => ['put', 'accounting.settings.manage'],
            'accounting.general-ledger.index' => ['get', 'accounting.ledger.view'],
            'accounting.trial-balance.index' => ['get', 'accounting.ledger.view'],
            'accounting.opening-balances.index' => ['get', 'accounting.journals.post'],
            'accounting.opening-balances.store' => ['post', 'accounting.journals.post'],
            'accounting.manual-journals.index' => ['get', 'accounting.ledger.view'],
            'accounting.manual-journals.store' => ['post', 'accounting.journals.post'],
            'accounting.financial-statements.index' => ['get', 'accounting.ledger.view'],
            'accounting.financial-statements.close' => ['post', 'accounting.journals.post'],
        ];
    }

    /**
     * Routes that need a second key on top of the matrix key (checked inside the controller).
     * The matrix key alone is tested in OpeningBalanceTest.
     *
     * @var array<string, list<string>>
     */
    private const array EXTRA_KEYS = [
        'hr.timekeeping.decide' => ['hr.employees.team.view'],
        'inventory.opening-balances.post' => ['inventory.documents.create'],
        'purchasing.returns.ship' => ['inventory.documents.post'],
        'purchasing.orders.dropship.store' => ['inventory.documents.post'],
        'purchasing.rfqs.award' => ['purchasing.orders.create'],
        'purchasing.landed-costs.post' => ['inventory.costs.view'],
        'purchasing.orders.subcontract.send-components' => ['inventory.documents.create'],
        'purchasing.orders.subcontract.return-components' => ['inventory.documents.create'],
        'purchasing.orders.subcontract.write-off' => ['inventory.adjustments.approve', 'inventory.documents.create'],
        'purchasing.orders.subcontract.receive' => ['inventory.documents.post'],
        'accounting.journals.export-csv' => ['inventory.costs.view'],
        'accounting.journals.batches.download' => ['inventory.costs.view'],
    ];

    /**
     * Routes that also let in users holding one of these keys instead of the matrix key; the 403 check removes
     * them too. Covered on their own in JournalEntriesTest.
     *
     * @var array<string, list<string>>
     */
    private const array ALTERNATIVE_KEYS = [
        'accounting.journals.index' => ['accounting.journals.post'],
    ];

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

            foreach ((array) $key as $single) {
                $this->assertArrayHasKey($single, PermissionCatalogue::permissions());
            }
        }
    }

    #[DataProvider('matrix')]
    public function test_guests_are_redirected_to_sign_in(string $method, string|array $key): void
    {
        $name = $this->nameFor($method, $key, $this->dataName());

        $this->send($method, $this->url($name), $this->payload($name))->assertRedirectToRoute('login');
        $this->assertGuest();
    }

    #[DataProvider('matrix')]
    public function test_a_user_without_the_key_gets_403(string $method, string|array $key): void
    {
        $name = $this->nameFor($method, $key, $this->dataName());
        $everythingElse = User::factory()->create(['role_id' => $this->roleWith(array_diff(array_keys(PermissionCatalogue::permissions()), [...(array) $key, ...(self::ALTERNATIVE_KEYS[$name] ?? [])]))->id]);

        $this->actingAs($everythingElse);
        $this->send($method, $this->url($name, $everythingElse), $this->payload($name))->assertForbidden();
    }

    #[DataProvider('matrix')]
    public function test_a_user_with_only_the_key_is_let_in(string $method, string|array $key): void
    {
        $name = $this->nameFor($method, $key, $this->dataName());

        // A list means any-of: each key on its own must be enough.
        foreach ((array) $key as $single) {
            $this->assertLetIn($name, $method, $single);
        }
    }

    private function assertLetIn(string $name, string $method, string $key): void
    {
        Notification::fake();
        $this->withoutVite();
        $user = User::factory()->create(['role_id' => $this->roleWith([$key, ...(self::EXTRA_KEYS[$name] ?? [])])->id]);
        $this->actingAs($user);

        $response = $this->send($method, $this->url($name, $user), $this->payload($name));

        if (str_starts_with($name, 'inventory.items.') || str_starts_with($name, 'inventory.documents.') || str_starts_with($name, 'inventory.families.') || $this->isPhaseTwo($name) || str_starts_with($name, 'manufacturing.') || str_starts_with($name, 'accounting.')) {
            // Writes may legitimately answer 302/422 (status rules, separation of duties); the key must not be the blocker.
            $this->assertNotSame(403, $response->getStatusCode());
            $method === 'get' && $response->assertOk();
        } elseif ($method === 'get' && ! in_array($name, ['activity.export', 'hr.employees.private.documents.download', 'inventory.opening-balances.template', 'inventory.opening-balances.errors'], true)) {
            $response->assertOk();
        } elseif (in_array($name, ['activity.export', 'hr.employees.private.documents.download', 'inventory.opening-balances.template', 'inventory.opening-balances.errors'], true)) {
            $response->assertOk()->assertDownload();
        } else {
            $response->assertRedirect();
            $response->assertSessionHasNoErrors();
        }
    }

    #[DataProvider('matrix')]
    public function test_setup_pending_admins_are_forbidden_everywhere(string $method, string|array $key): void
    {
        $name = $this->nameFor($method, $key, $this->dataName());
        $pending = User::factory()->admin()->create(['setup_pending' => true]);

        $this->actingAs($pending);
        $this->send($method, $this->url($name, $pending), $this->payload($name))->assertForbidden();
    }

    /** @param  array<string, mixed>  $payload */
    private function send(string $method, string $url, array $payload): TestResponse
    {
        $files = array_filter($payload, fn ($value): bool => $value instanceof UploadedFile);

        return $this->call(strtoupper($method), $url, array_diff_key($payload, $files), [], $files);
    }

    private function requiresSignIn(LaravelRoute $route): bool
    {
        return in_array('auth', $route->gatherMiddleware(), true);
    }

    /** @param string|list<string> $key */
    private function nameFor(string $method, string|array $key, int|string $dataName): string
    {
        $this->assertIsString($dataName);
        $this->assertSame($method, self::matrix()[$dataName][0]);
        $this->assertSame($key, self::matrix()[$dataName][1]);

        return $dataName;
    }

    /** @return array<string, mixed> */
    private function payrollRulePayload(): array
    {
        return [
            'agency' => 'sss', 'table_frequency' => 'monthly',
            'effective_from' => '2027-01-01', 'effective_until' => '2027-01-31',
            'distribution' => 'month_end', 'rounding_mode' => 'half_up', 'rounding_scale' => 2,
            'source_url' => 'https://example.test/synthetic-table',
            'source_reference' => 'Synthetic route matrix fixture',
            'source_published_on' => '2024-01-01', 'source_effective_on' => '2027-01-01',
            'source_coverage_until' => '2027-01-31',
            'brackets' => [[
                'lower' => '0', 'employee_amount' => '1', 'employer_amount' => '2',
                'employee_mpf' => '0', 'employer_mpf' => '0', 'ec_amount' => '0',
            ]],
        ];
    }

    /** @return array{payroll_group_id: int, payroll_period_id: int, run_type: string} */
    private function payrollRunPayload(): array
    {
        $period = PayrollPeriod::factory()->create();

        return ['payroll_group_id' => $period->payroll_group_id, 'payroll_period_id' => $period->id, 'run_type' => PayrollRun::Regular];
    }

    /** @return array<string, mixed> */
    private function payrollComponentPayload(): array
    {
        return [
            'label' => 'Matrix basic pay', 'calculation_mode' => 'amount', 'tax_treatment' => 'taxable',
            'contribution_treatment' => 'included', 'effective_from' => '2027-01-01', 'is_active' => true,
        ];
    }

    private function payrollPeriodUrl(string $name): string
    {
        $period = PayrollPeriod::factory()->create();

        if ($name === 'hr.payroll-groups.periods.lock') {
            $group = PayrollGroup::query()->findOrFail($period->payroll_group_id);
            $this->cutoffRevision = app(Timekeeping::class)->checklist($group, $period)['revision'];
        }

        return route($name, [$period->payroll_group_id, $period->id]);
    }

    private function leaveRequestUrl(string $name, ?User $actor): string
    {
        $review = in_array($name, ['hr.leave-requests.approve', 'hr.leave-requests.reject'], true)
            || ($name === 'hr.leave-requests.show' && $actor?->hasPermission('hr.leave.approve'));
        $reverse = $name === 'hr.leave-requests.reverse';
        $manager = $review && $actor?->hasPermission('hr.leave.approve')
            ? $actor
            : User::factory()->withRole('department_head')->create();
        $requester = $review || $reverse || $actor === null ? User::factory()->admin()->create() : $actor;
        $this->leaveRequest = LeaveRequestFixtures::draft($requester, $manager);

        if ($review || $reverse) {
            $leaves = app(LeaveRequests::class);
            $this->leaveRequest = $leaves->submit($this->leaveRequest, $requester, 1);
            $this->leaveApprovalStepId = $leaves->steps($this->leaveRequest)->firstOrFail()->id;
            if ($reverse) {
                $this->leaveRequest = $leaves->review($this->leaveRequest, $manager, 1, $this->leaveApprovalStepId);
            }
        }

        return route($name, $this->leaveRequest);
    }

    /** @return array<string, string> */
    private function payrollGroupPayload(): array
    {
        return [
            'name' => 'Matrix payroll group',
            'currency' => 'PHP',
            'timezone' => 'Asia/Manila',
            'pay_basis' => 'monthly',
            'frequency' => 'semi_monthly',
        ];
    }

    private function employeeDocumentUrl(string $name): string
    {
        $employee = Employee::factory()->create();
        $document = EmployeeDocument::factory()->create(['employee_id' => $employee->id]);

        if ($name === 'hr.employees.private.documents.download') {
            $filename = Str::uuid()->toString().'.pdf';
            Storage::fake(EmployeeDocuments::DISK)->put("{$employee->company_id}/{$employee->id}/{$filename}", "%PDF-1.4\nMatrix document");
            $document->forceFill([
                'storage_name' => $filename,
                'mime_type' => 'application/pdf',
                'received_at' => now(),
            ])->save();
        }

        return route($name, [$employee, $document]);
    }

    private function url(string $name, ?User $actor = null): string
    {
        if (in_array($name, ['hr.employees.show', 'hr.my-team.index'], true)) {
            $employee = Employee::factory()->active()->create(['user_id' => $actor?->id]);

            return $name === 'hr.employees.show' ? route($name, $employee) : route($name);
        }

        if (str_starts_with($name, 'inventory.families.')) {
            return $this->familyUrl($name);
        }

        if (str_starts_with($name, 'inventory.items.') && in_array($name, ['inventory.items.show', 'inventory.items.update', 'inventory.items.archive'], true)) {
            return route($name, $this->inventoryFixtures()['item']);
        }

        if (str_starts_with($name, 'inventory.documents.') && ! in_array($name, ['inventory.documents.index', 'inventory.documents.create', 'inventory.documents.store'], true)) {
            // The creator is the actor so the cancel policy (creator or post key) is decided by the matrix key alone;
            // approve needs a different creator (separation of duties).
            $creator = $name === 'inventory.documents.approve' || $actor === null ? $this->inventoryFixtures()['clerk'] : $actor;

            return route($name, $this->inventoryDraft($creator));
        }

        if ($this->isPhaseTwo($name)) {
            $parameter = match (true) {
                str_starts_with($name, 'inventory.counts.') && ! in_array($name, ['inventory.counts.index', 'inventory.counts.create', 'inventory.counts.store'], true) => $this->inventoryCount(),
                in_array($name, ['inventory.approvals.approve', 'inventory.approvals.reject'], true) => $this->inventoryDraft($this->inventoryFixtures()['clerk']),
                in_array($name, ['inventory.lots.trace', 'inventory.lots.recall', 'inventory.qc.tests', 'inventory.qc.release'], true) => $this->inventoryLot(),
                default => null,
            };

            return $parameter === null ? route($name) : route($name, $parameter);
        }

        if (str_starts_with($name, 'inventory.')) {
            $this->inventoryFixtures();
        }

        $setup = match ($name) {
            'hr.employees.edit', 'hr.employees.update',
            'hr.employees.assignments.create', 'hr.employees.assignments.store',
            'hr.employees.schedule.show', 'hr.employees.schedule.store',
            'hr.employees.compensation.show', 'hr.employees.compensation.store' => route($name, Employee::factory()->create()),
            'hr.employees.leave-balances.show', 'hr.employees.leave-balances.store' => route($name, Employee::factory()->create()),
            'hr.timekeeping.decide' => route($name, TimekeepingFixtures::day($actor ?? User::factory()->withRole('department_head')->create())),
            'hr.attendance.batch', 'hr.attendance.confirm' => route($name, AttendanceFixtures::batch($actor ?? User::factory()->create())),
            'hr.attendance.show', 'hr.attendance.correct' => route($name, AttendanceFixtures::punch($actor ?? User::factory()->create())),
            'hr.leave-types.show', 'hr.leave-types.update' => route($name, LeaveType::factory()->create()),
            'hr.leave-requests.show', 'hr.leave-requests.update', 'hr.leave-requests.submit', 'hr.leave-requests.cancel',
            'hr.leave-requests.approve', 'hr.leave-requests.reject', 'hr.leave-requests.reverse' => $this->leaveRequestUrl($name, $actor),
            'hr.employees.schedule.update' => $this->employeeScheduleUrl($name),
            'hr.work-schedules.show', 'hr.work-schedules.update', 'hr.work-schedules.status' => route($name, WorkShift::factory()->create()),
            'hr.holiday-calendars.show', 'hr.holiday-calendars.update' => route($name, HolidayCalendarEntry::factory()->create()),
            'hr.employees.activate' => route($name, Employee::factory()->readyForActivation()->create()),
            'hr.employees.deactivate' => route($name, Employee::factory()->active()->create()),
            'hr.employees.private.show', 'hr.employees.private.reveal', 'hr.employees.private.update',
            'hr.employees.payroll-details.show', 'hr.employees.payroll-details.reveal', 'hr.employees.payroll-details.update',
            'hr.employees.private.documents.store' => route($name, Employee::factory()->create()),
            'hr.employees.private.documents.download', 'hr.employees.private.documents.update' => $this->employeeDocumentUrl($name),
            'hr.worksites.update', 'hr.worksites.deactivate' => route($name, Worksite::factory()->create()),
            'hr.departments.update', 'hr.departments.deactivate' => route($name, Department::factory()->create()),
            'hr.positions.update', 'hr.positions.deactivate' => route($name, JobPosition::factory()->create()),
            'hr.employment-classifications.update' => route($name, EmploymentClassification::factory()->create()),
            'hr.payroll-components.show', 'hr.payroll-components.update' => route($name, PayrollComponent::factory()->create()),
            'hr.payroll-rules.show', 'hr.payroll-rules.update' => route($name, PayrollStatutoryRuleVersion::factory()->create()),
            'hr.payroll-rules.verify' => route($name, PayrollStatutoryRuleVersion::factory()->create($this->payrollRulePayload())),
            'hr.payroll-rules.retire' => route($name, PayrollStatutoryRuleVersion::factory()->verified()->create()),
            'hr.payroll-runs.show', 'hr.payroll-runs.refresh-inputs' => route($name, PayrollRun::factory()->create()),
            'hr.payroll-groups.show', 'hr.payroll-groups.update', 'hr.payroll-groups.periods.store' => route($name, PayrollGroup::factory()->create()),
            'hr.payroll-groups.periods.update', 'hr.payroll-groups.periods.lock', 'hr.payroll-groups.periods.cutoff', 'hr.payroll-groups.periods.prepare' => $this->payrollPeriodUrl($name),
            'inventory.warehouses.update' => route($name, $this->inventoryFixtures()['location']->warehouse_id),
            'inventory.locations.update' => route($name, $this->inventoryFixtures()['location']),
            'inventory.locations.deactivate' => route($name, $this->spareLocation()),
            'inventory.uoms.update' => route($name, Uom::query()->where('symbol', 'kg')->firstOrFail()),
            'inventory.conversions.update' => route($name, $this->conversion()),
            'inventory.categories.update' => route($name, ItemCategory::factory()->create()),
            'inventory.reason-codes.update' => route($name, ReasonCode::query()->where('code', 'EXP')->firstOrFail()),
            'inventory.opening-balances.show', 'inventory.opening-balances.errors', 'inventory.opening-balances.post' => route($name, $this->cleanImport()),
            'accounting.journals.batches.download' => route($name, $this->exportBatch()),
            'accounting.recost.show', 'accounting.recost.refresh', 'accounting.recost.discard', 'accounting.recost.post' => route($name, $this->recostJob()),
            default => null,
        };

        if ($setup !== null) {
            return $setup;
        }

        if (str_starts_with($name, 'manufacturing.')) {
            return $this->manufacturingUrl($name);
        }

        return match (true) {
            str_starts_with($name, 'roles.') && $name !== 'roles.index' => route($name, Role::forKey('viewer')),
            in_array($name, ['users.show', 'users.edit', 'users.update', 'users.destroy', 'users.resend-setup'], true) => route($name, User::factory()->create(['setup_pending' => true])),
            str_starts_with($name, 'purchasing.') => PurchasingRouteFixtures::url($name),
            DepartmentRouteFixtures::handles($name) => DepartmentRouteFixtures::url($name),
            str_starts_with($name, 'accounting.') => AccountingRouteFixtures::url($name),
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
            'hr.employees.store', 'hr.employees.update' => ['legal_name' => 'Matrix employee'],
            'hr.timekeeping.decide' => ['revision' => 1, 'decision' => 'approve_time'],
            'hr.payroll-groups.periods.lock' => ['revision' => $this->cutoffRevision],
            'hr.attendance.preview' => [
                'file' => AttendanceFixtures::csv([Employee::factory()->create()->employee_number.',2027-01-11,2027-01-11 09:00,']),
                'timezone' => 'Asia/Manila',
            ],
            'hr.attendance.correct' => [
                'clock_in' => '2027-01-11 09:00', 'clock_out' => '2027-01-11 17:00', 'reason' => 'Verified checkout.',
            ],
            'hr.leave-types.store', 'hr.leave-types.update' => [
                'code' => 'MATRIX-LEAVE', 'name' => 'Matrix leave', 'treatment' => 'paid',
                'unit' => 'working_days', 'accrual_frequency' => 'none', 'is_active' => true,
            ],
            'hr.employees.leave-balances.store' => [
                'leave_type' => LeaveType::factory()->create()->id, 'kind' => 'opening',
                'days' => '1.5', 'effective_on' => '2025-01-01', 'reason' => 'Opening fixture',
                'transaction' => Str::uuid()->toString(),
            ],
            'hr.leave-requests.store' => [
                'employee_id' => Employee::factory()->active()->create()->id,
                'leave_type_id' => LeaveType::factory()->create()->id,
                'starts_on' => '2027-01-11', 'ends_on' => '2027-01-11', 'half_days' => [],
            ],
            'hr.leave-requests.update' => [
                'revision' => 1, 'leave_type_id' => $this->leaveRequest?->leave_type_id,
                'starts_on' => '2027-01-11', 'ends_on' => '2027-01-12', 'half_days' => [],
            ],
            'hr.leave-requests.submit', 'hr.leave-requests.cancel' => ['revision' => 1],
            'hr.leave-requests.approve', 'hr.leave-requests.reject' => [
                'revision' => 1, 'step' => $this->leaveApprovalStepId, 'reason' => 'Matrix fixture decision',
            ],
            'hr.leave-requests.reverse' => ['revision' => 1, 'reason' => 'Matrix fixture reversal'],
            'hr.employees.schedule.store' => [
                'work_shift_id' => WorkShift::factory()->create()->id,
                'effective_from' => '2027-01-01',
            ],
            'hr.employees.schedule.update' => ['effective_until' => '2027-02-01'],
            'hr.work-schedules.store', 'hr.work-schedules.update' => [
                'code' => 'MATRIX-SHIFT',
                'name' => 'Matrix shift',
                'starts_at' => '08:00',
                'ends_at' => '17:00',
                'ends_next_day' => false,
                'work_date_attribution' => 'start',
                'holiday_rest_day' => 'both',
                'working_days' => [1, 2, 3, 4, 5],
                'breaks' => [],
            ],
            'hr.work-schedules.status' => ['is_active' => false],
            'hr.holiday-calendars.store', 'hr.holiday-calendars.update' => [
                'date' => '2027-03-01', 'label' => 'Matrix holiday', 'classification' => 'Company closure',
                'source' => 'Matrix fixture',
            ],
            'hr.employees.assignments.store' => [
                'effective_from' => '2027-01-01',
                'department_id' => null,
                'job_position_id' => null,
                'worksite_id' => null,
                'employment_classification_id' => null,
                'payroll_group_id' => null,
                'manager_id' => null,
            ],
            'hr.employees.compensation.store' => [
                'effective_from' => '2027-01-01',
                'pay_basis' => 'monthly',
                'basic_rate' => '32000.0100',
                'change_reason' => 'Initial basic rate',
            ],
            'hr.employees.private.update' => ['home_address' => 'Matrix address'],
            'hr.employees.payroll-details.update' => ['tin' => '001234567'],
            'hr.employees.private.documents.store' => ['category' => 'employment', 'is_required' => '1'],
            'hr.employees.private.documents.update' => ['is_required' => '0'],
            'settings.departments.update' => DepartmentRouteFixtures::payload($name),
            'hr.worksites.store', 'hr.worksites.update' => ['code' => 'MATRIX', 'name' => 'Matrix worksites', 'address' => '10 Main Street', 'timezone' => 'Asia/Manila'],
            'hr.departments.store', 'hr.departments.update' => ['code' => 'MATRIX', 'name' => 'Matrix department', 'status' => 'active'],
            'hr.positions.store' => ['code' => 'MATRIX', 'title' => 'Matrix position', 'department_id' => Department::factory()->create()->id],
            'hr.positions.update' => ['title' => 'Matrix position', 'department_id' => Department::factory()->create()->id],
            'hr.employment-classifications.store' => ['code' => 'MATRIX', 'name' => 'Matrix classification', 'is_active' => true],
            'hr.employment-classifications.update' => ['name' => 'Matrix classification', 'is_active' => false],
            'hr.payroll-components.store' => ['code' => 'MATRIX', 'category' => 'basic_pay', ...$this->payrollComponentPayload()],
            'hr.payroll-components.update' => $this->payrollComponentPayload(),
            'hr.payroll-rules.store' => $this->payrollRulePayload(),
            'hr.payroll-rules.update' => [...$this->payrollRulePayload(), 'revision' => 1],
            'hr.payroll-rules.verify' => ['revision' => 1, 'verification_notes' => 'Synthetic route permission fixture.'],
            'hr.payroll-runs.store' => $this->payrollRunPayload(),
            'hr.payroll-runs.refresh-inputs' => ['revision' => 1],
            'hr.payroll-groups.store' => ['code' => 'MATRIX', ...$this->payrollGroupPayload()],
            'hr.payroll-groups.update' => $this->payrollGroupPayload(),
            'hr.payroll-groups.periods.store', 'hr.payroll-groups.periods.update' => [
                'cutoff_start' => '2027-01-01', 'cutoff_end' => '2027-01-15', 'pay_date' => '2027-01-20',
            ],
            'inventory.items.store' => ['sku' => 'MATRIX-1', 'name' => 'Matrix item', 'type' => 'stockable', 'item_class' => 'raw_material', 'base_uom_id' => $this->inventoryFixtures()['item']->base_uom_id, 'tracking' => 'none', 'costing_method' => 'moving_average', 'status' => 'active'],
            'inventory.items.update' => ['sku' => 'MATRIX-2', 'name' => 'Renamed item'],
            'inventory.documents.store' => $this->documentPayload() + ['doc_type' => 'adjustment'],
            'inventory.documents.update' => $this->documentPayload(),
            'inventory.documents.approve', 'inventory.documents.post', 'inventory.documents.reverse', 'inventory.documents.receive' => ['idempotency_key' => 'matrix-key'],
            'inventory.families.store' => ['code' => 'MTX-NEW', 'name' => 'Matrix family', 'item_class' => 'finished_good', 'base_uom_id' => $this->inventoryFixtures()['item']->base_uom_id, 'tracking' => 'none', 'removal_strategy' => 'fifo'],
            'inventory.families.update' => ['code' => 'MTX-FAM', 'name' => 'Renamed family', 'item_class' => 'finished_good', 'base_uom_id' => $this->inventoryFixtures()['item']->base_uom_id, 'tracking' => 'none', 'removal_strategy' => 'fifo', 'status' => 'active'],
            'inventory.families.attributes.store' => ['name' => 'Colour'],
            'inventory.families.attributes.values.store' => ['value' => 'Large'],
            'inventory.families.variants.store' => ['combinations' => [[$this->familyFixture()->itemAttributes()->firstOrFail()->values()->firstOrFail()->id]]],
            'inventory.counts.store' => ['name' => 'Matrix count', 'count_type' => 'cycle', 'warehouse_id' => $this->inventoryFixtures()['location']->warehouse_id],
            'inventory.counts.save', 'inventory.counts.submit' => ['lines' => []],
            'inventory.counts.approve' => ['idempotency_key' => 'matrix-count-key'],
            'inventory.approvals.approve' => ['idempotency_key' => 'matrix-approval-key'],
            'inventory.approvals.reject', 'inventory.counts.reject' => ['comment' => 'Recount please'],
            'inventory.qc.tests' => ['tests' => [['test' => 'pH', 'spec' => '3.6-3.9', 'result' => '3.7', 'status' => 'pass']]],
            'inventory.qc.release' => ['decision' => 'release_all', 'to_location_id' => $this->inventoryFixtures()['location']->id, 'idempotency_key' => 'matrix-qc-key'],
            'inventory.reports.write-down' => ['nrv' => []],
            'inventory.replenishment.production-orders' => ['rule_ids' => [0]],
            'inventory.warehouses.store' => ['code' => 'MTX', 'name' => 'Matrix warehouse'],
            'inventory.warehouses.update' => ['code' => 'MAIN', 'name' => 'Main warehouse', 'status' => 'active'],
            'inventory.locations.store' => ['warehouse_id' => $this->inventoryFixtures()['location']->warehouse_id, 'code' => 'MTX-1', 'name' => 'Matrix bin', 'type' => 'internal', 'is_bin' => true],
            'inventory.locations.update' => ['code' => 'STOCK', 'name' => 'Stock', 'type' => 'internal', 'is_bin' => false, 'is_quarantine' => false],
            'inventory.uoms.store' => ['category_id' => UomCategory::query()->where('name', 'Weight')->value('id'), 'name' => 'Gram', 'symbol' => 'g', 'ratio' => '0.001', 'rounding_precision' => 0],
            'inventory.uoms.update' => ['name' => 'Kilogram', 'symbol' => 'kg', 'ratio' => '1', 'rounding_precision' => 3, 'status' => 'active'],
            'inventory.conversions.store' => ['item_id' => $this->inventoryFixtures()['item']->id, 'uom_id' => Uom::query()->where('symbol', 'L')->value('id'), 'factor_to_base' => '12', 'is_purchase' => true],
            'inventory.conversions.update' => ['factor_to_base' => '24', 'is_sales' => true, 'barcode' => '4800000100015'],
            'inventory.categories.store' => ['name' => 'Matrix', 'code' => 'MTX'],
            'inventory.categories.update' => ['name' => 'Renamed', 'code' => 'MTX-2', 'status' => 'active'],
            'inventory.reason-codes.store' => ['code' => 'MTX', 'name' => 'Matrix reason', 'affects' => 'scrap'],
            'inventory.reason-codes.update' => ['code' => 'EXP', 'name' => 'Expired stock', 'affects' => 'scrap', 'status' => 'active'],
            'inventory.opening-balances.upload' => [
                'file' => UploadedFile::fake()->createWithContent('opening.csv', "sku,location_code,qty,unit_cost\n{$this->inventoryFixtures()['item']->sku},MAIN/STOCK,5,10\n"),
                'balance_date' => now()->toDateString(),
                'warehouse_id' => $this->inventoryFixtures()['location']->warehouse_id,
                'counter_account' => '3900',
            ],
            'manufacturing.boms.store', 'manufacturing.boms.update' => $this->bomPayload($name === 'manufacturing.boms.store'),
            'manufacturing.orders.store' => ['item_id' => $this->manufacturingFixtures()['product']->id, 'planned_qty' => '1', 'planned_date' => now()->toDateString(), 'source_location_id' => $this->inventoryFixtures()['location']->id, 'output_location_id' => $this->inventoryFixtures()['location']->id],
            'manufacturing.orders.output' => ['good_qty' => '1'],
            'manufacturing.orders.issue' => ['lines' => [['material_id' => 0, 'qty' => '0']]],
            'manufacturing.orders.return' => ['return_lines' => [['material_id' => 0, 'qty' => '0']]],
            'manufacturing.orders.hours' => ['operations' => [['id' => 0, 'actual_hours' => '0']]],
            'manufacturing.work-centers.store' => ['code' => 'WC-NEW', 'name' => 'New', 'cost_per_hour' => '1', 'overhead_per_hour' => '1', 'capacity_hours_per_day' => '8', 'efficiency_pct' => '100'],
            'manufacturing.work-centers.update' => ['code' => 'WC-M', 'name' => 'Renamed', 'capacity_hours_per_day' => '8', 'efficiency_pct' => '100'],
            'manufacturing.planning.run' => ['horizon_weeks' => 4, 'demand_source' => 'forecast_and_orders', 'warehouse_id' => $this->inventoryFixtures()['location']->warehouse_id],
            'manufacturing.planning.firm' => ['type' => 'make', 'ids' => [0]],
            'manufacturing.planning.forecasts.update' => ['item_id' => $this->manufacturingFixtures()['product']->id, 'weeks' => [['week_start' => now()->startOfWeek()->toDateString(), 'qty' => '5']]],
            'manufacturing.planning.items.update' => ['lead_time_days' => 7, 'safety_stock' => '0', 'lot_sizing' => 'lot_for_lot'],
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

    private function employeeScheduleUrl(string $name): string
    {
        $employee = Employee::factory()->create();
        $assignment = EmployeeScheduleAssignment::factory()->for($employee)->create();

        return route($name, [$employee, $assignment]);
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

    private ?ItemFamily $family = null;

    private function familyFixture(): ItemFamily
    {
        if ($this->family === null) {
            $this->inventoryFixtures();
            $settings = InventorySetting::current();
            $settings->features = [...$settings->featureMap(), Feature::Variants->value => true];
            $settings->save();
            $this->family = ItemFamily::factory()->create(['code' => 'MTX-FAM', 'base_uom_id' => $this->inventoryFixtures()['item']->base_uom_id]);
            $user = User::factory()->create();
            $service = app(ItemFamilyService::class);
            $size = $service->addAttribute($user, $this->family, 'Size');
            $service->addValue($user, $this->family, $size, 'Small');
        }

        return $this->family;
    }

    private function familyUrl(string $name): string
    {
        $family = $this->familyFixture();

        return match ($name) {
            'inventory.families.index', 'inventory.families.store' => route($name),
            'inventory.families.attributes.values.store' => route($name, [$family, $family->itemAttributes()->firstOrFail()]),
            default => route($name, $family),
        };
    }

    private function isPhaseTwo(string $name): bool
    {
        foreach (['inventory.counts.', 'inventory.approvals.', 'inventory.lots.', 'inventory.qc.', 'inventory.replenishment.', 'inventory.reports.'] as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function inventoryCount(): StockCount
    {
        return app(StockCountService::class)->create($this->inventoryFixtures()['clerk'], [
            'name' => 'Matrix count',
            'count_type' => 'cycle',
            'warehouse_id' => (int) $this->inventoryFixtures()['location']->warehouse_id,
        ]);
    }

    private function inventoryLot(): Lot
    {
        $item = Item::factory()->lotTracked()->create();

        return Lot::query()->create(['company_id' => $item->company_id, 'item_id' => $item->id, 'lot_no' => 'MATRIX-LOT', 'qc_status' => 'quarantine']);
    }

    private function spareLocation(): Location
    {
        $stock = $this->inventoryFixtures()['location'];

        return Location::query()->create(['company_id' => $stock->company_id, 'warehouse_id' => $stock->warehouse_id, 'code' => 'MAIN/SPARE', 'name' => 'Spare']);
    }

    private function conversion(): ItemUomConversion
    {
        $item = $this->inventoryFixtures()['item'];

        return ItemUomConversion::query()->create([
            'company_id' => $item->company_id,
            'item_id' => $item->id,
            'uom_id' => Uom::query()->where('symbol', 'kg')->value('id'),
            'factor_to_base' => '12',
        ]);
    }

    private function exportBatch(): JournalExportBatch
    {
        return JournalExportBatch::query()->create([
            'company_id' => Company::current()->id,
            'number' => 'JX-MATRIX-0001',
            'entry_count' => 0,
            'total' => '0',
            'exported_at' => now(),
        ]);
    }

    private function recostJob(): RecostJob
    {
        return RecostJob::query()->create([
            'company_id' => Company::current()->id,
            'number' => 'RCJ-MATRIX-'.(RecostJob::query()->count() + 1),
            'status' => 'preview',
            'trigger' => 'manual',
            'from_date' => now()->toDateString(),
            'maker_id' => User::factory()->create()->id,
        ]);
    }

    private function cleanImport(): OpeningBalanceImport
    {
        $fixtures = $this->inventoryFixtures();
        $import = new OpeningBalanceImport([
            'company_id' => $fixtures['item']->company_id,
            'file_name' => 'matrix.csv',
            'balance_date' => now()->toDateString(),
            'warehouse_id' => $fixtures['location']->warehouse_id,
        ]);
        $import->save();
        $path = tempnam(sys_get_temp_dir(), 'ob');
        file_put_contents((string) $path, "sku,location_code,qty,unit_cost\n{$fixtures['item']->sku},MAIN/STOCK,5,10\n");
        app(OpeningBalanceImporter::class)->read($import, (string) $path);
        app(OpeningBalanceImporter::class)->validate($import);
        @unlink((string) $path);

        return $import;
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
            $name === 'manufacturing.planning.items.update' => route($name, $fixtures['product']),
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
