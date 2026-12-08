<?php

namespace Tests\Feature\Inventory;

use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Exceptions\StockRuleException;
use App\Models\ActivityLog;
use App\Models\Item;
use App\Models\OpeningBalanceImport;
use App\Models\ReasonCode;
use App\Models\StockBalance;
use App\Models\StockDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Hardening of the Phase 1 setup screens found in QA: uploads, opening-balance separation of duties,
 * deactivated locations on documents and code uniqueness.
 */
class SetupHardeningTest extends TestCase
{
    use InventoryTestHelpers, LazilyRefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpInventory();
        $this->admin = User::factory()->admin()->create();
    }

    private function uploadRaw(string $content, ?User $user = null, string $name = 'ob.csv'): TestResponse
    {
        return $this->actingAs($user ?? $this->admin)->post(route('inventory.opening-balances.upload'), [
            'file' => UploadedFile::fake()->createWithContent($name, $content),
            'balance_date' => '2026-11-30',
            'warehouse_id' => $this->stock->warehouse_id,
            'counter_account' => '3900',
        ]);
    }

    private function latestImport(): OpeningBalanceImport
    {
        return OpeningBalanceImport::query()->latest('id')->firstOrFail();
    }

    public function test_the_error_report_neutralises_spreadsheet_formulas(): void
    {
        Item::factory()->create(['sku' => 'RM-0001']);
        $this->uploadRaw("sku,location_code,qty\n=HYPERLINK(\"http://evil\"),MAIN/RCV,5\n+SUM(A1),MAIN/RCV,5\n@cmd,MAIN/RCV,5\n-1+1,MAIN/RCV,5\n")->assertSessionHasNoErrors();

        $report = $this->get(route('inventory.opening-balances.errors', $this->latestImport()))->assertOk()->streamedContent();

        $this->assertStringContainsString("'=HYPERLINK", $report);
        $this->assertStringContainsString("'+SUM(A1)", $report);
        $this->assertStringContainsString("'@cmd", $report);
        $this->assertStringContainsString("'-1+1", $report);
        $this->assertDoesNotMatchRegularExpression('/(^|,|\n)"?[=+@]/', $report);
    }

    public function test_uploads_over_the_size_limit_or_of_the_wrong_type_are_refused(): void
    {
        $this->actingAs($this->admin);
        $payload = ['balance_date' => '2026-11-30', 'warehouse_id' => $this->stock->warehouse_id, 'counter_account' => '3900'];

        $this->post(route('inventory.opening-balances.upload'), $payload + ['file' => UploadedFile::fake()->create('big.csv', 5121, 'text/csv')])->assertSessionHasErrors('file');
        $this->post(route('inventory.opening-balances.upload'), $payload + ['file' => UploadedFile::fake()->createWithContent('sheet.xlsx', "sku,location_code,qty\nA,B,1\n")])->assertSessionHasErrors('file');
        $this->post(route('inventory.opening-balances.upload'), $payload + ['file' => UploadedFile::fake()->createWithContent('page.html.csv', "\x89PNG\r\n\x1a\n\0\0\0binary")])->assertSessionHasErrors('file');

        $this->assertSame(0, OpeningBalanceImport::query()->count());
    }

    public function test_bom_utf16_and_windows_1252_files_are_read(): void
    {
        Item::factory()->create(['sku' => 'RM-0001', 'average_cost' => '10']);

        // UTF-8 BOM in front of a quoted header.
        $this->uploadRaw("\xEF\xBB\xBF\"sku\",\"location_code\",\"qty\"\r\nRM-0001,MAIN/RCV,5\r\n")->assertSessionHasNoErrors();
        $this->assertSame(1, $this->latestImport()->stats['valid'] ?? null);

        // UTF-16 LE with BOM (Excel "Unicode text").
        $utf16 = "\xFF\xFE".mb_convert_encoding("sku,location_code,qty\nRM-0001,MAIN/RCV,7\n", 'UTF-16LE', 'UTF-8');
        $this->uploadRaw($utf16)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->latestImport()->stats['valid'] ?? null);

        // Windows-1252 text must not break the page: the sku is stored as valid UTF-8.
        $this->uploadRaw("sku,location_code,qty\nCaf\xE9-1,MAIN/RCV,5\n")->assertSessionHasNoErrors();
        $import = $this->latestImport();
        $this->assertSame('Café-1', $import->rows()->firstOrFail()->sku);
        $this->get(route('inventory.opening-balances.show', $import))->assertOk();
    }

    public function test_the_uploader_cannot_approve_the_opening_balance_someone_else_posted(): void
    {
        Item::factory()->create(['sku' => 'RM-0001', 'average_cost' => '10']);
        $uploader = $this->userWith(['inventory.settings.manage', 'inventory.documents.create', 'inventory.documents.view', 'inventory.adjustments.approve']);
        $poster = $this->userWith(['inventory.settings.manage', 'inventory.documents.create']);
        $approver = $this->userWith(['inventory.documents.view', 'inventory.adjustments.approve']);

        $this->uploadRaw("sku,location_code,qty,unit_cost\nRM-0001,MAIN/RCV,5,10\n", $uploader)->assertSessionHasNoErrors();
        $this->actingAs($poster)->post(route('inventory.opening-balances.post', $this->latestImport()))->assertSessionHasNoErrors();
        $document = StockDocument::query()->sole();
        $this->assertSame($poster->id, $document->created_by);

        $this->actingAs($uploader)->post(route('inventory.documents.approve', $document), ['idempotency_key' => 'k1'])->assertForbidden();
        $this->actingAs($poster)->post(route('inventory.documents.approve', $document), ['idempotency_key' => 'k2'])->assertForbidden();
        $this->assertSame(0, StockBalance::query()->count());

        $this->actingAs($approver)->post(route('inventory.documents.approve', $document), ['idempotency_key' => 'k3'])->assertSessionHasNoErrors();
        $this->assertSame('5.0000', StockBalance::query()->sole()->qty_on_hand);
    }

    public function test_a_location_deactivated_after_the_draft_cannot_receive_stock(): void
    {
        $item = Item::factory()->create();
        $draft = $this->draft(DocumentType::Receipt, [['item_id' => $item->id, 'qty' => '5', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->receiving->id, 'unit_cost' => '10']]);

        $this->actingAs($this->admin)->post(route('inventory.locations.deactivate', $this->receiving))->assertSessionHasNoErrors();
        $this->assertSame(RecordStatus::Archived, $this->receiving->refresh()->status);

        try {
            $this->postDocument($draft);
            $this->fail('Posting into a deactivated location must be refused.');
        } catch (StockRuleException $exception) {
            $this->assertStringContainsString('deactivated', $exception->getMessage());
        }

        $this->assertSame(0, StockBalance::query()->count());
        $this->assertTrue(ActivityLog::query()->where('event', 'location.deactivated')->exists());
    }

    public function test_codes_are_unique_regardless_of_case(): void
    {
        $this->actingAs($this->admin);

        $this->post(route('inventory.reason-codes.store'), ['code' => 'cnt', 'name' => 'Again', 'affects' => 'adjustment'])->assertSessionHasErrors('code');
        $this->post(route('inventory.reason-codes.store'), ['code' => 'bir ', 'name' => 'Again', 'affects' => 'scrap'])->assertSessionHasErrors('code');
        $this->assertSame(1, ReasonCode::query()->where('code', 'CNT')->count());

        $this->post(route('inventory.categories.store'), ['name' => 'One', 'code' => 'fg-a'])->assertSessionHasNoErrors();
        $this->post(route('inventory.categories.store'), ['name' => 'Two', 'code' => 'FG-A'])->assertSessionHasErrors('code');
        $this->post(route('inventory.categories.store'), ['name' => 'Three', 'code' => 'fg-A'])->assertSessionHasErrors('code');
    }
}
