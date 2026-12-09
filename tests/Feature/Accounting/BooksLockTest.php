<?php

namespace Tests\Feature\Accounting;

use App\Accounting\AccountingException;
use App\Accounting\BooksLock;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\ItemClass;
use App\Inventory\Enums\JournalStatus;
use App\Inventory\Exceptions\InventoryException;
use App\Models\Company;
use App\Models\InventoryJournalEntry;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\PurchaseJournalEntry;
use App\Models\User;
use App\Purchasing\PurchaseJournal;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Manufacturing\ManufacturingTestHelpers;
use Tests\TestCase;

class BooksLockTest extends TestCase
{
    use LazilyRefreshDatabase;
    use ManufacturingTestHelpers;

    private BooksLock $books;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpManufacturing();
        $this->books = app(BooksLock::class);
        $this->admin = User::factory()->withRole('admin')->create();
    }

    private function frozen(): ?string
    {
        $value = DB::table('inventory_settings')->where('company_id', Company::current()->id)->value('stock_frozen_until');

        return is_string($value) ? substr($value, 0, 10) : null;
    }

    private function message(CarbonImmutable $until): string
    {
        return "The books are closed up to {$until->format('d M Y')}. Post in an open period.";
    }

    public function test_the_lock_answers_closed_open_and_first_open_date(): void
    {
        $this->assertNull($this->books->firstOpenDate());
        $this->assertFalse($this->books->isClosed(CarbonImmutable::parse('2000-01-01')));
        $this->books->assertOpen(CarbonImmutable::parse('2000-01-01'));

        $until = CarbonImmutable::today()->subDays(5);
        $this->books->closeUntil($until, $this->admin);

        $this->assertTrue($this->books->isClosed($until));
        $this->assertFalse($this->books->isClosed($until->addDay()));
        $this->assertSame($until->addDay()->toDateString(), $this->books->firstOpenDate()?->toDateString());

        try {
            $this->books->assertOpen($until->subMonth());
            $this->fail('A closed date must be refused.');
        } catch (AccountingException $exception) {
            $this->assertSame($this->message($until), $exception->getMessage());
        }
    }

    public function test_closing_the_books_moves_the_stock_freeze_forward_only(): void
    {
        $settings = InventorySetting::current();
        $settings->stock_frozen_until = CarbonImmutable::today()->subDays(20);
        $settings->save();

        $until = CarbonImmutable::today()->subDays(10);
        $this->assertTrue($this->books->closeUntil($until, $this->admin));
        $this->assertSame($until->toDateString(), $this->frozen());

        // A later stock freeze stays.
        $settings = InventorySetting::current();
        $settings->stock_frozen_until = CarbonImmutable::today()->subDays(2);
        $settings->save();
        $this->assertFalse($this->books->closeUntil(CarbonImmutable::today()->subDays(8), $this->admin));
        $this->assertSame(CarbonImmutable::today()->subDays(2)->toDateString(), $this->frozen());

        // Reopening leaves the stock freeze alone.
        $this->assertFalse($this->books->closeUntil(null, $this->admin));
        $this->assertNull($this->books->firstOpenDate());
        $this->assertSame(CarbonImmutable::today()->subDays(2)->toDateString(), $this->frozen());
    }

    public function test_inventory_posting_respects_the_lock_even_with_back_dating_permission(): void
    {
        $item = Item::factory()->create();
        $until = CarbonImmutable::today()->subDays(3);
        $this->books->closeUntil($until, $this->admin);
        // Back-dating lifts the stock freeze, never closed books.
        $backdater = $this->userWith(['inventory.documents.post', 'inventory.backdate', 'inventory.costs.view']);
        $draft = $this->draft(DocumentType::Receipt, [[
            'item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '10',
        ]], ['posting_date' => $until->toDateString()]);

        try {
            $this->postDocument($draft, $backdater);
            $this->fail('Posting into closed books must be refused.');
        } catch (InventoryException $exception) {
            $this->assertSame($this->message($until), $exception->getMessage());
        }

        $this->assertSame(0, InventoryJournalEntry::query()->count());
    }

    public function test_purchase_journals_respect_the_lock(): void
    {
        $until = CarbonImmutable::today()->subDays(3);
        $this->books->closeUntil($until, $this->admin);
        $source = Item::factory()->create();

        try {
            app(PurchaseJournal::class)->record($source, $until->toDateString(), '1410', '2100', '12', 'VAT');
            $this->fail('A purchase journal in closed books must be refused.');
        } catch (AccountingException $exception) {
            $this->assertSame($this->message($until), $exception->getMessage());
        }

        $this->assertNotNull(app(PurchaseJournal::class)->record($source, $until->addDay()->toDateString(), '1410', '2100', '12', 'VAT'));
        $this->assertSame(1, PurchaseJournalEntry::query()->count());
    }

    public function test_manufacturing_respects_the_lock(): void
    {
        $fg = $this->item('FG-L', ItemClass::FinishedGood);
        $rm = $this->item('RM-L');
        $this->receive($rm, '50', '10');
        $this->bom($fg, '1', [[$rm, '2']]);
        $order = $this->orders()->release($this->order($fg, '5'), $this->planner);
        $material = $order->materials()->where('item_id', $rm->id)->valueOrFail('id');
        $before = InventoryJournalEntry::query()->count();

        $this->books->closeUntil(CarbonImmutable::today(), $this->admin);

        try {
            $this->orders()->issue($order, $this->planner, [['material_id' => $material, 'qty' => '2']]);
            $this->fail('Manufacturing must not post into closed books.');
        } catch (InventoryException $exception) {
            $this->assertSame($this->message(CarbonImmutable::today()), $exception->getMessage());
        }

        $this->assertSame($before, InventoryJournalEntry::query()->count());
    }

    public function test_every_journal_line_is_checked_as_it_is_written(): void
    {
        $until = CarbonImmutable::today()->subDays(3);
        $this->books->closeUntil($until, $this->admin);
        $document = $this->receive(Item::factory()->create(), '1', '1');

        $this->expectException(AccountingException::class);
        InventoryJournalEntry::query()->create([
            'company_id' => Company::current()->id,
            'stock_document_id' => $document->id,
            'entry_date' => $until->toDateString(),
            'debit_account' => '1150',
            'credit_account' => '2110',
            'amount' => '1',
            'status' => JournalStatus::Pending,
        ]);
    }
}
