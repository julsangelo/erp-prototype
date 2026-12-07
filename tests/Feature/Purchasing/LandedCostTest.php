<?php

namespace Tests\Feature\Purchasing;

use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\Exceptions\PostingDateException;
use App\Models\ActivityLog;
use App\Models\InventoryJournalEntry;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\LandedCost;
use App\Models\PostingRequest;
use App\Models\PurchaseJournalEntry;
use App\Models\PurchaseOrder;
use App\Models\PurchasingSetting;
use App\Models\StockDocumentLine;
use App\Models\Supplier;
use App\Models\User;
use App\Purchasing\Enums\LandedCostStatus;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\LandedCostService;
use App\Purchasing\PurchaseOrderService;
use App\Purchasing\ReceivingService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Inventory\InventoryTestHelpers;
use Tests\TestCase;

class LandedCostTest extends TestCase
{
    use InventoryTestHelpers, LazilyRefreshDatabase;

    private User $buyer;

    private User $accountant;

    private Item $paste;

    private Item $puree;

    private PurchaseOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpInventory();
        $this->features(['imports_landed_cost' => true]);
        $this->buyer = User::factory()->withRole('buyer')->create();
        $this->accountant = User::factory()->withRole('accountant')->create();
        $this->paste = Item::factory()->create(['sku' => 'RM-0001', 'name' => 'Tomato paste', 'is_purchasable' => true]);
        $this->puree = Item::factory()->create(['sku' => 'RM-0002', 'name' => 'Banana puree', 'is_purchasable' => true]);
        $this->order = $this->receivedOrder();
    }

    /** Overrides InventoryTestHelpers::features(): the Purchasing toggles are what these tests flip. */
    protected function features(array $on = [], array $off = []): void
    {
        $settings = PurchasingSetting::current();
        $map = $settings->featureMap();

        foreach ($on as $key => $value) {
            $map[(string) $key] = (bool) $value;
        }

        $settings->features = $map;
        $settings->save();
    }

    /** PO of 600 kg paste at 90 and 420 kg puree at 68.50, both received and posted. */
    private function receivedOrder(): PurchaseOrder
    {
        $supplier = Supplier::factory()->create(['name' => 'Orient Tomato Exports']);
        $order = app(PurchaseOrderService::class)->createDraft($this->buyer, [
            'supplier_id' => $supplier->id,
            'order_date' => now()->toDateString(),
            'lines' => [
                ['line_type' => 'stock', 'item_id' => $this->paste->id, 'qty' => '600', 'uom_id' => $this->paste->base_uom_id, 'unit_price' => '90', 'vat_type' => 'vatable'],
                ['line_type' => 'stock', 'item_id' => $this->puree->id, 'qty' => '420', 'uom_id' => $this->puree->base_uom_id, 'unit_price' => '68.50', 'vat_type' => 'vatable'],
            ],
        ]);
        $order->status = PurchaseOrderStatus::Sent;
        $order->save();
        $rows = [];

        foreach ($order->lines as $index => $line) {
            $rows[] = [
                'row' => $index,
                'purchase_order_line_id' => $line->id,
                'qty' => (string) $line->qty_ordered,
                'uom_id' => $line->uom_id,
                'to_location_id' => $this->receiving->id,
            ];
        }

        app(ReceivingService::class)->receiveGoods($order, $this->buyer, ['posting_date' => now()->toDateString(), 'lines' => $rows], (string) Str::uuid());

        return $order->refresh();
    }

    /** @return array{int, int} receipt line ids for paste and puree */
    private function receiptLines(): array
    {
        $ids = StockDocumentLine::query()->whereIn('item_id', [$this->paste->id, $this->puree->id])->orderBy('item_id')->pluck('id')->all();

        return [(int) $ids[0], (int) $ids[1]];
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function payload(array $override = []): array
    {
        [$paste, $puree] = $this->receiptLines();

        return [
            'kind' => 'local',
            'split_method' => 'value',
            'posting_date' => now()->toDateString(),
            'reference' => 'BL-OTE-2271',
            'lines' => [
                ['stock_document_line_id' => $paste, 'basis_weight' => '600', 'basis_volume' => '2'],
                ['stock_document_line_id' => $puree, 'basis_weight' => '420', 'basis_volume' => '1'],
            ],
            'charges' => [
                ['charge_type' => 'freight', 'amount' => '5000'],
                ['charge_type' => 'insurance', 'amount' => '800'],
                ['charge_type' => 'port', 'amount' => '700'],
            ],
            ...$override,
        ];
    }

    private function newDraft(array $override = []): LandedCost
    {
        return app(LandedCostService::class)->save(null, $this->buyer, $this->payload($override));
    }

    /** @return array<string, string> */
    private function allocations(LandedCost $landedCost): array
    {
        return app(LandedCostService::class)->allocate($landedCost->refresh());
    }

    public function test_split_by_each_method_gives_the_remainder_to_the_last_line(): void
    {
        [$paste, $puree] = $this->receiptLines();
        // Values: 600 x 90 = 54,000 and 420 x 68.50 = 28,770 (total 82,770).
        $byValue = $this->allocations($this->newDraft());
        $this->assertSame('4240.6669', $byValue[$paste]); // 6,500 x 54,000 / 82,770
        $this->assertSame('2259.3331', $byValue[$puree], 'the remainder lands on the last line');
        $this->assertSame('6500.0000', (string) bcadd($byValue[$paste], $byValue[$puree], 4));

        $byQty = $this->allocations($this->newDraft(['split_method' => 'qty']));
        $this->assertSame('3823.5294', $byQty[$paste]); // 600 / 1020
        $this->assertSame('2676.4706', $byQty[$puree]);

        $byWeight = $this->allocations($this->newDraft(['split_method' => 'weight']));
        $this->assertSame('3823.5294', $byWeight[$paste]);

        $byVolume = $this->allocations($this->newDraft(['split_method' => 'volume']));
        $this->assertSame('4333.3333', $byVolume[$paste]); // 2 / 3
        $this->assertSame('2166.6667', $byVolume[$puree], 'the remainder lands on the last line');
        $this->assertSame(['10.0000', '0.0000'], array_values(LandedCostService::split([1 => '1', 2 => '0'], '10')));
        $this->assertSame(['3.3333', '3.3333', '3.3334'], array_values(LandedCostService::split([1 => '1', 2 => '1', 3 => '1'], '10')));
    }

    public function test_weight_and_volume_splits_need_the_basis_and_numbers_follow_the_kind(): void
    {
        [$paste, $puree] = $this->receiptLines();
        $lines = [['stock_document_line_id' => $paste], ['stock_document_line_id' => $puree]];

        try {
            $this->newDraft(['split_method' => 'weight', 'lines' => $lines]);
            $this->fail('A weight split without weights should be refused.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('lines.0.basis_weight', $exception->errors());
        }

        $local = $this->newDraft();
        $import = $this->newDraft(['kind' => 'import']);
        $this->assertStringStartsWith('LC-'.now()->year.'-', $local->number);
        $this->assertStringStartsWith('SHP-'.now()->year.'-', $import->number);
        $this->assertSame('82770.0000', (string) bcadd((string) $local->lines->sum('basis_value'), '0', 4));
    }

    public function test_charges_in_a_foreign_currency_convert_to_php_with_their_own_rate(): void
    {
        $this->features(['multi_currency' => true]);
        $landedCost = $this->newDraft(['charges' => [
            ['charge_type' => 'freight', 'currency' => 'usd', 'fx_rate' => '56.20', 'amount' => '1850'],
            ['charge_type' => 'insurance', 'amount' => '8400'],
            ['charge_type' => 'import_vat', 'treatment' => 'cost', 'amount' => '1000'],
        ]]);

        $freight = $landedCost->charges[0];
        $this->assertSame(['USD', '56.200000', '103970.0000', 'cost'], [$freight->currency, $freight->fx_rate, $freight->amount_php, $freight->treatment->value]);
        $this->assertSame('PHP', $landedCost->charges[1]->currency);
        $this->assertSame('input_vat', $landedCost->charges[2]->treatment->value, 'import VAT is forced to input VAT');
        $this->assertSame('112370.0000', $landedCost->total_cost);
        $this->assertSame('1000.0000', $landedCost->total_input_vat);
    }

    public function test_a_foreign_charge_needs_a_rate_and_php_is_forced_when_multi_currency_is_off(): void
    {
        $this->features(['multi_currency' => true]);

        try {
            $this->newDraft(['charges' => [['charge_type' => 'freight', 'currency' => 'USD', 'amount' => '10']]]);
            $this->fail('A foreign charge without a rate should be refused.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('charges.0.fx_rate', $exception->errors());
        }

        $this->features(['multi_currency' => false]);
        $landedCost = $this->newDraft(['charges' => [['charge_type' => 'freight', 'currency' => 'USD', 'fx_rate' => '56', 'amount' => '100']]]);
        $this->assertSame(['PHP', '1.000000', '100.0000'], [$landedCost->charges[0]->currency, $landedCost->charges[0]->fx_rate, $landedCost->charges[0]->amount_php]);
    }

    public function test_the_show_page_previews_where_the_cost_goes_for_someone_with_cost_access(): void
    {
        // 240 kg of the puree were already delivered to customers: that share goes to COGS.
        $this->deliver($this->puree, '240', $this->receiving);
        $landedCost = $this->newDraft(['split_method' => 'weight']);

        $this->actingAs($this->accountant)
            ->get(route('purchasing.landed-costs.show', $landedCost))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('purchasing/landed-costs/show')
                ->where('lines.0.where.on_hand', '3,823.53')
                ->where('lines.0.where.old_unit_cost', '90.0000')
                ->where('lines.0.where.new_unit_cost', '96.3725')
                ->where('lines.1.allocated', '2,676.47')
                ->where('lines.1.where.on_hand', '1,147.06')
                ->where('lines.1.where.cogs', '1,529.41')
                ->where('totals.cost', '6,500.00')
                ->where('can.post', true));
    }

    public function test_posting_revalues_stock_books_import_vat_to_input_vat_and_balances(): void
    {
        $this->deliver($this->puree, '240', $this->receiving);
        $landedCost = $this->newDraft(['kind' => 'import', 'split_method' => 'weight', 'charges' => [
            ['charge_type' => 'freight', 'amount' => '5000'],
            ['charge_type' => 'insurance', 'amount' => '800'],
            ['charge_type' => 'port', 'amount' => '700'],
            ['charge_type' => 'import_vat', 'amount' => '9930.50'],
        ]]);
        $before = [$this->valuation($this->paste)->total_value, $this->valuation($this->puree)->total_value];

        $this->actingAs($this->accountant)
            ->post(route('purchasing.landed-costs.post', $landedCost))
            ->assertRedirect(route('purchasing.landed-costs.show', $landedCost));

        $landedCost->refresh();
        $this->assertSame(LandedCostStatus::Posted, $landedCost->status);
        $this->assertSame($this->accountant->id, $landedCost->posted_by);
        $this->assertSame('54000.0000', $before[0]);

        // Paste fully on hand: +3,823.5294. Puree: 180 of 420 on hand -> 1,147.0588 to stock, the rest to COGS.
        $this->assertSame('57823.5294', $this->valuation($this->paste)->total_value);
        $this->assertSame((string) bcadd($before[1], '1147.0588', 4), $this->valuation($this->puree)->total_value);

        $allocation = $landedCost->allocations->firstWhere('stock_document_line_id', $this->receiptLines()[1]);
        $this->assertNotNull($allocation);
        $this->assertSame(['2676.4706', '1147.0588', '1529.4118', '1529.4118', '0.0000'], [$allocation->amount, $allocation->on_hand_share, $allocation->consumed_share, $allocation->to_cogs, $allocation->to_wip]);

        $inventory = InventoryJournalEntry::query()->where('source_type', 'landed_cost')->where('source_id', $landedCost->id)->get();
        $purchase = PurchaseJournalEntry::query()->where('source_id', $landedCost->id)->where('source_type', $landedCost->getMorphClass())->get();
        $this->assertSame('6500.0000', (string) bcadd((string) $inventory->sum('amount'), '0', 4), 'cost charges only');
        $this->assertSame([['1410', '2120', '9930.5000']], $purchase->map(fn ($entry): array => [$entry->debit_account, $entry->credit_account, $entry->amount])->all());
        $this->assertNotContains('1410', $inventory->pluck('debit_account')->all(), 'import VAT never touches inventory');

        // Debits = credits across both ledgers: everything is credited to accrued import costs.
        $entries = $inventory->concat($purchase);
        $this->assertSame(['2120'], $entries->pluck('credit_account')->unique()->values()->all());
        $this->assertSame('16430.5000', (string) bcadd((string) $entries->sum('amount'), '0', 4));
    }

    public function test_posting_twice_is_refused_and_never_revalues_twice(): void
    {
        $landedCost = $this->newDraft();
        $service = app(LandedCostService::class);
        $service->post($landedCost, $this->accountant);
        $value = $this->valuation($this->paste)->total_value;

        try {
            $service->post($landedCost->refresh(), $this->accountant);
            $this->fail('A posted landed cost cannot be posted again.');
        } catch (DocumentStateException) {
            // expected
        }

        $this->actingAs($this->accountant)->post(route('purchasing.landed-costs.post', $landedCost))->assertSessionHasErrors('document');
        $this->assertSame($value, $this->valuation($this->paste)->total_value);
        $this->assertSame(1, PostingRequest::query()->where('idempotency_key', "landed-cost-{$landedCost->id}-post")->count());
    }

    public function test_the_creator_cannot_post_and_posting_needs_both_keys(): void
    {
        $landedCost = $this->newDraft();
        $accountantMaker = User::factory()->withRole('accountant')->create();
        $own = app(LandedCostService::class)->save(null, $accountantMaker, $this->payload());

        try {
            app(LandedCostService::class)->post($own, $accountantMaker);
            $this->fail('The creator must not be able to post.');
        } catch (AuthorizationException) {
            // expected
        }

        $this->actingAs($accountantMaker)->post(route('purchasing.landed-costs.post', $own))->assertForbidden();
        $this->assertSame(LandedCostStatus::Draft, $own->refresh()->status);

        $journalOnly = $this->userWith(['accounting.journals.post', 'purchasing.orders.view']);
        $this->actingAs($journalOnly)->post(route('purchasing.landed-costs.post', $landedCost))->assertForbidden();
        $costsOnly = $this->userWith(['inventory.costs.view', 'purchasing.orders.view']);
        $this->actingAs($costsOnly)->post(route('purchasing.landed-costs.post', $landedCost))->assertForbidden();
    }

    public function test_only_drafts_can_be_cancelled_or_edited(): void
    {
        $landedCost = $this->newDraft();

        $this->actingAs($this->buyer)
            ->post(route('purchasing.landed-costs.cancel', $landedCost), ['reason' => 'Wrong shipment'])
            ->assertRedirect();
        $this->assertSame([LandedCostStatus::Cancelled, 'Wrong shipment'], [$landedCost->refresh()->status, $landedCost->cancel_reason]);
        $this->actingAs($this->buyer)->put(route('purchasing.landed-costs.update', $landedCost), $this->updatePayload())->assertSessionHasErrors('document');

        $posted = $this->newDraft();
        app(LandedCostService::class)->post($posted, $this->accountant);
        $this->actingAs($this->buyer)->post(route('purchasing.landed-costs.cancel', $posted), ['reason' => 'Oops'])->assertSessionHasErrors('document');
        $this->assertSame(LandedCostStatus::Posted, $posted->refresh()->status);
    }

    public function test_a_foreign_charge_with_a_six_decimal_rate_posts_and_logs_without_a_rounding_error(): void
    {
        $this->features(['multi_currency' => true]);
        $landedCost = $this->newDraft(['kind' => 'import', 'charges' => [
            ['charge_type' => 'freight', 'currency' => 'USD', 'fx_rate' => '56.123456', 'amount' => '100'],
            ['charge_type' => 'import_vat', 'currency' => 'USD', 'fx_rate' => '56.123456', 'amount' => '100'],
        ]]);
        $this->assertSame(['5612.3456', '5612.3456'], [$landedCost->total_cost, $landedCost->total_input_vat]);

        app(LandedCostService::class)->post($landedCost, $this->accountant);

        $this->assertSame(LandedCostStatus::Posted, $landedCost->refresh()->status);
        $this->assertSame("Posted {$landedCost->number}: ₱5612.35 to stock, ₱5612.35 input VAT.", ActivityLog::query()->where('event', 'landed_cost.posted')->sole()->description);
    }

    public function test_a_vat_only_landed_cost_posts_the_journal_and_leaves_stock_alone(): void
    {
        $landedCost = $this->newDraft(['kind' => 'import', 'charges' => [['charge_type' => 'import_vat', 'amount' => '1000.5555']]]);
        $before = $this->valuation($this->paste)->total_value;

        app(LandedCostService::class)->post($landedCost, $this->accountant);

        $this->assertSame(LandedCostStatus::Posted, $landedCost->refresh()->status);
        $this->assertSame($before, $this->valuation($this->paste)->total_value);
        $this->assertSame(0, $landedCost->allocations()->count());
        $this->assertSame('1000.5555', PurchaseJournalEntry::query()->where('source_id', $landedCost->id)->where('source_type', $landedCost->getMorphClass())->sole()->amount);
    }

    public function test_a_cost_only_landed_cost_with_four_decimal_totals_posts(): void
    {
        $landedCost = $this->newDraft(['charges' => [['charge_type' => 'freight', 'amount' => '1234.5678'], ['charge_type' => 'port', 'amount' => '0.0001']]]);
        $this->assertSame('1234.5679', $landedCost->total_cost);

        app(LandedCostService::class)->post($landedCost, $this->accountant);

        $this->assertSame(LandedCostStatus::Posted, $landedCost->refresh()->status);
        $this->assertSame('1234.5679', (string) bcadd((string) InventoryJournalEntry::query()->where('source_type', 'landed_cost')->where('source_id', $landedCost->id)->sum('amount'), '0', 4));
    }

    public function test_a_standard_cost_item_takes_its_whole_share_to_ppv_when_posted(): void
    {
        $this->paste->update(['costing_method' => 'standard', 'standard_cost' => '90']);
        $landedCost = $this->newDraft(['split_method' => 'qty', 'charges' => [['charge_type' => 'freight', 'amount' => '999.9999']]]);
        $before = $this->valuation($this->paste)->total_value;

        app(LandedCostService::class)->post($landedCost, $this->accountant);

        $this->assertSame(LandedCostStatus::Posted, $landedCost->refresh()->status);
        $this->assertSame($before, $this->valuation($this->paste)->total_value);
        $allocation = $landedCost->allocations->firstWhere('stock_document_line_id', $this->receiptLines()[0]);
        $this->assertNotNull($allocation);
        $this->assertSame('0.0000', $allocation->on_hand_share);
        $this->assertSame($allocation->amount, $allocation->to_other);
    }

    public function test_the_remainder_goes_to_the_last_line_with_a_positive_basis(): void
    {
        $this->assertSame(['5.0000', '5.0000', '0.0000'], array_values(LandedCostService::split([1 => '1', 2 => '1', 3 => '0'], '10')));
        $this->assertSame(['3.3333', '6.6667', '0.0000', '0.0000'], array_values(LandedCostService::split([1 => '1', 2 => '2', 3 => '0', 4 => '0'], '10')));
        $this->assertSame(['0.0000', '10.0000', '0.0000'], array_values(LandedCostService::split([1 => '0', 2 => '3', 3 => '0'], '10')));
    }

    public function test_a_draft_whose_receipt_was_reversed_still_opens_with_a_warning_and_cannot_be_posted(): void
    {
        $landedCost = $this->newDraft();
        $document = StockDocumentLine::query()->findOrFail($this->receiptLines()[0])->document;
        $this->actingAs($this->manager)
            ->post(route('inventory.documents.reverse', $document), ['idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->accountant)
            ->get(route('purchasing.landed-costs.show', $landedCost))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('purchasing/landed-costs/show')
                ->has('warnings', 2)
                ->where('warnings.0', fn (string $warning): bool => str_contains($warning, $document->number) && str_contains($warning, 'RM-0001'))
                ->where('lines.0.where', null)
                ->where('can.post', false)
                ->where('can.cancel', false));

        $this->actingAs($this->accountant)
            ->post(route('purchasing.landed-costs.post', $landedCost))
            ->assertSessionHasErrors('lines');
        $this->assertSame(LandedCostStatus::Draft, $landedCost->refresh()->status);

        $this->actingAs($this->buyer)
            ->get(route('purchasing.landed-costs.show', $landedCost))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can.cancel', true));
        $this->actingAs($this->buyer)->post(route('purchasing.landed-costs.cancel', $landedCost), ['reason' => 'Receipt reversed'])->assertRedirect();
        $this->assertSame(LandedCostStatus::Cancelled, $landedCost->refresh()->status);
    }

    public function test_a_vat_only_landed_cost_obeys_the_stock_freeze_and_future_dates(): void
    {
        $landedCost = $this->newDraft(['charges' => [['charge_type' => 'import_vat', 'amount' => '500']]]);
        $settings = InventorySetting::current();
        $settings->stock_frozen_until = CarbonImmutable::today();
        $settings->save();

        try {
            app(LandedCostService::class)->post($landedCost, $this->manager);
            $this->fail('A VAT-only landed cost on a frozen date was accepted.');
        } catch (PostingDateException) {
            $this->assertSame(0, PurchaseJournalEntry::query()->where('source_id', $landedCost->id)->where('source_type', $landedCost->getMorphClass())->count());
            $this->assertSame(LandedCostStatus::Draft, $landedCost->refresh()->status);
        }

        $future = $this->newDraft(['posting_date' => now()->addDay()->toDateString(), 'charges' => [['charge_type' => 'import_vat', 'amount' => '500']]]);
        $this->expectException(PostingDateException::class);
        app(LandedCostService::class)->post($future, $this->accountant);
    }

    public function test_a_charge_that_overflows_the_peso_column_is_a_validation_error(): void
    {
        $this->features(['multi_currency' => true]);
        $charge = ['charge_type' => 'freight', 'currency' => 'USD', 'fx_rate' => '999999', 'amount' => '999999999999'];

        try {
            $this->newDraft(['charges' => [$charge]]);
            $this->fail('An amount in pesos beyond decimal(18,4) should be refused.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('charges.0.amount', $exception->errors());
        }

        $this->actingAs($this->buyer)
            ->post(route('purchasing.landed-costs.store'), $this->payload(['charges' => [$charge]]))
            ->assertSessionHasErrors('charges.0.amount');
        $this->assertSame(0, LandedCost::query()->count());

        try {
            $half = ['charge_type' => 'freight', 'currency' => 'USD', 'fx_rate' => '99999', 'amount' => '600000000'];
            $this->newDraft(['charges' => [$half, $half]]);
            $this->fail('Totals beyond decimal(18,4) should be refused.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('charges', $exception->errors());
        }
    }

    /** @return array<string, mixed> */
    private function updatePayload(): array
    {
        $payload = $this->payload();
        unset($payload['kind']);

        return $payload;
    }

    public function test_a_buyer_creates_and_edits_a_draft_through_the_routes(): void
    {
        $this->actingAs($this->buyer)->get(route('purchasing.landed-costs.create', ['kind' => 'import']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('purchasing/landed-costs/form')->has('candidates', 2)->where('candidates.0.order.number', $this->order->number));

        $response = $this->actingAs($this->buyer)->post(route('purchasing.landed-costs.store'), $this->payload(['kind' => 'import']));
        $landedCost = LandedCost::query()->latest('id')->firstOrFail();
        $response->assertRedirect(route('purchasing.landed-costs.show', $landedCost));
        $this->assertSame($this->buyer->id, $landedCost->created_by);

        $update = $this->updatePayload();
        $update['charges'] = [['charge_type' => 'duty', 'amount' => '1000']];
        $this->actingAs($this->buyer)->put(route('purchasing.landed-costs.update', $landedCost), $update)->assertRedirect();
        $this->assertSame('1000.0000', $landedCost->refresh()->total_cost);
        $this->assertSame(1, $landedCost->charges()->count());
        $this->actingAs($this->buyer)->get(route('purchasing.landed-costs.edit', $landedCost))->assertOk();
    }

    public function test_the_order_page_lists_its_landed_costs(): void
    {
        $landedCost = $this->newDraft();

        $this->actingAs($this->accountant)->get(route('purchasing.orders.show', $this->order))
            ->assertInertia(fn (Assert $page) => $page->where('landedCosts.enabled', true)->where('landedCosts.items.0.number', $landedCost->number));
    }

    public function test_switching_the_feature_off_hides_it_and_refuses_the_routes(): void
    {
        $landedCost = $this->newDraft();
        $this->features(['imports_landed_cost' => false]);
        $this->actingAs($this->accountant);

        $this->get(route('purchasing.landed-costs.index'))->assertNotFound();
        $this->get(route('purchasing.landed-costs.show', $landedCost))->assertNotFound();
        $this->post(route('purchasing.landed-costs.post', $landedCost))->assertNotFound();
        $this->actingAs($this->buyer)->get(route('purchasing.landed-costs.create'))->assertNotFound();
        $this->post(route('purchasing.landed-costs.store'), $this->payload())->assertNotFound();
        $this->get(route('purchasing.orders.show', $this->order))
            ->assertInertia(fn (Assert $page) => $page->where('purchasing.features.imports_landed_cost', false)->where('landedCosts.enabled', false));
        $this->assertSame(LandedCostStatus::Draft, $landedCost->refresh()->status);
    }

    public function test_money_is_masked_without_the_prices_key_and_the_preview_needs_costs(): void
    {
        $landedCost = $this->newDraft();
        $viewer = $this->userWith(['purchasing.orders.view']);

        $this->actingAs($viewer)->get(route('purchasing.landed-costs.show', $landedCost))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('totals.cost', null)
                ->where('charges.0.amount', null)
                ->where('lines.0.basis_value', null)
                ->where('lines.0.allocated', null)
                ->where('lines.0.where', null)
                ->where('can.post', false));

        $this->actingAs($viewer)->get(route('purchasing.landed-costs.index', ['kind' => 'local']))
            ->assertInertia(fn (Assert $page) => $page->where('canViewPrices', false)->where('landedCosts.data.0.total_cost', null));

        $costsOnly = $this->userWith(['inventory.costs.view']);
        $this->actingAs($costsOnly)->get(route('purchasing.landed-costs.show', $landedCost))
            ->assertInertia(fn (Assert $page) => $page->where('totals.cost', null)->where('lines.0.where.on_hand', '4,240.67'));
    }

    public function test_the_index_has_tabs_per_kind_and_status(): void
    {
        $this->newDraft();
        $this->newDraft(['kind' => 'import']);

        $this->actingAs($this->accountant)->get(route('purchasing.landed-costs.index', ['kind' => 'import']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('kind', 'import')
                ->where('kindTabs.0.count', 1)
                ->where('kindTabs.1.count', 1)
                ->has('landedCosts.data', 1)
                ->where('statusTabs.1.count', 1));
    }
}
