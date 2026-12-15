<?php

namespace Tests\Feature\Purchasing;

use App\Models\PurchaseJournalEntry;
use App\Models\PurchasingSetting;
use App\Models\Supplier;
use App\Purchasing\PurchaseJournal;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use LogicException;
use Tests\TestCase;

class PurchaseJournalTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installLegacyAccountColumns();
    }

    public function test_it_records_skips_zero_and_swaps_negative_amounts(): void
    {
        $source = Supplier::factory()->create();
        $journal = new PurchaseJournal;

        $entry = $journal->record($source, '2026-12-07', '6150', '2110', '1250.5', 'Shrink film');
        $this->assertNotNull($entry);
        $this->assertSame('1250.5000', $entry->refresh()->amount);

        $this->assertNull($journal->record($source, '2026-12-07', '6150', '2110', '0', 'Nothing'));

        $swapped = $journal->record($source, '2026-12-07', '5180', '2100', '-3000', 'Variance');
        $this->assertNotNull($swapped);
        $this->assertSame(['2100', '5180', '3000.0000'], [$swapped->debit_account, $swapped->credit_account, $swapped->refresh()->amount]);
        $this->assertSame(2, PurchaseJournalEntry::query()->count());
    }

    public function test_entries_are_append_only(): void
    {
        $entry = (new PurchaseJournal)->record(Supplier::factory()->create(), '2026-12-07', '6150', '2110', '10', 'x');
        $this->assertNotNull($entry);

        $this->expectException(LogicException::class);
        $entry->update(['amount' => '11']);
    }

    public function test_account_defaults_and_overrides(): void
    {
        $settings = PurchasingSetting::current();
        $this->assertSame('2110', $settings->account('grni'));

        $settings->update(['default_accounts' => ['grni' => '2111']]);
        $this->assertSame('2111', $settings->refresh()->account('grni'));
        $this->assertSame('2100', $settings->account('ap'));
    }
}
