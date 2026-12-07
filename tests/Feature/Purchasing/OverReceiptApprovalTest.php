<?php

namespace Tests\Feature\Purchasing;

use App\Inventory\Enums\DocumentStatus;
use App\Inventory\InventoryBootstrapper;
use App\Models\ApprovalStep;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\ReceiptApproval;
use App\Models\StockDocument;
use App\Models\StockMove;
use App\Models\Supplier;
use App\Models\User;
use App\Purchasing\Enums\ApprovalDocumentType;
use App\Purchasing\Enums\ApprovalStepStatus;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\ReceiptApprovalStatus;
use App\Purchasing\PurchaseOrderService;
use App\Purchasing\ReceiptApprovalService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** Receiving beyond the ordered qty plus the tolerance needs an approver other than the receiver. */
class OverReceiptApprovalTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $buyer;

    private User $clerk;

    private User $approver;

    private Item $bottle;

    private Location $receiving;

    private PurchaseOrder $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        app(InventoryBootstrapper::class)->ensureForCompany(Company::current());
        $settings = InventorySetting::current();
        $settings->over_receipt_tolerance_pct = '5';
        $settings->save();

        $this->buyer = User::factory()->withRole('buyer')->create();
        $this->clerk = User::factory()->withRole('warehouse_clerk')->create();
        $this->approver = User::factory()->withRole('finance')->create();
        $this->bottle = Item::factory()->create(['sku' => 'PK-0010', 'name' => 'Glass bottle 320 ml', 'is_purchasable' => true]);
        $this->receiving = Location::query()->where('code', 'MAIN/RCV')->firstOrFail();

        $order = app(PurchaseOrderService::class)->createDraft($this->buyer, [
            'supplier_id' => Supplier::factory()->create()->id,
            'order_date' => now()->toDateString(),
            'expected_date' => now()->addWeek()->toDateString(),
            'lines' => [
                ['line_type' => 'stock', 'item_id' => $this->bottle->id, 'qty' => '100', 'uom_id' => $this->bottle->base_uom_id, 'unit_price' => '8.50', 'vat_type' => 'vatable', 'ewt_atc' => 'WC158'],
            ],
        ]);
        $order->status = PurchaseOrderStatus::Sent;
        $order->save();
        $this->order = $order->refresh();
    }

    public function test_within_the_tolerance_posts_as_before(): void
    {
        $document = $this->receive('105', post: true);

        $this->assertSame(DocumentStatus::Posted, $document->status);
        $this->assertSame(0, ReceiptApproval::query()->count());
        $this->assertSame('105.0000', $this->order->lines[0]->refresh()->qty_received);
    }

    public function test_beyond_the_tolerance_creates_a_draft_and_an_approval_and_moves_no_stock(): void
    {
        $this->actingAs($this->clerk)
            ->post(route('purchasing.orders.receive.store', $this->order), $this->payload('110', post: true))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('purchasing.orders.show', $this->order))
            ->assertInertiaFlash('message', 'Over-receipt sent for approval.');

        $document = StockDocument::query()->sole();
        $this->assertSame(DocumentStatus::Draft, $document->status);
        $this->assertSame(0, StockMove::query()->count());
        $this->assertSame('0.0000', $this->order->lines[0]->refresh()->qty_received);

        $approval = ReceiptApproval::query()->sole();
        $this->assertSame(ReceiptApprovalStatus::ForApproval, $approval->status);
        $this->assertSame($this->clerk->id, $approval->requested_by);
        $this->assertSame('110.0000', $approval->lines[0]['cumulative']);
        $this->assertSame('10.0000', $approval->lines[0]['excess_qty']);
        $this->assertSame('10', $approval->lines[0]['excess_pct']);
        $this->assertSame('85.0000', $approval->amount);
        $this->assertSame(1, $this->steps($approval)->count());

        // The PO page shows the pending over-receipt on the receipt.
        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.show', $this->order))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('receiving.receipts.0.over_receipt', 'for_approval'));
    }

    public function test_saving_without_posting_also_requests_approval(): void
    {
        $this->receive('110', post: false);

        $this->assertSame(1, ReceiptApproval::query()->count());
    }

    public function test_the_receiver_cannot_approve_but_another_approver_can_and_the_receipt_then_posts(): void
    {
        $document = $this->receive('110', post: true);
        $step = $this->steps(ReceiptApproval::query()->sole())->sole();

        // The receiver (even with approval rights) is refused; so is someone without the approver permission.
        $clerkRole = $this->clerk->role_id;
        $this->clerk->role_id = $this->approver->role_id;
        $this->clerk->save();
        $this->actingAs($this->clerk)->post(route('purchasing.approvals.approve', $step))->assertForbidden();
        $this->clerk->role_id = $clerkRole;
        $this->clerk->save();
        $this->actingAs($this->buyer)->post(route('purchasing.approvals.approve', $step))->assertForbidden();
        $this->assertSame(ReceiptApprovalStatus::ForApproval, ReceiptApproval::query()->sole()->status);

        $this->actingAs($this->approver)
            ->get(route('purchasing.approvals.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('items.0.document_type', 'over_receipt')
                ->where('items.0.document_type_label', 'Over-receipt')
                ->where('items.0.label', $document->number.' · '.$this->order->number)
                ->where('items.0.requested_by', $this->clerk->name));

        $this->actingAs($this->approver)->post(route('purchasing.approvals.approve', $step))->assertSessionHasNoErrors();
        $this->assertSame(ReceiptApprovalStatus::Approved, ReceiptApproval::query()->sole()->status);
        $this->assertSame(0, StockMove::query()->count());

        $this->actingAs($this->clerk)
            ->post(route('inventory.documents.post', $document), ['idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasNoErrors();

        $this->assertSame(DocumentStatus::Posted, $document->refresh()->status);
        $this->assertSame('110.0000', $this->order->lines[0]->refresh()->qty_received);
        $this->assertSame(PurchaseOrderStatus::Received, $this->order->refresh()->status);
    }

    public function test_a_draft_edited_above_the_approved_qty_is_refused_but_a_lower_qty_posts(): void
    {
        $document = $this->receive('110', post: true);
        $this->approve($document);

        $line = $document->lines()->sole();
        $line->qty = '120';
        $line->qty_base = '120';
        $line->save();

        $this->actingAs($this->clerk)
            ->post(route('inventory.documents.post', $document), ['idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasErrors('lines.0.qty');
        $this->assertSame(DocumentStatus::Draft, $document->refresh()->status);
        $this->assertSame('0.0000', $this->order->lines[0]->refresh()->qty_received);

        $line->qty = '108';
        $line->qty_base = '108';
        $line->save();

        $this->actingAs($this->clerk)
            ->post(route('inventory.documents.post', $document), ['idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasNoErrors();
        $this->assertSame('108.0000', $this->order->lines[0]->refresh()->qty_received);
    }

    public function test_a_rejected_over_receipt_stays_refused(): void
    {
        $document = $this->receive('110', post: true);
        $step = $this->steps(ReceiptApproval::query()->sole())->sole();

        $this->actingAs($this->approver)
            ->post(route('purchasing.approvals.reject', $step), ['comment' => 'Send the extra back.'])
            ->assertSessionHasNoErrors();

        $this->assertSame(ReceiptApprovalStatus::Rejected, ReceiptApproval::query()->sole()->status);
        $this->assertSame(DocumentStatus::Draft, $document->refresh()->status);

        $this->actingAs($this->clerk)
            ->post(route('inventory.documents.post', $document), ['idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasErrors('lines.0.qty');
        $this->assertSame(0, StockMove::query()->count());
    }

    public function test_posting_an_unrequested_draft_above_the_tolerance_says_approval_is_needed(): void
    {
        $document = $this->receive('110', post: false);
        ReceiptApproval::query()->delete();

        $response = $this->actingAs($this->clerk)
            ->post(route('inventory.documents.post', $document), ['idempotency_key' => (string) Str::uuid()]);

        $response->assertSessionHasErrors('lines.0.qty');
        $this->assertStringContainsString('needs approval', (string) session('errors')->first('lines.0.qty'));
    }

    public function test_the_user_who_last_edited_the_draft_cannot_approve_it(): void
    {
        $document = $this->receive('110', post: true);
        $step = $this->steps(ReceiptApproval::query()->sole())->sole();
        StockDocument::query()->whereKey($document->id)->update(['updated_by' => $this->approver->id]);

        $this->actingAs($this->approver)->post(route('purchasing.approvals.approve', $step))->assertForbidden();
        $this->actingAs($this->approver)
            ->get(route('purchasing.approvals.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('items', []));
        $this->assertSame(ReceiptApprovalStatus::ForApproval, ReceiptApproval::query()->sole()->status);
    }

    public function test_a_cancelled_draft_drops_out_of_the_inbox_and_approving_it_cancels_the_request(): void
    {
        $document = $this->receive('110', post: true);
        $approval = ReceiptApproval::query()->sole();
        $step = $this->steps($approval)->sole();
        StockDocument::query()->whereKey($document->id)->update(['status' => DocumentStatus::Cancelled->value]);

        $this->actingAs($this->approver)
            ->get(route('purchasing.approvals.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('items', []));

        $this->actingAs($this->approver)
            ->post(route('purchasing.approvals.approve', $step))
            ->assertSessionHasErrors('approval');

        $this->assertSame(ReceiptApprovalStatus::Cancelled, $approval->refresh()->status);
        $this->assertSame(ApprovalStepStatus::Skipped, $step->refresh()->status);
    }

    public function test_a_draft_that_went_over_the_tolerance_after_it_was_created_can_be_sent_for_approval(): void
    {
        $manager = User::factory()->withRole('inventory_manager')->create();
        $settings = InventorySetting::current();
        $settings->over_receipt_tolerance_pct = '20';
        $settings->save();
        $document = $this->receive('110', post: false);
        $this->assertSame(0, ReceiptApproval::query()->count());

        $url = route('purchasing.orders.receipts.request-approval', [$this->order, $document]);
        $this->actingAs($manager)->post($url)->assertSessionHasErrors('document');

        $settings->over_receipt_tolerance_pct = '5';
        $settings->save();

        $this->actingAs($manager)
            ->get(route('purchasing.orders.show', $this->order))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('receiving.receipts.0.can_request_approval', true));

        $this->actingAs($manager)->post($url)->assertSessionHasNoErrors();
        $approval = ReceiptApproval::query()->sole();
        $this->assertSame(ReceiptApprovalStatus::ForApproval, $approval->status);
        $this->assertSame($document->id, $approval->stock_document_id);
        $this->assertCount(1, $this->steps($approval));

        // Already waiting: no second request, and the button is gone.
        $this->actingAs($manager)->post($url)->assertSessionHasErrors('document');
        $this->assertSame(1, ReceiptApproval::query()->count());
        $this->actingAs($manager)
            ->get(route('purchasing.orders.show', $this->order))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('receiving.receipts.0.can_request_approval', false));

        // A cancelled receipt cannot be sent.
        StockDocument::query()->whereKey($document->id)->update(['status' => DocumentStatus::Cancelled->value]);
        $this->actingAs($manager)->post($url)->assertSessionHasErrors('document');
    }

    public function test_the_hint_for_an_unrequested_draft_points_to_request_approval(): void
    {
        $document = $this->receive('110', post: false);
        ReceiptApproval::query()->delete();

        $hint = app(ReceiptApprovalService::class)->hint($document, $this->order);

        $this->assertStringContainsString('Request approval', $hint);
        $this->assertStringNotContainsString('Receive goods', $hint);
    }

    private function approve(StockDocument $document): void
    {
        $approval = ReceiptApproval::query()->where('stock_document_id', $document->id)->sole();

        $this->actingAs($this->approver)
            ->post(route('purchasing.approvals.approve', $this->steps($approval)->sole()))
            ->assertSessionHasNoErrors();
    }

    /** @return Collection<int, ApprovalStep> */
    private function steps(ReceiptApproval $approval)
    {
        return ApprovalStep::query()
            ->where('document_type', ApprovalDocumentType::OverReceipt)
            ->where('document_id', $approval->id)
            ->get();
    }

    private function receive(string $qty, bool $post): StockDocument
    {
        $this->actingAs($this->clerk)
            ->post(route('purchasing.orders.receive.store', $this->order), $this->payload($qty, $post))
            ->assertSessionHasNoErrors();

        return StockDocument::query()->latest('id')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function payload(string $qty, bool $post): array
    {
        return [
            'posting_date' => now()->toDateString(),
            'post' => $post,
            'idempotency_key' => (string) Str::uuid(),
            'lines' => [[
                'purchase_order_line_id' => $this->order->lines[0]->id,
                'qty' => $qty,
                'uom_id' => $this->bottle->base_uom_id,
                'to_location_id' => $this->receiving->id,
            ]],
        ];
    }
}
