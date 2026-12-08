<?php

namespace Tests\Feature\Purchasing;

use App\Inventory\InventoryBootstrapper;
use App\Inventory\Planning\SupplySource;
use App\Models\Company;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseRequest;
use App\Models\Supplier;
use App\Models\Uom;
use App\Models\User;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\PurchaseRequestStatus;
use App\Purchasing\PurchaseOrderService;
use App\Purchasing\PurchaseOrderSupplySource;
use App\Purchasing\PurchaseRequestService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class PurchaseOrderSupplySourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $buyer;

    private Item $item;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        app(InventoryBootstrapper::class)->ensureForCompany(Company::current());
        $this->buyer = User::factory()->withRole('buyer')->create();
        $this->supplier = Supplier::factory()->create();
        $this->item = Item::factory()->create(['is_purchasable' => true]);
    }

    public function test_it_is_tagged_as_a_supply_source(): void
    {
        $sources = iterator_to_array(app()->tagged(SupplySource::TAG));

        $this->assertNotEmpty(array_filter($sources, fn (object $source): bool => $source instanceof PurchaseOrderSupplySource));
    }

    public function test_open_stock_lines_of_open_orders_count_in_base_units_by_expected_date(): void
    {
        $case = Uom::query()->create([
            'company_id' => Company::current()->id,
            'category_id' => Uom::query()->whereKey($this->item->base_uom_id)->value('category_id'),
            'name' => 'Case of 12',
            'symbol' => 'case12',
            'ratio' => '12',
            'rounding_precision' => 2,
        ]);

        $partly = $this->order(PurchaseOrderStatus::PartiallyReceived, '10', $case->id, '2026-12-20', lineDate: '2026-12-15');
        PurchaseOrderLine::query()->where('purchase_order_id', $partly->id)->update(['qty_received' => '4']);
        $approved = $this->order(PurchaseOrderStatus::Approved, '30', $this->item->base_uom_id, '2026-12-22');
        $this->order(PurchaseOrderStatus::Draft, '99', $this->item->base_uom_id, '2026-12-22');
        $this->order(PurchaseOrderStatus::Closed, '99', $this->item->base_uom_id, '2026-12-22');
        $this->order(PurchaseOrderStatus::Received, '99', $this->item->base_uom_id, '2026-12-22');
        $this->order(PurchaseOrderStatus::Sent, '99', $this->item->base_uom_id, '2027-02-01');

        $rows = $this->rows();

        $this->assertSame([
            ['2026-12-15', '72.0000', 'purchase_order_line', $partly->lines[0]->id],
            ['2026-12-22', '30.0000', 'purchase_order_line', $approved->lines[0]->id],
        ], $rows);
    }

    public function test_purchase_request_lines_not_on_an_order_count_as_approved_or_draft_supply(): void
    {
        $approved = $this->request(PurchaseRequestStatus::Approved, '5', '2026-12-18');
        $draft = $this->request(PurchaseRequestStatus::Draft, '6', '2026-12-19');
        $waiting = $this->request(PurchaseRequestStatus::ForApproval, '7', '2026-12-20');
        $this->request(PurchaseRequestStatus::Cancelled, '8', '2026-12-20');

        // On a live order: counted through the order line, not the request.
        $ordered = $this->request(PurchaseRequestStatus::Approved, '9', '2026-12-21');
        $order = $this->order(PurchaseOrderStatus::Sent, '9', $this->item->base_uom_id, '2026-12-21');
        PurchaseOrderLine::query()->whereKey($order->lines[0]->id)->update(['request_line_id' => $ordered->lines[0]->id]);

        // On a cancelled order only: still counted as an approved request line.
        $orphan = $this->request(PurchaseRequestStatus::Approved, '3', '2026-12-23');
        $cancelled = $this->order(PurchaseOrderStatus::Cancelled, '3', $this->item->base_uom_id, '2026-12-23');
        PurchaseOrderLine::query()->whereKey($cancelled->lines[0]->id)->update(['request_line_id' => $orphan->lines[0]->id]);

        $this->assertSame([
            ['2026-12-21', '9.0000', 'purchase_order_line', $order->lines[0]->id],
            ['2026-12-18', '5.0000', 'purchase_request_line', $approved->lines[0]->id],
            ['2026-12-19', '6.0000', 'purchase_request_draft', $draft->lines[0]->id],
            ['2026-12-20', '7.0000', 'purchase_request_draft', $waiting->lines[0]->id],
            ['2026-12-23', '3.0000', 'purchase_request_line', $orphan->lines[0]->id],
        ], $this->rows());
    }

    /** @return list<array{string, string, string, int}> */
    private function rows(): array
    {
        $rows = app(PurchaseOrderSupplySource::class)->openSupply($this->item->id, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31'));

        return array_map(fn (array $row): array => [$row['date']->toDateString(), $row['qty_base'], $row['source_type'], $row['source_id']], $rows);
    }

    private function order(PurchaseOrderStatus $status, string $qty, int $uomId, string $expected, ?string $lineDate = null): PurchaseOrder
    {
        $order = app(PurchaseOrderService::class)->createDraft($this->buyer, [
            'supplier_id' => $this->supplier->id,
            'order_date' => '2026-12-01',
            'expected_date' => $expected,
            'lines' => [
                ['line_type' => 'stock', 'item_id' => $this->item->id, 'qty' => $qty, 'uom_id' => $uomId, 'unit_price' => '10', 'vat_type' => 'vatable', 'expected_date' => $lineDate],
            ],
        ]);
        $order->status = $status;
        $order->save();

        return $order->refresh();
    }

    private function request(PurchaseRequestStatus $status, string $qty, string $neededBy): PurchaseRequest
    {
        $request = app(PurchaseRequestService::class)->createDraft([], [
            ['item_id' => $this->item->id, 'qty' => $qty, 'uom_id' => $this->item->base_uom_id, 'needed_by' => $neededBy, 'est_unit_cost' => '10'],
        ], $this->buyer);
        $request->status = $status;
        $request->save();

        return $request->refresh();
    }
}
