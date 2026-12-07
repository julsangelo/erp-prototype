<?php

namespace Tests\Feature\Inventory;

use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\ItemClass;
use App\Inventory\Exports\BirInventoryWorkbook;
use App\Inventory\InventoryReportService;
use App\Inventory\PostingService;
use App\Inventory\ReplenishmentService;
use App\Models\Company;
use App\Models\InventoryJournalEntry;
use App\Models\Item;
use App\Models\ReorderRule;
use App\Models\StockDocument;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;
use ZipArchive;

class ReplenishmentAndReportsTest extends TestCase
{
    use InventoryTestHelpers, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpInventory();
    }

    private function receiveOn(Item $item, string $qty, string $cost, string $date): StockDocument
    {
        return $this->postDocument($this->draft(DocumentType::Receipt, [[
            'item_id' => $item->id, 'qty' => $qty, 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => $cost,
        ]], ['posting_date' => $date]));
    }

    public function test_suggestions_round_up_to_the_rule_multiple_only_below_the_minimum(): void
    {
        $this->assertSame('625', (string) ReplenishmentService::suggest('200', '800', '25', BigDecimal::of('180')));
        $this->assertSame('620', (string) ReplenishmentService::suggest('200', '800', '1', BigDecimal::of('180')));
        $this->assertSame('15600', (string) ReplenishmentService::suggest('6000', '18000', '1200', BigDecimal::of('2400')));
        $this->assertNull(ReplenishmentService::suggest('200', '800', '25', BigDecimal::of('200')));

        $buy = Item::factory()->create();
        $make = Item::factory()->create();
        $fine = Item::factory()->create();
        $this->receive($buy, '180', '1');
        $this->receive($fine, '500', '1');
        $this->draft(DocumentType::Receipt, [['item_id' => $make->id, 'qty' => '40', 'uom_id' => $make->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '1']]);

        foreach ([[$buy, 'purchase'], [$make, 'production'], [$fine, 'purchase']] as [$item, $by]) {
            ReorderRule::query()->create(['company_id' => $item->company_id, 'item_id' => $item->id, 'warehouse_id' => $this->stock->warehouse_id, 'min_qty' => 200, 'max_qty' => 800, 'multiple' => 25, 'replenish_by' => $by]);
        }

        $this->actingAs($this->clerk)->get(route('inventory.replenishment.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('inventory/replenishment/index')
                ->has('rows', 2)
                ->where('rows.0.sku', $buy->sku)
                ->where('rows.0.suggested', '625')
                ->where('rows.1.incoming', '40')
                ->where('rows.1.projected', '40')
                ->where('rows.1.suggested', '775')
                ->where('rows.1.source', 'make')
                ->where('sourceCounts', ['all' => 2, 'buy' => 1, 'make' => 1])
                // True only once the Purchasing module (PurchaseRequestService) is installed.
                ->where('can.purchase', class_exists('App\Purchasing\PurchaseRequestService'))
                ->where('navBadges.replen', 2));

        $this->actingAs($this->clerk)->get(route('inventory.replenishment.index', ['source' => 'make']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('rows', 1));
    }

    public function test_valuation_reports_the_stock_as_of_a_past_date_and_reconciles_the_gl(): void
    {
        $item = Item::factory()->create();
        $this->receiveOn($item, '10', '5', now()->subDays(10)->toDateString());
        $this->receiveOn($item, '10', '7', now()->subDays(2)->toDateString());

        $past = app(InventoryReportService::class)->valuation(now()->subDays(5)->toDateString(), null, 'category');
        $this->assertSame('50.0000', (string) $past['total']->toScale(4));

        $this->actingAs($this->manager)->get(route('inventory.reports.valuation', ['as_of' => now()->subDays(5)->toDateString()]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('inventory/reports/valuation')
                ->where('kpis.inventory_value', '50.00')
                ->where('kpis.gl_balance', '50.00')
                ->where('kpis.gl_matches', true));

        $this->actingAs($this->manager)->get(route('inventory.reports.valuation'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('kpis.inventory_value', '120.00')->where('nrvRows.0.unit_cost', '6.0000'));

        $this->actingAs($this->userWith(['inventory.reports.view']))->get(route('inventory.reports.valuation'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('kpis.inventory_value', null)->where('nrvRows', []));
    }

    public function test_the_nrv_write_down_posts_a_journal_without_a_stock_move_and_only_once(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '10', '6');
        $accountant = $this->userWith(['inventory.reports.view', 'inventory.costs.view', 'accounting.journals.post']);

        $this->actingAs($accountant)->post(route('inventory.reports.write-down'), ['nrv' => [['item_id' => $item->id, 'nrv' => '4.5']]])
            ->assertSessionHasNoErrors();

        $entry = InventoryJournalEntry::query()->where('credit_account', '1149')->firstOrFail();
        $this->assertSame('5195', $entry->debit_account);
        $this->assertSame('15.0000', $entry->amount);
        $this->assertNull($entry->stock_document_id);
        $this->assertNull($entry->stock_move_id);

        $this->actingAs($accountant)->post(route('inventory.reports.write-down'), ['nrv' => [['item_id' => $item->id, 'nrv' => '4.5']]])
            ->assertSessionHasErrors('nrv');
        $this->assertSame(1, InventoryJournalEntry::query()->where('credit_account', '1149')->count());
    }

    public function test_the_bir_list_maps_classes_to_tabs_and_totals_the_year(): void
    {
        $this->assertSame('rm', InventoryReportService::birClass(ItemClass::RawMaterial));
        $this->assertSame('fg', InventoryReportService::birClass(ItemClass::FinishedGood));
        $this->assertSame('fg', InventoryReportService::birClass(ItemClass::SemiFinished));
        $this->assertSame('supplies', InventoryReportService::birClass(ItemClass::Packaging));
        $this->assertSame('supplies', InventoryReportService::birClass(ItemClass::SparePart));

        $raw = Item::factory()->create(['item_class' => ItemClass::RawMaterial, 'sku' => 'RM-1']);
        $finished = Item::factory()->create(['item_class' => ItemClass::FinishedGood, 'sku' => 'FG-1']);
        $packaging = Item::factory()->create(['item_class' => ItemClass::Packaging, 'sku' => 'PK-1']);
        $this->receive($raw, '100', '2');
        $this->deliver($raw, '30');
        $this->receive($finished, '10', '25');
        $this->receive($packaging, '4', '0.5');

        $tabs = app(InventoryReportService::class)->birList((int) now()->year);
        $this->assertCount(1, $tabs['rm']);
        $this->assertCount(1, $tabs['fg']);
        $this->assertCount(1, $tabs['supplies']);
        $this->assertSame([], $tabs['wip']);
        $this->assertTrue($tabs['rm'][0]['in']->isEqualTo(100));
        $this->assertTrue($tabs['rm'][0]['out']->isEqualTo(30));
        $this->assertTrue($tabs['rm'][0]['closing']->isEqualTo(70));
        $this->assertSame('140.00', (string) $tabs['rm'][0]['total']);

        $this->actingAs($this->manager)->get(route('inventory.reports.bir', ['tab' => 'fg']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('inventory/reports/bir')
                ->where('rows.0.code', 'FG-1')
                ->where('rows.0.closing', '10')
                ->where('total', '250.00')
                ->where('tabs.0.count', 1)
                ->has('header.software'));
    }

    public function test_the_bir_export_is_an_xlsx_with_four_sheets(): void
    {
        $raw = Item::factory()->create(['item_class' => ItemClass::RawMaterial, 'sku' => 'RM-9', 'name' => 'Sugar & salt']);
        $formula = Item::factory()->create(['item_class' => ItemClass::RawMaterial, 'sku' => 'RM-A', 'name' => '=HYPERLINK("http://x","y")']);
        $this->receive($raw, '12', '3');
        $this->receive($formula, '2', '1.25');

        $response = $this->actingAs($this->manager)->get(route('inventory.reports.bir-export'));
        $response->assertOk()->assertDownload('bir-inventory-list-'.now()->year.'.xlsx');

        $path = tempnam(sys_get_temp_dir(), 'xlsx-test');
        $this->assertIsString($path);
        file_put_contents($path, $response->getFile()->getContent());
        $book = IOFactory::createReader('Xlsx')->load($path);
        unlink($path);

        $this->assertSame(['Raw materials', 'WIP', 'Finished goods', 'Supplies'], $book->getSheetNames());
        $sheet = $book->getSheet(0);
        $this->assertSame('Taxpayer', $sheet->getCell('A1')->getValue());
        $this->assertSame('Raw materials · year '.now()->year, $sheet->getCell('B7')->getValue());
        $this->assertSame('Item code', $sheet->getCell('A9')->getValue());
        $this->assertSame('Total cost', $sheet->getCell('I9')->getValue());

        $this->assertSame('RM-9', $sheet->getCell('A10')->getValue());
        $this->assertSame('Sugar & salt', $sheet->getCell('B10')->getValue());
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('E10')->getDataType());
        $this->assertEquals(12, $sheet->getCell('E10')->getValue());
        $this->assertEquals(12, $sheet->getCell('G10')->getValue());
        $this->assertEquals(3, $sheet->getCell('H10')->getValue());
        $this->assertEquals(36, $sheet->getCell('I10')->getValue());
        $this->assertSame(BirInventoryWorkbook::QTY_FORMAT, $sheet->getStyle('E10')->getNumberFormat()->getFormatCode());
        $this->assertSame(BirInventoryWorkbook::UNIT_COST_FORMAT, $sheet->getStyle('H10')->getNumberFormat()->getFormatCode());
        $this->assertSame(BirInventoryWorkbook::MONEY_FORMAT, $sheet->getStyle('I10')->getNumberFormat()->getFormatCode());

        // Text that looks like a formula stays text.
        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('B11')->getDataType());
        $this->assertSame('=HYPERLINK("http://x","y")', $sheet->getCell('B11')->getValue());
        $this->assertEquals(2, $sheet->getCell('G11')->getValue());

        $this->assertSame('Total', $sheet->getCell('A12')->getValue());
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('I12')->getDataType());
        $this->assertEqualsWithDelta(38.5, $sheet->getCell('I12')->getValue(), 0.001);
        $this->assertSame('Total', $book->getSheet(3)->getCell('A10')->getValue());
        $book->disconnectWorksheets();
    }

    public function test_the_bir_export_leaves_costs_out_without_the_cost_permission(): void
    {
        $raw = Item::factory()->create(['item_class' => ItemClass::RawMaterial, 'sku' => 'RM-9']);
        $this->receive($raw, '12', '3');

        $response = $this->actingAs($this->userWith(['inventory.reports.view']))->get(route('inventory.reports.bir-export'))->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'xlsx-test');
        $this->assertIsString($path);
        file_put_contents($path, $response->getFile()->getContent());
        $sheet = IOFactory::createReader('Xlsx')->load($path)->getSheet(0);
        unlink($path);

        $this->assertEquals(12, $sheet->getCell('G10')->getValue());
        $this->assertNull($sheet->getCell('H10')->getValue());
        $this->assertNull($sheet->getCell('I10')->getValue());
        $this->assertNull($sheet->getCell('I11')->getValue());
    }

    public function test_the_bir_sworn_declaration_is_a_docx_with_the_taxpayer_and_totals(): void
    {
        Company::current()->update(['name' => 'Acme & Sons Foods', 'tin' => '123-456-789-00000', 'branch_code' => '00002', 'address' => '12 Rizal Ave, Makati']);
        $raw = Item::factory()->create(['item_class' => ItemClass::RawMaterial]);
        $finished = Item::factory()->create(['item_class' => ItemClass::FinishedGood]);
        $this->receive($raw, '1000', '2.5');
        $this->receive($finished, '10', '25');
        $year = (int) now()->year;

        $response = $this->actingAs($this->manager)->get(route('inventory.reports.bir-declaration', ['year' => $year]));
        $response->assertOk()->assertDownload("bir-sworn-declaration-{$year}.docx");
        $this->assertSame('application/vnd.openxmlformats-officedocument.wordprocessingml.document', $response->headers->get('Content-Type'));

        $text = $this->docxText($response->getFile()->getContent());
        $this->assertStringContainsString('SWORN DECLARATION', $text);
        $this->assertStringContainsString('Acme & Sons Foods', $text);
        $this->assertStringContainsString('123-456-789-00000', $text);
        $this->assertStringContainsString('00002', $text);
        $this->assertStringContainsString('12 Rizal Ave, Makati', $text);
        $this->assertStringContainsString("31 December {$year}", $text);
        $this->assertStringContainsString('true and correct', $text);
        $this->assertStringContainsString('2,500.00', $text);
        $this->assertStringContainsString('250.00', $text);
        $this->assertStringContainsString('Grand total', $text);
        $this->assertStringContainsString('2,750.00', $text);
        $this->assertStringContainsString('NOTARY PUBLIC', $text);
        $this->assertStringContainsString('Taxpayer / Authorized representative', $text);
    }

    public function test_the_bir_sworn_declaration_leaves_amounts_blank_without_the_cost_permission(): void
    {
        $raw = Item::factory()->create(['item_class' => ItemClass::RawMaterial]);
        $this->receive($raw, '1000', '2.5');

        $response = $this->actingAs($this->userWith(['inventory.reports.view']))->get(route('inventory.reports.bir-declaration'))->assertOk();
        $text = $this->docxText($response->getFile()->getContent());

        $this->assertStringContainsString('Grand total', $text);
        $this->assertStringNotContainsString('2,500.00', $text);
    }

    /** Plain text of word/document.xml. */
    private function docxText(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'docx-test');
        $this->assertIsString($path);
        file_put_contents($path, $contents);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        unlink($path);
        $this->assertNotFalse(simplexml_load_string($xml));

        return html_entity_decode(strip_tags(str_replace('</w:p>', "</w:p>\n", $xml)), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    public function test_the_inventory_book_lists_posted_moves_with_reversals_as_their_own_lines(): void
    {
        $item = Item::factory()->create(['sku' => 'BK-1']);
        $this->receive($item, '10', '4');
        $delivery = $this->deliver($item, '3');
        $reversal = app(PostingService::class)->reverse($delivery, $this->manager, (string) Str::uuid());
        $this->draft(DocumentType::Receipt, [['item_id' => $item->id, 'qty' => '99', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '1']]);

        $this->actingAs($this->manager)->get(route('inventory.reports.book'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('inventory/reports/book')
                ->has('lines.data', 3)
                ->where('lines.data.1.qty_out', '3')
                ->where('lines.data.2.reference', $reversal->number)
                ->where('lines.data.2.qty_in', '3')
                ->where('lines.data.2.is_reversal', true)
                ->where('lines.data.2.description', "Reversal of {$delivery->number}")
                ->where('lines.data.2.amount', '12.00'));

        $csv = $this->actingAs($this->manager)->get(route('inventory.reports.book-export'));
        $csv->assertOk();
        $content = $csv->streamedContent();
        $this->assertStringContainsString($reversal->number, $content);
        $this->assertSame(3, substr_count($content, 'BK-1'));
    }
}
