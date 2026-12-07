<?php

namespace Database\Seeders;

use App\Approvals\ApprovalService;
use App\Inventory\Enums\Tracking;
use App\Models\ApprovalStep;
use App\Models\Company;
use App\Models\Item;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Purchasing\Enums\ApprovalStepStatus;
use App\Purchasing\PurchaseOrderService;
use App\Purchasing\ReceivingService;
use App\Purchasing\SupplierInvoiceService;
use Illuminate\Database\Seeder;

/**
 * Local demo of receiving and supplier invoicing, through the real services: a fully received order with a
 * matched and posted invoice, a partially received one, an invoice in price exception, and a draft debit
 * memo from over-billing. Runs after the other demo documents and adds its own orders, so it also works on a
 * database that was seeded before invoicing existed; it does nothing once its orders are there.
 */
class PurchasingDemoBillingSeeder extends Seeder
{
    private const string MARKER = 'Demo billing';

    private User $buyer;

    private User $clerk;

    private User $finance;

    /** @var array<string, User> */
    private array $approvers = [];

    public function run(): void
    {
        $companyId = Company::current()->id;

        if (PurchaseOrder::query()->where('company_id', $companyId)->where('notes', 'like', self::MARKER.'%')->exists()) {
            return;
        }

        $buyer = User::query()->where('email', 'j.reyes@example.com')->first();
        $clerk = User::query()->where('email', 't.garcia@example.com')->first();
        $location = Location::query()->where('company_id', $companyId)->where('code', 'like', '%/RCV')->orderBy('id')->first();
        $items = Item::query()->where('company_id', $companyId)->get()->keyBy('sku');
        $suppliers = Supplier::query()->where('company_id', $companyId)->get()->keyBy('code');

        foreach (['PK-BOX', 'PK-BTL', 'RM-SUGAR', 'RM-OIL'] as $sku) {
            if (! $items->has($sku)) {
                return; // inventory demo data is not loaded
            }
        }

        if ($buyer === null || $clerk === null || $location === null || ! $suppliers->has('PPS') || ! $suppliers->has('SWC') || ! $suppliers->has('DFC')) {
            return; // the purchasing demo documents are not loaded
        }

        $this->buyer = $buyer;
        $this->clerk = $clerk;
        $this->finance = User::query()->where('email', 'l.tan@example.com')->firstOrFail();
        $this->approvers = [
            'department_head' => User::query()->where('email', 'm.santos@example.com')->firstOrFail(),
            'ops_head' => User::query()->where('email', 'r.cruz@example.com')->firstOrFail(),
            'finance' => $this->finance,
        ];
        $invoices = app(SupplierInvoiceService::class);

        // 1. Received in full; the invoice matches three-way and is posted, so the order is billed.
        $billed = $this->sentOrder($suppliers['PPS'], $items['PK-BOX'], '1000', '14', 'fully received, invoice posted');
        $this->receive($billed, $location, '1000');
        $invoice = $invoices->create($this->buyer, $this->invoice($billed, 'PPS-INV-20418', '1000', '14'), true);
        $invoices->post($invoice, $this->finance);

        // 2. Partly received: the order stays open for the rest.
        $partial = $this->sentOrder($suppliers['PPS'], $items['PK-BTL'], '5000', '8.50', 'partly received');
        $this->receive($partial, $location, '3000');

        // 3. Price exception: billed 6.5% above the PO price, waiting for a decision.
        $price = $this->sentOrder($suppliers['SWC'], $items['RM-SUGAR'], '1000', '62', 'invoice in price exception');
        $this->receive($price, $location, '1000');
        $invoices->create($this->buyer, $this->invoice($price, 'SWC-7731', '1000', '66'), true);

        // 4. Over-billed qty paid at the received qty: the invoice is cut back and a draft debit memo claims the rest.
        $short = $this->sentOrder($suppliers['DFC'], $items['RM-OIL'], '400', '98', 'short delivery, draft debit memo');
        $this->receive($short, $location, '380');
        $overbilled = $invoices->create($this->buyer, $this->invoice($short, 'DFC-2290', '400', '98'), true);
        $invoices->payAtPoPrice($overbilled, $this->buyer);
    }

    private function sentOrder(Supplier $supplier, Item $item, string $qty, string $price, string $note): PurchaseOrder
    {
        $orders = app(PurchaseOrderService::class);
        $order = $orders->createDraft($this->buyer, [
            'supplier_id' => $supplier->id,
            'order_date' => now()->subDays(5)->toDateString(),
            'expected_date' => now()->addDays(5)->toDateString(),
            'notes' => self::MARKER.': '.$note.'.',
            'lines' => [[
                'line_type' => 'stock',
                'item_id' => $item->id,
                'qty' => $qty,
                'uom_id' => $item->base_uom_id,
                'unit_price' => $price,
                'vat_type' => 'vatable',
                'ewt_atc' => 'WC158',
            ]],
        ]);
        $orders->submit($order, $this->buyer);
        $this->approveAll($order);
        $orders->send($order->refresh(), $this->buyer);

        return $order->refresh()->load('lines');
    }

    private function receive(PurchaseOrder $order, Location $location, string $qty): void
    {
        $line = $order->lines[0];
        $item = Item::query()->findOrFail($line->item_id);

        app(ReceivingService::class)->receiveGoods($order, $this->clerk, [
            'posting_date' => now()->subDays(2)->toDateString(),
            'lines' => [[
                'row' => 0,
                'purchase_order_line_id' => $line->id,
                'qty' => $qty,
                'uom_id' => (int) $line->uom_id,
                'to_location_id' => $location->id,
                'lot_no' => $item->tracking === Tracking::None ? null : 'DEMO-'.$order->number,
                'expiry_date' => $item->has_expiry ? now()->addDays(240)->toDateString() : null,
            ]],
        ], 'demo-billing-'.$order->number);
    }

    /** @return array<string, mixed> */
    private function invoice(PurchaseOrder $order, string $number, string $qty, string $price): array
    {
        return [
            'supplier_invoice_no' => $number,
            'invoice_date' => now()->subDay()->toDateString(),
            'lines' => [['purchase_order_line_id' => $order->lines[0]->id, 'qty' => $qty, 'unit_price' => $price]],
        ];
    }

    /** Approve every waiting step with the demo user of the step's role. */
    private function approveAll(PurchaseOrder $order): void
    {
        $approvals = app(ApprovalService::class);
        $type = $order->approvalDocumentType();

        while (($step = ApprovalStep::query()->where('document_type', $type)->where('document_id', $order->id)->where('status', ApprovalStepStatus::Waiting)->first()) !== null) {
            $key = $step->approver_role_id === null ? 'finance' : (string) Role::query()->whereKey($step->approver_role_id)->value('key');
            $approvals->approve($order->refresh(), $this->approvers[$key] ?? $this->approvers['finance'], null, $step);
        }
    }
}
