<?php

/**
 * Test-only helper for ConcurrentSubcontractReceiptTest: runs in its own PHP process (its own DB connection) against
 * a shared SQLite file or MySQL schema (DB_CONNECTION / DB_DATABASE in the environment). Prints one JSON line.
 *
 *   php race-subcontract.php setup                                 → migrate, subcontract order of 10 with 20 RM sent
 *   php race-subcontract.php receive <order> <user> <key> <go> [hold-ms] [held-file] [wait-file]
 *        waits for <go>, optionally waits for <wait-file> (the other process is inside its transaction), receives
 *        5 finished goods with a fee of 75; with hold-ms it pauses right after reading the order row and touches
 *        <held-file>.
 */

use App\Inventory\DocumentService;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\ItemClass;
use App\Inventory\InventoryBootstrapper;
use App\Inventory\PostingService;
use App\Inventory\SubcontractorLocations;
use App\Manufacturing\BomService;
use App\Manufacturing\ProductionOrderService;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\Location;
use App\Models\ProductionOrder;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$waitFor = function (string $file): void {
    $deadline = microtime(true) + 30;

    while (! file_exists($file)) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException("Timed out waiting for {$file}.");
        }

        usleep(5000);
    }
};

try {
    if (($argv[1] ?? '') === 'setup') {
        Artisan::call('migrate', ['--force' => true]);
        app(InventoryBootstrapper::class)->ensureForCompany(Company::current());
        $settings = InventorySetting::current();
        $settings->features = [...$settings->featureMap(), Feature::Manufacturing->value => true];
        $settings->save();
        $stock = Location::query()->where('code', 'MAIN/STOCK')->firstOrFail();
        $planner = User::factory()->withRole('production_planner')->create();
        $fg = Item::factory()->create(['sku' => 'RACE-FG', 'item_class' => ItemClass::FinishedGood]);
        $rm = Item::factory()->create(['sku' => 'RACE-RM']);
        $boms = app(BomService::class);
        $bom = $boms->activate($boms->create($planner, [
            'item_id' => $fg->id,
            'output_qty' => '1',
            'output_uom_id' => $fg->base_uom_id,
            'lines' => [['component_item_id' => $rm->id, 'qty' => '2', 'uom_id' => $rm->base_uom_id, 'scrap_pct' => '0', 'consumption' => 'manual', 'is_phantom' => false]],
            'operations' => [],
        ]), $planner);
        $receipt = app(DocumentService::class)->createDraft($planner, DocumentType::Receipt, ['posting_date' => now()->toDateString(), 'lines' => [
            ['item_id' => $rm->id, 'qty' => '20', 'uom_id' => $rm->base_uom_id, 'to_location_id' => $stock->id, 'unit_cost' => '10'],
        ]]);
        app(PostingService::class)->post($receipt, $planner, 'race-setup');
        $sub = app(SubcontractorLocations::class)->forSupplier(501, 'RACE', 'Race Sewing');
        $orders = app(ProductionOrderService::class);
        $order = $orders->createSubcontract($planner, [
            'item_id' => $fg->id,
            'bom_id' => $bom->id,
            'planned_qty' => '10',
            'uom_id' => $fg->base_uom_id,
            'planned_date' => now()->toDateString(),
            'source_location_id' => $stock->id,
            'consume_location_id' => $sub->id,
            'output_location_id' => $stock->id,
            'purchase_order_line_id' => null,
            'external_unit_cost' => '15',
        ]);
        $orders->sendComponents($order, $planner, [['item_id' => $rm->id, 'qty' => '20', 'uom_id' => $rm->base_uom_id]], CarbonImmutable::today(), 'race-send');

        echo json_encode(['ok' => true, 'order' => $order->id, 'user' => $planner->id, 'rm' => $rm->id, 'fg' => $fg->id, 'sub' => $sub->id]), PHP_EOL;
        exit(0);
    }

    [, , $orderId, $userId, $key, $go] = $argv;
    $holdMs = (int) ($argv[6] ?? 0);
    $heldFile = $argv[7] ?? '';
    $waitFile = $argv[8] ?? '';

    if ($holdMs > 0) {
        $held = false;
        DB::listen(function (QueryExecuted $query) use (&$held, $holdMs, $heldFile): void {
            // Pause inside the receive transaction, right after it first reads (locks) the order row.
            if (! $held && DB::transactionLevel() > 0 && preg_match('/from [`"]?production_orders[`"]?/i', $query->sql) === 1) {
                $held = true;
                touch($heldFile);
                usleep($holdMs * 1000);
            }
        });
    }

    $waitFor($go);

    if ($waitFile !== '') {
        $waitFor($waitFile);
    }

    $document = app(ProductionOrderService::class)->receiveSubcontract(
        ProductionOrder::query()->findOrFail((int) $orderId),
        User::query()->findOrFail((int) $userId),
        ['good_qty' => '5', 'fee_amount' => '75', 'fee_credit_account' => '2110', 'date' => now()->toDateString(), 'idempotency_key' => $key],
    );
    echo json_encode(['ok' => true, 'document' => $document->id]), PHP_EOL;
} catch (Throwable $exception) {
    echo json_encode(['ok' => false, 'error' => $exception::class, 'message' => $exception->getMessage()]), PHP_EOL;
}
