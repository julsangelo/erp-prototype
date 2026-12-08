<?php

/**
 * Test-only helper for ConcurrentPostingTest: runs in its own PHP process (its own DB connection) against a
 * shared SQLite file or MySQL schema (DB_CONNECTION / DB_DATABASE in the environment). Prints one JSON line.
 *
 *   php race-post.php setup                                   → migrate, receive 5 units, two delivery drafts of 5
 *   php race-post.php post <doc> <user> <key> <go> [hold-ms] [held-file] [wait-file]
 *        waits for <go>, optionally waits for <wait-file> (the other process is inside its transaction),
 *        posts; with hold-ms it pauses right after reading the locked balance rows and touches <held-file>.
 */

use App\Inventory\DocumentService;
use App\Inventory\Enums\DocumentType;
use App\Inventory\InventoryBootstrapper;
use App\Inventory\PostingService;
use App\Models\Company;
use App\Models\Item;
use App\Models\Location;
use App\Models\StockDocument;
use App\Models\User;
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
        $stock = Location::query()->where('code', 'MAIN/STOCK')->firstOrFail();
        $first = User::factory()->withRole('warehouse_clerk')->create();
        $second = User::factory()->withRole('warehouse_clerk')->create();
        $item = Item::factory()->create(['sku' => 'RACE-1']);
        $documents = app(DocumentService::class);
        $posting = app(PostingService::class);
        $line = ['item_id' => $item->id, 'qty' => '5', 'uom_id' => $item->base_uom_id];
        $receipt = $documents->createDraft($first, DocumentType::Receipt, ['posting_date' => now()->toDateString(), 'lines' => [
            [...$line, 'to_location_id' => $stock->id, 'unit_cost' => '10'],
        ]]);
        $posting->post($receipt, $first, 'race-setup');
        $drafts = [];

        foreach ([$first, $second] as $user) {
            $drafts[] = $documents->createDraft($user, DocumentType::Delivery, ['posting_date' => now()->toDateString(), 'lines' => [
                [...$line, 'from_location_id' => $stock->id],
            ]])->id;
        }

        echo json_encode(['ok' => true, 'item' => $item->id, 'location' => $stock->id, 'documents' => $drafts, 'users' => [$first->id, $second->id]]), PHP_EOL;
        exit(0);
    }

    [, , $documentId, $userId, $key, $go] = $argv;
    $holdMs = (int) ($argv[6] ?? 0);
    $heldFile = $argv[7] ?? '';
    $waitFile = $argv[8] ?? '';

    if ($holdMs > 0) {
        $held = false;
        DB::listen(function (QueryExecuted $query) use (&$held, $holdMs, $heldFile): void {
            // Pause inside the posting transaction, right after it first reads the balance rows.
            // Grammar-agnostic: SQLite quotes "stock_balances", MySQL `stock_balances`.
            if (! $held && DB::transactionLevel() > 0 && preg_match('/from [`"]?stock_balances[`"]?/i', $query->sql) === 1) {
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

    $document = StockDocument::query()->findOrFail((int) $documentId);
    $result = app(PostingService::class)->post($document, User::query()->findOrFail((int) $userId), $key);
    echo json_encode(['ok' => true, 'status' => $result->status->value]), PHP_EOL;
} catch (Throwable $exception) {
    echo json_encode(['ok' => false, 'error' => $exception::class, 'message' => $exception->getMessage()]), PHP_EOL;
}
