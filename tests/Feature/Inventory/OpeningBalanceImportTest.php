<?php

namespace Tests\Feature\Inventory;

use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\OpeningBalanceStatus;
use App\Models\ActivityLog;
use App\Models\Item;
use App\Models\Location;
use App\Models\OpeningBalanceImport;
use App\Models\StockDocument;
use App\Models\StockMove;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;
use ZipArchive;

/**
 * Settings › Opening balances: Upload CSV → Validate → Review → Post.
 */
class OpeningBalanceImportTest extends TestCase
{
    use InventoryTestHelpers, LazilyRefreshDatabase;

    private User $admin;

    private Item $plain;

    private Item $lotted;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpInventory();
        $this->admin = User::factory()->admin()->create();
        $this->plain = Item::factory()->create(['sku' => 'RM-0001', 'average_cost' => '10']);
        $this->lotted = Item::factory()->lotTracked(true)->create(['sku' => 'FG-1001']);
    }

    /** @param  list<string>  $lines */
    private function upload(array $lines, ?User $user = null, string $date = '2026-11-30'): TestResponse
    {
        $csv = "sku,location_code,lot_no,expiry_date,qty,uom,unit_cost\n".implode("\n", $lines)."\n";

        return $this->actingAs($user ?? $this->admin)->post(route('inventory.opening-balances.upload'), [
            'file' => UploadedFile::fake()->createWithContent('opening-balances.csv', $csv),
            'balance_date' => $date,
            'warehouse_id' => $this->stock->warehouse_id,
            'counter_account' => '3900',
        ]);
    }

    /**
     * Upload an .xlsx built from $rows (header first) on the first sheet; $prepare may touch the workbook first.
     *
     * @param  list<list<string|int|float|null>>  $rows
     * @param  (callable(Spreadsheet): void)|null  $prepare
     */
    private function uploadXlsx(array $rows, ?callable $prepare = null, bool $saveResults = true): TestResponse
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();

        foreach ($rows as $r => $row) {
            foreach ($row as $c => $value) {
                if ($value !== null) {
                    $sheet->setCellValue([$c + 1, $r + 1], $value);
                }
            }
        }

        if ($prepare !== null) {
            $prepare($book);
        }

        $path = tempnam(sys_get_temp_dir(), 'ob-xlsx');
        $this->assertIsString($path);
        $writer = new Xlsx($book);
        $writer->setPreCalculateFormulas($saveResults);
        $writer->save($path);
        $contents = (string) file_get_contents($path);
        unlink($path);

        return $this->actingAs($this->admin)->post(route('inventory.opening-balances.upload'), [
            'file' => UploadedFile::fake()->createWithContent('opening-balances.xlsx', $contents),
            'balance_date' => '2026-11-30',
            'warehouse_id' => $this->stock->warehouse_id,
            'counter_account' => '3900',
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function storedRows(OpeningBalanceImport $import): array
    {
        return $import->rows()->orderBy('row_no')->get(['row_no', 'sku', 'location_code', 'lot_no', 'expiry_date', 'qty', 'uom', 'unit_cost'])
            ->map(fn ($row): array => [
                'row_no' => $row->row_no,
                'sku' => $row->sku,
                'location_code' => $row->location_code,
                'lot_no' => $row->lot_no,
                'expiry_date' => $row->getRawOriginal('expiry_date'),
                'qty' => $row->getRawOriginal('qty'),
                'uom' => $row->uom,
                'unit_cost' => $row->getRawOriginal('unit_cost'),
            ])->all();
    }

    private function latestImport(): OpeningBalanceImport
    {
        return OpeningBalanceImport::query()->latest('id')->firstOrFail();
    }

    public function test_the_wizard_starts_with_the_upload_step_and_offers_the_template(): void
    {
        $this->actingAs($this->admin)->get(route('inventory.opening-balances.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('inventory/setup/opening-balances')
                ->has('imports', 0)
                ->has('warehouses', 1)
                ->where('counterAccounts.0.value', '3900')
                ->where('defaults.counter_account', '3900')
                ->where('columns', ['sku', 'location_code', 'lot_no', 'expiry_date', 'qty', 'uom', 'unit_cost']));

        $response = $this->get(route('inventory.opening-balances.template'))->assertOk()->assertDownload('opening-balance-template.csv');
        $this->assertSame("sku,location_code,lot_no,expiry_date,qty,uom,unit_cost\n", $response->streamedContent());
    }

    public function test_errors_block_posting_and_warnings_do_not(): void
    {
        Location::query()->create(['company_id' => $this->stock->company_id, 'warehouse_id' => $this->stock->warehouse_id, 'parent_id' => $this->stock->id, 'code' => 'MAIN/STOCK/A-01', 'name' => 'A-01', 'is_bin' => true]);

        $this->upload([
            'RM-0001,MAIN/RCV,,,100,,12',              // 2 valid
            'RM-004,MAIN/RCV,,,5,,1',                  // 3 unknown SKU
            'RM-0001,NOPE/X,,,5,,1',                   // 4 unknown location
            'RM-0001,MAIN/RCV,,,5,box,1',              // 5 unknown unit
            'RM-0001,MAIN/RCV,,,5,kg,1',               // 6 no conversion
            'FG-1001,MAIN/RCV,,2027-01-01,5,,1',       // 7 lot missing
            'FG-1001,MAIN/RCV,L-1,,5,,1',              // 8 expiry missing
            'RM-0001,MAIN/RCV,,,0,,1',                 // 9 qty zero
            'RM-0001,MAIN/RCV,,,7,,12',                // 10 duplicate of row 2
            'RM-0001,MAIN/STOCK,,,5,,1',               // 11 location has bins
            'FG-1001,MAIN/RCV,L-2,2026-10-31,5,,50',   // 12 warning: expiry before balance date
            'RM-0001,MAIN/STOCK/A-01,,,5,,48',         // 13 warning: cost > 4x average
        ])->assertSessionHasNoErrors()->assertRedirect();

        $import = $this->latestImport();
        $this->assertSame(OpeningBalanceStatus::Validated, $import->status);
        $this->assertSame(12, $import->stats['rows'] ?? null);
        $this->assertSame(9, $import->stats['errors'] ?? null);
        $this->assertSame(3, $import->stats['valid'] ?? null);
        $this->assertSame(2, $import->stats['warnings'] ?? null);

        $issues = $import->rows()->get()->mapWithKeys(fn ($row) => [$row->row_no => collect($row->issues ?? [])->map(fn ($issue) => $issue['level'].':'.$issue['column'].':'.$issue['message'])->all()]);
        $this->assertSame([], $issues[2]);
        $this->assertSame(['error:sku:Item not found.'], $issues[3]);
        $this->assertSame(['error:location_code:Location not found.'], $issues[4]);
        $this->assertSame(['error:uom:Unit not found.'], $issues[5]);
        $this->assertSame(['error:uom:Unit "kg" has no conversion for this item.'], $issues[6]);
        $this->assertSame(['error:lot_no:Required: item is lot-tracked.'], $issues[7]);
        $this->assertSame(['error:expiry_date:Required: item has an expiry date.'], $issues[8]);
        $this->assertSame(['error:qty:Quantity must be a number greater than zero.'], $issues[9]);
        $this->assertSame(['error:sku:Duplicate of row 2 (same item, location and lot).'], $issues[10]);
        $this->assertSame(['error:location_code:Bin needed: location has bins.'], $issues[11]);
        $this->assertSame(['warning:expiry_date:Expiry is before the balance date.'], $issues[12]);
        $this->assertStringStartsWith('warning:unit_cost:Cost is more than 4×', $issues[13][0] ?? '');

        $this->get(route('inventory.opening-balances.show', $import))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('inventory/setup/opening-balance-show')
                ->where('import.status', 'validated')
                ->where('import.document', null)
                ->where('stats.rows', 12)
                ->where('stats.errors', 9)
                ->where('stats.warnings', 2)
                ->where('stats.total_value', '1,690.00')
                ->where('issueCount', 11)
                ->where('issues.0.level', 'error')
                ->where('issues.0.row_no', 3)
                ->where('issues.0.value', 'RM-004')
                ->has('preview', 3)
                ->where('preview.0.qty', '100 pcs')
                ->where('can.post', false));

        $report = $this->get(route('inventory.opening-balances.errors', $import))->assertOk()->assertDownload()->streamedContent();
        $this->assertStringContainsString('row,sku,column,level,issue,value', $report);
        $this->assertStringContainsString('3,RM-004,sku,error,"Item not found.",RM-004', $report);

        $this->post(route('inventory.opening-balances.post', $import))->assertSessionHasErrors('import');
        $this->assertSame(0, StockDocument::query()->count());
        $this->assertNull($import->refresh()->document_id);
    }

    public function test_a_clean_file_posts_one_opening_balance_document_waiting_for_approval(): void
    {
        $this->upload([
            'rm-0001,main/rcv,,,"1,500",PCS,12.5',
            'FG-1001,MAIN/STOCK,L-1,2027-06-30,24,,23',
            'FG-1001,MAIN/STOCK,L-2,2026-10-31,10,,23',
        ])->assertSessionHasNoErrors();
        $import = $this->latestImport();
        $this->assertSame(0, $import->stats['errors'] ?? null);
        $this->assertSame(1, $import->stats['warnings'] ?? null);

        $this->get(route('inventory.opening-balances.show', $import))->assertInertia(fn (AssertableInertia $page) => $page->where('can.post', true));

        $this->post(route('inventory.opening-balances.post', $import))
            ->assertRedirect(route('inventory.opening-balances.show', $import))
            ->assertSessionHasNoErrors();

        $document = StockDocument::query()->sole();
        $this->assertSame(DocumentType::OpeningBalance, $document->doc_type);
        $this->assertSame(DocumentStatus::ForApproval, $document->status);
        $this->assertStringStartsWith('OB-2026-', $document->number);
        $this->assertSame('2026-11-30', $document->posting_date->toDateString());
        $this->assertSame(3, $document->lines()->count());
        $this->assertSame('1500.0000', $document->lines()->where('item_id', $this->plain->id)->value('qty_base'));
        $this->assertSame(0, StockMove::query()->count(), 'Nothing moves until the document is approved.');

        $import->refresh();
        $this->assertSame(OpeningBalanceStatus::Posted, $import->status);
        $this->assertSame($document->id, $import->document_id);
        $log = ActivityLog::query()->where('event', 'opening_balance.posted')->firstOrFail();
        $this->assertSame('validated', $log->properties['before']['status'] ?? null);
        $this->assertSame('posted', $log->properties['after']['status'] ?? null);
        $this->assertSame($document->number, $log->properties['after']['document_number'] ?? null);
        $this->assertTrue(ActivityLog::query()->where('event', 'opening_balance.uploaded')->exists());

        $this->get(route('inventory.opening-balances.show', $import))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('import.status', 'posted')
            ->where('import.document.number', $document->number)
            ->where('import.document.status', 'for_approval')
            ->where('can.post', false));

        $this->post(route('inventory.opening-balances.post', $import))->assertSessionHasErrors('import');
        $this->assertSame(1, StockDocument::query()->count());
    }

    public function test_posting_needs_the_document_key_on_top_of_the_settings_key(): void
    {
        $settingsOnly = $this->userWith(['inventory.settings.manage']);
        $this->upload(['RM-0001,MAIN/RCV,,,5,,10'], $settingsOnly)->assertSessionHasNoErrors();
        $import = $this->latestImport();

        $this->actingAs($settingsOnly)->get(route('inventory.opening-balances.show', $import))->assertInertia(fn (AssertableInertia $page) => $page->where('can.post', false));
        $this->actingAs($settingsOnly)->post(route('inventory.opening-balances.post', $import))->assertForbidden();
        $this->actingAs($this->userWith(['inventory.documents.create']))->post(route('inventory.opening-balances.post', $import))->assertForbidden();
        $this->assertSame(0, StockDocument::query()->count());
    }

    public function test_the_upload_itself_is_validated(): void
    {
        $this->actingAs($this->admin);

        $this->post(route('inventory.opening-balances.upload'), ['balance_date' => '2026-11-30', 'warehouse_id' => $this->stock->warehouse_id, 'counter_account' => '3900'])
            ->assertSessionHasErrors('file');
        $this->upload(['RM-0001,MAIN/RCV,,,5,,10'], date: now()->addDay()->toDateString())->assertSessionHasErrors('balance_date');
        $this->post(route('inventory.opening-balances.upload'), [
            'file' => UploadedFile::fake()->createWithContent('wrong.csv', "item,quantity\nRM-0001,5\n"),
            'balance_date' => '2026-11-30',
            'warehouse_id' => $this->stock->warehouse_id,
            'counter_account' => '3900',
        ])->assertSessionHasErrors('file');
        $this->post(route('inventory.opening-balances.upload'), [
            'file' => UploadedFile::fake()->createWithContent('empty.csv', "sku,location_code,qty\n"),
            'balance_date' => '2026-11-30',
            'warehouse_id' => $this->stock->warehouse_id,
            'counter_account' => '3900',
        ])->assertSessionHasErrors('file');

        $this->assertSame(0, OpeningBalanceImport::query()->count());
    }

    public function test_rows_outside_the_selected_warehouse_are_errors(): void
    {
        $this->actingAs($this->admin)->post(route('inventory.warehouses.store'), ['code' => 'CEB', 'name' => 'Cebu']);
        $cebu = Warehouse::query()->where('code', 'CEB')->firstOrFail();
        Location::query()->create(['company_id' => $cebu->company_id, 'warehouse_id' => $cebu->id, 'code' => 'CEB/STK', 'name' => 'Stock']);

        $this->upload(['RM-0001,CEB/STK,,,5,,10', 'RM-0001,V/SUP,,,5,,10'])->assertSessionHasNoErrors();
        $issues = $this->latestImport()->rows()->get()->map(fn ($row) => $row->issues[0]['message'] ?? null)->all();

        $this->assertSame(['Location is not in the selected warehouse.', 'Location not found.'], $issues);
    }

    public function test_an_xlsx_file_reads_like_the_csv_and_posts_the_same_document(): void
    {
        $this->upload([
            'rm-0001,main/rcv,,,1500,PCS,12.5',
            'FG-1001,MAIN/STOCK,L-1,2027-06-30,24,,23',
            'FG-1001,MAIN/STOCK,L-2,2026-10-31,10,,23',
        ])->assertSessionHasNoErrors();
        $csv = $this->latestImport();

        $this->uploadXlsx([
            [' SKU ', 'Location_Code', 'LOT_NO', 'Expiry_Date ', 'Qty', 'UoM', 'Unit_Cost', 'Notes'],
            ['rm-0001', 'main/rcv', null, null, 1500, 'PCS', 12.5, 'ignored column'],
            ['FG-1001', 'MAIN/STOCK', 'L-1', null, 24, null, 23],
            ['FG-1001', 'MAIN/STOCK', 'L-2', '2026-10-31', 10, null, 23],
        ], function (Spreadsheet $book): void {
            // A real Excel date (serial number + date format) and a second sheet that must be ignored.
            $sheet = $book->getActiveSheet();
            $sheet->setCellValue('D3', ExcelDate::PHPToExcel('2027-06-30'));
            $sheet->getStyle('D3')->getNumberFormat()->setFormatCode('yyyy-mm-dd');
            $book->createSheet()->fromArray([['sku', 'location_code', 'qty'], ['RM-0001', 'MAIN/RCV', 999]]);
        })->assertSessionHasNoErrors();
        $xlsx = $this->latestImport();

        $this->assertNotSame($csv->id, $xlsx->id);
        $this->assertSame('opening-balances.xlsx', $xlsx->file_name);
        $this->assertSame($this->storedRows($csv), $this->storedRows($xlsx));
        $this->assertSame($csv->stats, $xlsx->stats);
        $this->assertSame(0, $xlsx->stats['errors'] ?? null);

        $this->post(route('inventory.opening-balances.post', $xlsx))->assertSessionHasNoErrors();
        $document = StockDocument::query()->sole();
        $this->assertSame(DocumentType::OpeningBalance, $document->doc_type);
        $this->assertSame(DocumentStatus::ForApproval, $document->status);
        $this->assertSame(3, $document->lines()->count());
        $this->assertSame('1500.0000', $document->lines()->where('item_id', $this->plain->id)->value('qty_base'));
        $this->assertSame(OpeningBalanceStatus::Posted, $xlsx->refresh()->status);
    }

    public function test_an_xlsx_with_a_bad_header_or_no_workbook_is_rejected(): void
    {
        $this->uploadXlsx([['item', 'quantity'], ['RM-0001', 5]])
            ->assertSessionHasErrors(['file' => 'Missing column(s): sku, location_code, qty. Start from the template.']);
        $this->uploadXlsx([[null], ['sku', 'location_code', 'qty'], ['RM-0001', 'MAIN/RCV', 5]])
            ->assertSessionHasErrors(['file' => 'The file is empty. Start from the template.']);
        $this->uploadXlsx([['sku', 'location_code', 'qty']])
            ->assertSessionHasErrors(['file' => 'The file has no rows below the header.']);

        $zip = tempnam(sys_get_temp_dir(), 'ob-zip');
        $this->assertIsString($zip);
        $archive = new ZipArchive;
        $archive->open($zip, ZipArchive::OVERWRITE);
        $archive->addFromString('hello.txt', 'not a workbook');
        $archive->close();
        $this->actingAs($this->admin)->post(route('inventory.opening-balances.upload'), [
            'file' => UploadedFile::fake()->createWithContent('opening-balances.xlsx', (string) file_get_contents($zip)),
            'balance_date' => '2026-11-30',
            'warehouse_id' => $this->stock->warehouse_id,
            'counter_account' => '3900',
        ])->assertSessionHasErrors('file');
        unlink($zip);

        $this->assertSame(0, OpeningBalanceImport::query()->count());
    }

    public function test_xlsx_formulas_are_read_as_their_saved_result_and_never_evaluated(): void
    {
        $this->uploadXlsx([
            ['sku', 'location_code', 'qty', 'unit_cost'],
            ['RM-0001', 'MAIN/RCV', '=4*3', '=10/4'],
            ['=UPPER("fg-1001")', 'MAIN/STOCK', 5, 23],
        ])->assertSessionHasNoErrors();
        $rows = $this->latestImport()->rows()->orderBy('row_no')->get();
        $this->assertSame('12', $rows[0]->qty);
        $this->assertSame('2.5', $rows[0]->unit_cost);
        $this->assertSame('FG-1001', $rows[1]->sku);

        // Without a saved result the formula is refused rather than evaluated on the server.
        $this->uploadXlsx([
            ['sku', 'location_code', 'qty'],
            ['RM-0001', 'MAIN/RCV', '=4*3'],
        ], saveResults: false)->assertSessionHasErrors(['file' => 'Cell C2 has a formula without a saved result. Open the file in Excel and save it, or paste the values.']);
        $this->assertSame(1, OpeningBalanceImport::query()->count());
    }
}
