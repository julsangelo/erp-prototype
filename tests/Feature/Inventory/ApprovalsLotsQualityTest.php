<?php

namespace Tests\Feature\Inventory;

use App\Inventory\DocumentService;
use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\LotStatus;
use App\Models\Company;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\StockDocument;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class ApprovalsLotsQualityTest extends TestCase
{
    use InventoryTestHelpers, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpInventory();
        $this->features(on: [Feature::AdjustmentApproval, Feature::Lots, Feature::QualityHold]);
    }

    private function submittedAdjustment(?Item $item = null): StockDocument
    {
        $item ??= Item::factory()->create();
        $document = $this->draft(DocumentType::Adjustment, [[
            'item_id' => $item->id, 'qty' => '2', 'uom_id' => $item->base_uom_id, 'direction' => 'gain', 'to_location_id' => $this->stock->id, 'unit_cost' => '3',
        ]]);

        return app(DocumentService::class)->submit($document, $this->clerk);
    }

    private function quarantine(): Location
    {
        return Location::query()->create([
            'company_id' => Company::current()->id,
            'warehouse_id' => $this->stock->warehouse_id,
            'code' => 'MAIN/QC',
            'name' => 'Quarantine',
            'type' => LocationType::Internal,
            'is_quarantine' => true,
        ]);
    }

    public function test_the_inbox_lists_waiting_documents_but_never_the_creators_own(): void
    {
        $theirs = $this->submittedAdjustment();
        $mine = app(DocumentService::class)->submit($this->draft(DocumentType::Adjustment, [[
            'item_id' => Item::factory()->create()->id, 'qty' => '1', 'uom_id' => Item::query()->firstOrFail()->base_uom_id, 'direction' => 'gain', 'to_location_id' => $this->stock->id, 'unit_cost' => '1',
        ]], user: $this->manager), $this->manager);

        $this->actingAs($this->manager)->get(route('inventory.approvals.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('inventory/approvals/index')
                ->has('rows', 1)
                ->where('rows.0.number', $theirs->number)
                ->where('counts.mine', 1)
                ->where('ownWaiting', [$mine->number])
                ->where('selected.can_approve', true));

        $this->actingAs($this->manager)->get(route('inventory.approvals.index', ['tab' => 'mine']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('rows.0.number', $mine->number));

        $this->actingAs($this->manager)->post(route('inventory.approvals.approve', $mine), ['idempotency_key' => 'own'])->assertForbidden();
        $this->actingAs($this->manager)->post(route('inventory.approvals.reject', $mine), ['comment' => 'x'])->assertForbidden();

        $this->actingAs($this->manager)->post(route('inventory.approvals.approve', $theirs), ['idempotency_key' => 'theirs'])
            ->assertRedirect(route('inventory.approvals.index'));
        $this->assertSame(DocumentStatus::Posted, $theirs->fresh()?->status);
    }

    public function test_reject_needs_a_comment_and_returns_the_document_to_draft(): void
    {
        $document = $this->submittedAdjustment();

        $this->actingAs($this->manager)->post(route('inventory.approvals.reject', $document), ['comment' => ''])->assertSessionHasErrors('comment');
        $this->assertSame(DocumentStatus::ForApproval, $document->fresh()?->status);

        $this->actingAs($this->manager)->post(route('inventory.approvals.reject', $document), ['comment' => 'Wrong bin'])->assertSessionHasNoErrors();
        $this->assertSame(DocumentStatus::Draft, $document->fresh()?->status);

        $this->actingAs($this->manager)->get(route('inventory.approvals.index', ['tab' => 'history']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('rows.0.type_label', 'Rejected')->where('rows.0.summary', 'Wrong bin'));
    }

    public function test_a_recall_blocks_the_lot_and_lists_the_customers(): void
    {
        $item = Item::factory()->lotTracked()->create();
        $this->receive($item, '50', '2', lotNo: 'L-1');
        $lot = Lot::query()->where('lot_no', 'L-1')->firstOrFail();
        $this->deliver($item, '10', lotId: $lot->id);

        $this->actingAs($this->manager)->post(route('inventory.lots.recall', $lot))
            ->assertRedirect()
            ->assertSessionHas('inertia.flash_data.message', fn (string $message) => str_contains($message, 'Customer A'));

        $this->assertSame(LotStatus::Blocked, $lot->fresh()?->qc_status);

        $this->actingAs($this->clerk)
            ->post(route('inventory.documents.post', $this->deliveryDraft($item, '1', lotId: $lot->id)), ['idempotency_key' => 'after-recall'])
            ->assertSessionHasErrors('lines.0.qty');
        $this->assertSame('40.0000', $this->onHand($item, lotId: $lot->id));

        $this->actingAs($this->clerk)->get(route('inventory.lots.index', ['lot' => $lot->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('inventory/lots/index')
                ->where('selected.qc_status', 'blocked')
                ->has('selected.trace.backward', 1)
                ->has('selected.trace.forward', 1)
                ->where('selected.trace.customers', ['Customer A']));

        $csv = $this->actingAs($this->clerk)->get(route('inventory.lots.trace', $lot));
        $csv->assertOk()->assertDownload("trace-{$lot->lot_no}.csv");
        $this->assertStringContainsString('Forward', $csv->streamedContent());
    }

    public function test_lot_pages_are_hidden_when_lots_and_serials_are_off(): void
    {
        $item = Item::factory()->lotTracked()->create();
        $lot = Lot::query()->create(['company_id' => $item->company_id, 'item_id' => $item->id, 'lot_no' => 'X']);
        $this->features(off: [Feature::Lots, Feature::Serials, Feature::QualityHold]);

        $this->actingAs($this->manager)->get(route('inventory.lots.index'))->assertNotFound();
        $this->actingAs($this->manager)->get(route('inventory.lots.trace', $lot))->assertNotFound();
        $this->actingAs($this->manager)->post(route('inventory.lots.recall', $lot))->assertNotFound();
        $this->actingAs($this->manager)->get(route('inventory.qc.index'))->assertNotFound();
        $this->actingAs($this->manager)->put(route('inventory.qc.tests', $lot), ['tests' => []])->assertNotFound();
        $this->actingAs($this->manager)->post(route('inventory.qc.release', $lot), ['decision' => 'release_all'])->assertNotFound();
    }

    public function test_release_is_blocked_while_a_test_is_pending_then_moves_stock_out_of_quarantine(): void
    {
        $qc = $this->quarantine();
        $item = Item::factory()->lotTracked()->create(['qc_required' => true]);
        $this->receive($item, '40', '5', $qc, 'Q-1');
        $lot = Lot::query()->where('lot_no', 'Q-1')->firstOrFail();
        $this->assertSame(LotStatus::Quarantine, $lot->qc_status);

        $this->actingAs($this->manager)->put(route('inventory.qc.tests', $lot), ['tests' => [
            ['test' => 'pH', 'spec' => '3.6-3.9', 'result' => '3.7', 'status' => 'pass'],
            ['test' => 'Micro', 'spec' => null, 'result' => null, 'status' => 'pending'],
        ]])->assertSessionHasNoErrors();

        $this->actingAs($this->manager)->get(route('inventory.qc.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('inventory/quality-hold/index')
                ->has('lots', 1)
                ->where('selected.has_pending', true));

        $this->actingAs($this->manager)->post(route('inventory.qc.release', $lot), ['decision' => 'release_all', 'to_location_id' => $this->stock->id, 'idempotency_key' => 'r1'])
            ->assertSessionHasErrors('decision');
        $this->assertSame('40.0000', $this->onHand($item, $qc, $lot->id));
        $this->assertSame(LotStatus::Quarantine, $lot->fresh()?->qc_status);

        $this->actingAs($this->manager)->put(route('inventory.qc.tests', $lot), ['tests' => [
            ['test' => 'pH', 'spec' => '3.6-3.9', 'result' => '3.7', 'status' => 'pass'],
            ['test' => 'Micro', 'spec' => '< 100', 'result' => '20', 'status' => 'pass'],
        ]]);

        $this->actingAs($this->manager)->post(route('inventory.qc.release', $lot), ['decision' => 'partial', 'qty' => '15', 'to_location_id' => $this->stock->id, 'idempotency_key' => 'r2'])
            ->assertSessionHasNoErrors();

        $this->assertSame('25.0000', $this->onHand($item, $qc, $lot->id));
        $this->assertSame('15.0000', $this->onHand($item, $this->stock, $lot->id));
        $this->assertSame(LotStatus::Released, $lot->fresh()?->qc_status);

        $this->actingAs($this->manager)->post(route('inventory.qc.release', $lot), ['decision' => 'release_all', 'to_location_id' => $this->stock->id, 'idempotency_key' => 'r3'])
            ->assertSessionHasNoErrors();
        $this->assertSame('0.0000', $this->onHand($item, $qc, $lot->id));
        $this->assertSame('40.0000', $this->onHand($item, $this->stock, $lot->id));
        $this->assertSame(2, StockDocument::query()->where('doc_type', DocumentType::Transfer)->where('status', DocumentStatus::Posted)->count());
    }

    public function test_reject_scraps_the_lot_with_reason_qcr(): void
    {
        $qc = $this->quarantine();
        $item = Item::factory()->lotTracked()->create(['qc_required' => true]);
        $this->receive($item, '12', '5', $qc, 'R-1');
        $lot = Lot::query()->where('lot_no', 'R-1')->firstOrFail();

        $this->actingAs($this->manager)->post(route('inventory.qc.release', $lot), ['decision' => 'reject', 'idempotency_key' => 'rej'])->assertSessionHasNoErrors();

        $scrap = StockDocument::query()->where('doc_type', DocumentType::Scrap)->firstOrFail();
        $this->assertSame('QCR', $scrap->reasonCode?->code);
        $this->assertSame(DocumentStatus::ForApproval, $scrap->status);
        $this->assertSame(LotStatus::Rejected, $lot->fresh()?->qc_status);
    }
}
