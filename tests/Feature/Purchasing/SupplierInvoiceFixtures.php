<?php

namespace Tests\Feature\Purchasing;

use App\Inventory\InventoryBootstrapper;
use App\Models\Company;
use App\Models\Item;
use App\Models\PurchaseJournalEntry;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\PurchaseOrderService;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/**
 * Purchase orders, suppliers and people for the supplier invoice tests. Receipts are simulated by setting
 * qty_received directly (receiving is built separately).
 */
trait SupplierInvoiceFixtures
{
    private User $buyer;

    private User $accountant;

    private User $finance;

    private Supplier $supplier;

    private Item $bottle;

    private Item $label;

    private function setUpInvoiceFixtures(): void
    {
        $this->withoutVite();
        app(InventoryBootstrapper::class)->ensureForCompany(Company::current());
        $this->buyer = User::factory()->withRole('buyer')->create(['name' => 'J. Reyes']);
        $this->accountant = User::factory()->withRole('accountant')->create(['name' => 'M. Santos']);
        $this->finance = User::factory()->withRole('finance')->create(['name' => 'A. Cruz']);
        $this->supplier = Supplier::factory()->create(['code' => 'PPS', 'name' => 'Pacific Pack & Supply Inc.', 'tin' => '123-456-789-00000']);
        $this->bottle = Item::factory()->create(['sku' => 'PK-0010', 'name' => 'Glass bottle 320 ml']);
        $this->label = Item::factory()->create(['sku' => 'PK-0012', 'name' => 'Label']);
    }

    /**
     * A sent order for 18,000 bottles and 20,000 labels (or a single service line), with the given qty received.
     *
     * @param  list<string>  $received
     * @param  list<string>  $prices
     */
    private function sentOrder(array $received, ?Supplier $supplier = null, string $currency = 'PHP', string $fxRate = '1', array $prices = ['8.50', '0.45']): PurchaseOrder
    {
        $order = $this->draftOrder($supplier, $currency, $fxRate, $prices);
        $order->status = PurchaseOrderStatus::Sent;
        $order->save();

        foreach ($order->lines as $index => $line) {
            $line->qty_received = $received[$index] ?? '0';
            $line->save();
        }

        return $order->refresh();
    }

    /** @param list<string> $prices */
    private function draftOrder(?Supplier $supplier = null, string $currency = 'PHP', string $fxRate = '1', array $prices = ['8.50', '0.45']): PurchaseOrder
    {
        return app(PurchaseOrderService::class)->createDraft($this->buyer, [
            'supplier_id' => ($supplier ?? $this->supplier)->id,
            'order_date' => now()->toDateString(),
            'currency' => $currency,
            'fx_rate' => $fxRate,
            'lines' => [
                ['line_type' => 'stock', 'item_id' => $this->bottle->id, 'qty' => '18000', 'uom_id' => $this->bottle->base_uom_id, 'unit_price' => $prices[0], 'vat_type' => 'vatable', 'ewt_atc' => 'WC158'],
                ['line_type' => 'stock', 'item_id' => $this->label->id, 'qty' => '20000', 'uom_id' => $this->label->base_uom_id, 'unit_price' => $prices[1], 'vat_type' => 'vatable', 'ewt_atc' => 'WC158'],
            ],
        ]);
    }

    /** A sent order with one service line (1 job of ₱33,600 incl. nothing else), nothing accepted yet. */
    private function serviceOrder(): PurchaseOrder
    {
        $order = app(PurchaseOrderService::class)->createDraft($this->buyer, [
            'supplier_id' => $this->supplier->id,
            'order_date' => now()->toDateString(),
            'lines' => [
                ['line_type' => 'service', 'description' => 'Plant deep cleaning', 'expense_account' => '6420', 'qty' => '1', 'uom_label' => 'job', 'unit_price' => '30000', 'vat_type' => 'vatable', 'ewt_atc' => 'WC160'],
            ],
        ]);
        $order->status = PurchaseOrderStatus::Sent;
        $order->save();

        return $order->refresh();
    }

    /** @param array<string, mixed> $attributes */
    private function otherSupplier(array $attributes = []): Supplier
    {
        return Supplier::factory()->create(['name' => 'Sweet Co', ...$attributes]);
    }

    /**
     * @param  list<array{string, string}>  $rows  [qty, unit price] per PO line, in line order
     * @return array<string, mixed>
     */
    private function invoicePayload(PurchaseOrder $order, array $rows, ?string $number = null): array
    {
        $lines = [];

        foreach ($rows as $index => [$qty, $price]) {
            $lines[] = ['purchase_order_line_id' => $order->lines[$index]->id, 'qty' => $qty, 'unit_price' => $price];
        }

        return [
            'supplier_invoice_no' => $number ?? 'INV-'.fake()->unique()->numerify('#####'),
            'invoice_date' => now()->toDateString(),
            'lines' => $lines,
        ];
    }

    /**
     * @param  Collection<int, PurchaseJournalEntry>  $entries
     * @return array<string, string>
     */
    private function debits(Collection $entries): array
    {
        return $this->sumBy($entries, 'debit_account');
    }

    /**
     * @param  Collection<int, PurchaseJournalEntry>  $entries
     * @return array<string, string>
     */
    private function credits(Collection $entries): array
    {
        return $this->sumBy($entries, 'credit_account');
    }

    /** @param Collection<int, PurchaseJournalEntry> $entries */
    private function assertBalanced(Collection $entries): void
    {
        $debit = BigDecimal::zero();
        $credit = BigDecimal::zero();

        foreach ($this->debits($entries) as $amount) {
            $debit = $debit->plus($amount);
        }

        foreach ($this->credits($entries) as $amount) {
            $credit = $credit->plus($amount);
        }

        $this->assertTrue($debit->isEqualTo($credit), "Debits {$debit} ≠ credits {$credit}.");
    }

    /**
     * @param  Collection<int, PurchaseJournalEntry>  $entries
     * @return array<string, string>
     */
    private function sumBy(Collection $entries, string $column): array
    {
        $sums = [];

        foreach ($entries as $entry) {
            $account = (string) $entry->{$column};
            $sums[$account] = (string) BigDecimal::of($sums[$account] ?? '0')->plus($entry->amount)->toScale(4);
        }

        return $sums;
    }
}
