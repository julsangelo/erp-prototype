<?php

namespace Tests\Support;

use App\Approvals\ApprovalRegistry;
use App\Approvals\ApprovalService;
use App\Inventory\DocumentService;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\ItemClass;
use App\Inventory\InventoryBootstrapper;
use App\Inventory\PostingService;
use App\Manufacturing\BomService;
use App\Models\ApprovalStep;
use App\Models\BlanketAgreement;
use App\Models\Company;
use App\Models\DebitMemo;
use App\Models\Department;
use App\Models\DropshipConfirmation;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\LandedCost;
use App\Models\Location;
use App\Models\ProductionOrder;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseRequest;
use App\Models\PurchasingSetting;
use App\Models\ReasonCode;
use App\Models\Rfq;
use App\Models\RfqQuote;
use App\Models\Role;
use App\Models\StockDocumentLine;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierPrice;
use App\Models\User;
use App\Models\VendorReturn;
use App\Purchasing\BlanketAgreementService;
use App\Purchasing\DropshipService;
use App\Purchasing\Enums\ApprovalDocumentType;
use App\Purchasing\Enums\LineType;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\VendorReturnStatus;
use App\Purchasing\LandedCostService;
use App\Purchasing\PurchaseOrderService;
use App\Purchasing\PurchaseRequestService;
use App\Purchasing\ReceivingService;
use App\Purchasing\RfqService;
use App\Purchasing\SubcontractService;
use App\Purchasing\SupplierInvoiceService;
use App\Purchasing\VendorReturnService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Purchasing rows, URLs and valid payloads for RoutePermissionMatrixTest.
 */
final class PurchasingRouteFixtures
{
    private static ?PurchaseOrder $receivingOrder = null;

    /** @return array<string, array{string, string|list<string>}> route name => [method, permission key, or a list meaning any-of] */
    public static function matrix(): array
    {
        return [
            'purchasing.settings.edit' => ['get', 'purchasing.settings.manage'],
            'purchasing.settings.update' => ['put', 'purchasing.settings.manage'],
            'purchasing.approval-rules.update' => ['put', 'purchasing.settings.manage'],
            'purchasing.departments.store' => ['post', 'purchasing.settings.manage'],
            'purchasing.departments.update' => ['put', 'purchasing.settings.manage'],
            'purchasing.suppliers.index' => ['get', 'purchasing.orders.view'],
            'purchasing.suppliers.show' => ['get', 'purchasing.orders.view'],
            'purchasing.suppliers.create' => ['get', 'purchasing.suppliers.manage'],
            'purchasing.suppliers.store' => ['post', 'purchasing.suppliers.manage'],
            'purchasing.suppliers.edit' => ['get', 'purchasing.suppliers.manage'],
            'purchasing.suppliers.update' => ['put', 'purchasing.suppliers.manage'],
            'purchasing.suppliers.archive' => ['post', 'purchasing.suppliers.manage'],
            'purchasing.suppliers.prices.store' => ['post', 'purchasing.suppliers.manage'],
            'purchasing.supplier-prices.update' => ['put', 'purchasing.suppliers.manage'],
            'purchasing.supplier-prices.archive' => ['post', 'purchasing.suppliers.manage'],
            'purchasing.requests.index' => ['get', 'purchasing.requests.view'],
            'purchasing.requests.show' => ['get', 'purchasing.requests.view'],
            'purchasing.requests.create' => ['get', 'purchasing.requests.create'],
            'purchasing.requests.store' => ['post', 'purchasing.requests.create'],
            'purchasing.requests.update' => ['put', 'purchasing.requests.create'],
            'purchasing.requests.submit' => ['post', 'purchasing.requests.create'],
            'purchasing.requests.cancel' => ['post', 'purchasing.requests.create'],
            'purchasing.approvals.index' => ['get', ['purchasing.requests.approve', 'purchasing.orders.approve', 'purchasing.returns.manage']],
            'purchasing.approvals.approve' => ['post', 'purchasing.orders.approve'],
            'purchasing.approvals.reject' => ['post', 'purchasing.orders.approve'],
            'purchasing.orders.index' => ['get', 'purchasing.orders.view'],
            'purchasing.orders.show' => ['get', 'purchasing.orders.view'],
            'purchasing.orders.export' => ['get', 'purchasing.orders.view'],
            'purchasing.orders.create' => ['get', 'purchasing.orders.create'],
            'purchasing.orders.store' => ['post', 'purchasing.orders.create'],
            'purchasing.orders.edit' => ['get', 'purchasing.orders.create'],
            'purchasing.orders.update' => ['put', 'purchasing.orders.create'],
            'purchasing.orders.submit' => ['post', 'purchasing.orders.create'],
            'purchasing.orders.cancel' => ['post', 'purchasing.orders.create'],
            'purchasing.orders.amend' => ['post', 'purchasing.orders.create'],
            'purchasing.orders.send' => ['post', 'purchasing.orders.send'],
            'purchasing.orders.receive.create' => ['get', 'inventory.documents.create'],
            'purchasing.orders.receive.store' => ['post', 'inventory.documents.create'],
            'purchasing.orders.receipts.request-approval' => ['post', 'inventory.documents.create'],
            'purchasing.orders.deliveries.store' => ['post', 'inventory.documents.create'],
            'purchasing.orders.acceptances.store' => ['post', 'inventory.documents.create'],
            'purchasing.orders.close' => ['post', 'purchasing.orders.create'],
            'purchasing.invoices.index' => ['get', 'purchasing.orders.view'],
            'purchasing.invoices.show' => ['get', 'purchasing.orders.view'],
            'purchasing.invoices.create' => ['get', 'purchasing.orders.create'],
            'purchasing.invoices.store' => ['post', 'purchasing.orders.create'],
            'purchasing.invoices.edit' => ['get', 'purchasing.orders.create'],
            'purchasing.invoices.update' => ['put', 'purchasing.orders.create'],
            'purchasing.invoices.match' => ['post', 'purchasing.orders.create'],
            'purchasing.invoices.hold' => ['post', 'purchasing.orders.create'],
            'purchasing.invoices.request-credit-memo' => ['post', 'purchasing.orders.create'],
            'purchasing.invoices.debit-memo' => ['post', 'purchasing.orders.create'],
            'purchasing.invoices.cancel' => ['post', 'purchasing.orders.create'],
            'purchasing.invoices.accept-difference' => ['post', 'purchasing.match.override'],
            'purchasing.invoices.post' => ['post', 'accounting.journals.post'],
            'purchasing.invoices.void' => ['post', 'accounting.journals.post'],
            'purchasing.invoices.export-ewt' => ['get', 'accounting.journals.post'],
            'purchasing.exceptions.index' => ['get', 'purchasing.orders.view'],
            'purchasing.debit-memos.index' => ['get', 'purchasing.orders.view'],
            'purchasing.debit-memos.show' => ['get', 'purchasing.orders.view'],
            'purchasing.debit-memos.post' => ['post', 'accounting.journals.post'],
            'purchasing.returns.index' => ['get', ['purchasing.returns.manage', 'purchasing.orders.view']],
            'purchasing.returns.create' => ['get', 'purchasing.returns.manage'],
            'purchasing.returns.store' => ['post', 'purchasing.returns.manage'],
            'purchasing.returns.show' => ['get', ['purchasing.returns.manage', 'purchasing.orders.view']],
            'purchasing.returns.submit' => ['post', 'purchasing.returns.manage'],
            'purchasing.returns.ship' => ['post', 'purchasing.returns.manage'],
            'purchasing.returns.cancel' => ['post', 'purchasing.returns.manage'],
            'purchasing.returns.refunded' => ['post', 'purchasing.returns.manage'],
            'purchasing.rfqs.index' => ['get', ['purchasing.rfq.manage', 'purchasing.orders.view']],
            'purchasing.rfqs.show' => ['get', ['purchasing.rfq.manage', 'purchasing.orders.view']],
            'purchasing.rfqs.compare' => ['get', ['purchasing.rfq.manage', 'purchasing.orders.view']],
            'purchasing.rfqs.export' => ['get', ['purchasing.rfq.manage', 'purchasing.orders.view']],
            'purchasing.rfqs.create' => ['get', 'purchasing.rfq.manage'],
            'purchasing.rfqs.store' => ['post', 'purchasing.rfq.manage'],
            'purchasing.rfqs.edit' => ['get', 'purchasing.rfq.manage'],
            'purchasing.rfqs.update' => ['put', 'purchasing.rfq.manage'],
            'purchasing.rfqs.send' => ['post', 'purchasing.rfq.manage'],
            'purchasing.rfqs.reply' => ['post', 'purchasing.rfq.manage'],
            'purchasing.rfqs.decline' => ['post', 'purchasing.rfq.manage'],
            'purchasing.rfqs.close' => ['post', 'purchasing.rfq.manage'],
            'purchasing.rfqs.award' => ['post', 'purchasing.rfq.manage'],
            'purchasing.rfqs.cancel' => ['post', 'purchasing.rfq.manage'],
            'purchasing.agreements.index' => ['get', ['purchasing.agreements.manage', 'purchasing.orders.view']],
            'purchasing.agreements.show' => ['get', ['purchasing.agreements.manage', 'purchasing.orders.view']],
            'purchasing.agreements.create' => ['get', 'purchasing.agreements.manage'],
            'purchasing.agreements.store' => ['post', 'purchasing.agreements.manage'],
            'purchasing.agreements.edit' => ['get', 'purchasing.agreements.manage'],
            'purchasing.agreements.update' => ['put', 'purchasing.agreements.manage'],
            'purchasing.agreements.activate' => ['post', 'purchasing.agreements.manage'],
            'purchasing.agreements.close' => ['post', 'purchasing.agreements.manage'],
            'purchasing.landed-costs.index' => ['get', ['purchasing.orders.view', 'inventory.costs.view']],
            'purchasing.landed-costs.create' => ['get', 'purchasing.orders.create'],
            'purchasing.landed-costs.store' => ['post', 'purchasing.orders.create'],
            'purchasing.landed-costs.show' => ['get', ['purchasing.orders.view', 'inventory.costs.view']],
            'purchasing.landed-costs.edit' => ['get', 'purchasing.orders.create'],
            'purchasing.landed-costs.update' => ['put', 'purchasing.orders.create'],
            'purchasing.landed-costs.post' => ['post', 'accounting.journals.post'],
            'purchasing.landed-costs.cancel' => ['post', 'purchasing.orders.create'],
            'purchasing.orders.dropship.create' => ['get', 'inventory.documents.create'],
            'purchasing.orders.dropship.store' => ['post', 'inventory.documents.create'],
            'purchasing.dropship.index' => ['get', 'purchasing.orders.view'],
            'purchasing.dropship.export' => ['get', 'purchasing.orders.view'],
            'purchasing.dropship.photo' => ['get', 'purchasing.orders.view'],
            'purchasing.dropship.billed' => ['post', 'accounting.journals.post'],
            'purchasing.subcontractors.index' => ['get', 'purchasing.orders.view'],
            'purchasing.orders.subcontract.send-components' => ['post', 'inventory.documents.post'],
            'purchasing.orders.subcontract.return-components' => ['post', 'inventory.documents.post'],
            'purchasing.orders.subcontract.write-off' => ['post', 'inventory.documents.post'],
            'purchasing.orders.subcontract.receive' => ['post', 'inventory.documents.create'],
        ];
    }

    public static function url(string $name): string
    {
        return match ($name) {
            'purchasing.departments.update' => route($name, Department::factory()->create()),
            'purchasing.suppliers.show', 'purchasing.suppliers.edit', 'purchasing.suppliers.update', 'purchasing.suppliers.archive' => route($name, Supplier::factory()->create()),
            'purchasing.suppliers.prices.store' => route($name, Supplier::factory()->create()),
            'purchasing.supplier-prices.update', 'purchasing.supplier-prices.archive' => route($name, self::price()),
            'purchasing.requests.show', 'purchasing.requests.update', 'purchasing.requests.submit', 'purchasing.requests.cancel' => route($name, self::draftRequest()),
            'purchasing.approvals.approve', 'purchasing.approvals.reject' => route($name, self::waitingOrderStep()),
            'purchasing.orders.show', 'purchasing.orders.edit', 'purchasing.orders.update', 'purchasing.orders.submit', 'purchasing.orders.cancel' => route($name, self::order(PurchaseOrderStatus::Draft)),
            'purchasing.orders.send' => route($name, self::order(PurchaseOrderStatus::Approved)),
            'purchasing.orders.amend' => route($name, self::order(PurchaseOrderStatus::Sent)),
            'purchasing.orders.receipts.request-approval' => self::receiptApprovalUrl(),
            'purchasing.orders.receive.create', 'purchasing.orders.receive.store', 'purchasing.orders.deliveries.store',
            'purchasing.orders.acceptances.store', 'purchasing.orders.close' => route($name, self::receivingOrder()),
            'purchasing.invoices.show', 'purchasing.invoices.edit', 'purchasing.invoices.update', 'purchasing.invoices.match', 'purchasing.invoices.cancel' => route($name, self::invoice('draft')),
            'purchasing.invoices.hold', 'purchasing.invoices.request-credit-memo', 'purchasing.invoices.debit-memo', 'purchasing.invoices.accept-difference' => route($name, self::invoice('exception')),
            'purchasing.invoices.post' => route($name, self::invoice('matched')),
            'purchasing.invoices.void' => route($name, self::invoice('posted')),
            'purchasing.debit-memos.show', 'purchasing.debit-memos.post' => route($name, self::debitMemo()),
            'purchasing.returns.create', 'purchasing.returns.store' => route($name, self::returnOrder()),
            'purchasing.returns.show', 'purchasing.returns.submit', 'purchasing.returns.cancel' => route($name, self::vendorReturn(VendorReturnStatus::Draft)),
            'purchasing.returns.ship' => route($name, self::vendorReturn(VendorReturnStatus::Approved)),
            'purchasing.returns.refunded' => route($name, self::vendorReturn(VendorReturnStatus::Shipped)),
            'purchasing.rfqs.show', 'purchasing.rfqs.compare', 'purchasing.rfqs.export', 'purchasing.rfqs.edit', 'purchasing.rfqs.update', 'purchasing.rfqs.send', 'purchasing.rfqs.cancel' => route($name, self::rfq('draft')),
            'purchasing.rfqs.close' => route($name, self::rfq('sent')),
            'purchasing.rfqs.reply', 'purchasing.rfqs.decline' => route($name, ['rfq' => self::rfq('sent'), 'quote' => self::$rfqQuote]),
            'purchasing.rfqs.award' => route($name, self::rfq('replied')),
            'purchasing.agreements.show', 'purchasing.agreements.edit', 'purchasing.agreements.update', 'purchasing.agreements.activate' => route($name, self::agreement('draft')),
            'purchasing.agreements.close' => route($name, self::agreement('active')),
            'purchasing.landed-costs.show', 'purchasing.landed-costs.edit', 'purchasing.landed-costs.update', 'purchasing.landed-costs.post', 'purchasing.landed-costs.cancel' => route($name, self::landedCost()),
            'purchasing.landed-costs.create', 'purchasing.landed-costs.store', 'purchasing.landed-costs.index' => self::landedCostsOn(route($name)),
            'purchasing.orders.dropship.create', 'purchasing.orders.dropship.store' => route($name, self::dropshipOrder()),
            'purchasing.dropship.index', 'purchasing.dropship.export' => self::dropshipOn(route($name)),
            'purchasing.dropship.photo', 'purchasing.dropship.billed' => route($name, self::dropshipConfirmation()),
            'purchasing.subcontractors.index' => self::subcontractingOn(route($name)),
            'purchasing.orders.subcontract.send-components', 'purchasing.orders.subcontract.return-components',
            'purchasing.orders.subcontract.write-off', 'purchasing.orders.subcontract.receive' => route($name, self::subcontractOrder()),
            default => route($name),
        };
    }

    /** @return array<string, mixed> */
    public static function payload(string $name): array
    {
        $supplier = [
            'code' => 'MATRIX-1',
            'name' => 'Matrix Supplier',
            'vat_status' => 'vat',
            'payment_terms_days' => 30,
            'match_mode' => 'three_way',
            'default_line_type' => 'stock',
            'is_preferred' => false,
        ];

        return match ($name) {
            'purchasing.settings.update' => [
                'business_profile' => 'manufacturing',
                'features' => ['stock_lines', 'approval_matrix'],
                'default_match_mode' => 'three_way',
                'qty_tolerance_pct' => 2,
                'price_tolerance_pct' => 1,
                'price_tolerance_amount' => 500,
                'prices_include_vat' => false,
                'ewt_enabled' => true,
            ],
            'purchasing.approval-rules.update' => [
                'document_type' => 'purchase_order',
                'bands' => [['department_id' => null, 'min_amount' => '0', 'max_amount' => null, 'approver_role_ids' => [Role::forKey('finance')->id]]],
            ],
            'purchasing.departments.store' => ['code' => 'MATRIX', 'name' => 'Matrix department'],
            'purchasing.departments.update' => ['code' => 'MATRIX', 'name' => 'Matrix department', 'status' => 'active'],
            'purchasing.suppliers.store', 'purchasing.suppliers.update' => $supplier,
            'purchasing.approvals.reject' => ['comment' => 'Not in the budget.'],
            'purchasing.orders.store', 'purchasing.orders.update' => self::orderPayload(Supplier::factory()->create()->id),
            'purchasing.orders.amend' => [...self::orderPayload(null), 'change_note' => 'Matrix amendment'],
            'purchasing.orders.cancel' => ['reason' => 'Supplier cannot deliver.'],
            'purchasing.returns.store' => [
                'settlement' => 'debit_memo',
                'reason' => 'Failed QC.',
                'lines' => [['stock_document_line_id' => StockDocumentLine::query()->where('purchase_order_line_id', self::$returnOrder?->lines()->value('id'))->value('id'), 'qty' => '2']],
            ],
            'purchasing.returns.cancel' => ['reason' => 'Supplier took it back.'],
            'purchasing.rfqs.store', 'purchasing.rfqs.update' => self::rfqPayload(),
            'purchasing.rfqs.cancel' => ['reason' => 'Not needed any more.'],
            'purchasing.rfqs.reply' => [
                'lead_time_days' => 5,
                'lines' => [['rfq_line_id' => (int) self::$rfqQuote?->lines()->value('rfq_line_id'), 'unit_price' => '9.5']],
            ],
            'purchasing.rfqs.award' => ['quote_id' => self::$rfqQuote?->id],
            'purchasing.agreements.store', 'purchasing.agreements.update' => self::agreementPayload(),
            'purchasing.agreements.close' => ['reason' => 'Fully used.'],
            'purchasing.landed-costs.cancel' => ['reason' => 'Wrong shipment.'],
            'purchasing.landed-costs.store' => ['kind' => 'import', ...self::landedCostPayload()],
            'purchasing.landed-costs.update' => self::landedCostPayload(),
            'purchasing.orders.close' => ['reason' => 'Rest is not coming.'],
            'purchasing.orders.dropship.store' => [
                'delivered_on' => now()->toDateString(),
                'received_by_name' => 'Ana Lim',
                'supplier_dr_no' => 'DR-1',
                'idempotency_key' => (string) Str::uuid(),
                'lines' => [['purchase_order_line_id' => (int) self::$dropshipOrder?->lines()->value('id'), 'qty' => '1']],
            ],
            'purchasing.dropship.billed' => ['billed_reference' => 'CI-1'],
            'purchasing.orders.subcontract.send-components', 'purchasing.orders.subcontract.return-components' => self::componentsPayload(),
            'purchasing.orders.subcontract.write-off' => [...self::componentsPayload(), 'reason_code_id' => ReasonCode::query()->where('status', 'active')->orderBy('id')->value('id')],
            'purchasing.orders.subcontract.receive' => [
                'purchase_order_line_id' => self::$subcontractOrder?->lines()->value('id'),
                'good_qty' => '1',
                'date' => now()->toDateString(),
                'idempotency_key' => (string) Str::uuid(),
            ],
            'purchasing.orders.receive.store' => [
                'posting_date' => now()->toDateString(),
                'lines' => [[
                    'purchase_order_line_id' => self::receivingLine(LineType::Stock)->id,
                    'qty' => '1',
                    'uom_id' => self::item()->base_uom_id,
                    'to_location_id' => Location::query()->where('code', 'MAIN/RCV')->value('id'),
                ]],
            ],
            'purchasing.orders.deliveries.store' => [
                'purchase_order_line_id' => self::receivingLine(LineType::NonStock)->id,
                'qty' => '1',
                'received_at' => now()->toDateString(),
            ],
            'purchasing.orders.acceptances.store' => [
                'purchase_order_line_id' => self::receivingLine(LineType::Service)->id,
                'pct' => '50',
                'accepted_at' => now()->toDateString(),
            ],
            'purchasing.invoices.store' => self::invoicePayload(self::receivedOrderLine()->id),
            'purchasing.invoices.update' => self::invoicePayload(self::$invoiceLineId),
            'purchasing.invoices.hold' => ['reason' => 'Waiting for the delivery receipt.'],
            'purchasing.invoices.cancel', 'purchasing.invoices.void' => ['reason' => 'Entered twice.'],
            'purchasing.suppliers.prices.store', 'purchasing.supplier-prices.update' => [
                'item_id' => self::item()->id,
                'uom_id' => self::item()->base_uom_id,
                'min_qty' => '10',
                'unit_price' => '12.5',
                'valid_from' => '2026-01-01',
            ],
            'purchasing.requests.store', 'purchasing.requests.update' => [
                'needed_by' => '2026-12-31',
                'lines' => [['item_id' => self::item()->id, 'qty' => '5', 'uom_id' => self::item()->base_uom_id, 'est_unit_cost' => '10']],
            ],
            default => [],
        };
    }

    /** PO line of the invoice made by the last url() call, for the update payload. */
    private static int $invoiceLineId = 0;

    /** @return array<string, mixed> */
    private static function invoicePayload(int $orderLineId, string $price = '1250'): array
    {
        return [
            'supplier_invoice_no' => 'MTX-'.fake()->unique()->numerify('######'),
            'invoice_date' => now()->toDateString(),
            'lines' => [['purchase_order_line_id' => $orderLineId, 'qty' => '10', 'unit_price' => $price]],
        ];
    }

    /** A line of a sent purchase order with all 10 units received. */
    private static function receivedOrderLine(): PurchaseOrderLine
    {
        $line = self::order(PurchaseOrderStatus::Sent)->lines()->firstOrFail();
        $line->qty_received = '10';
        $line->save();

        return $line;
    }

    /**
     * A supplier invoice recorded by a buyer: draft, matched, posted, or a price exception.
     */
    private static function invoice(string $state): SupplierInvoice
    {
        $buyer = User::factory()->withRole('buyer')->create();
        $line = self::receivedOrderLine();
        self::$invoiceLineId = $line->id;
        $service = app(SupplierInvoiceService::class);
        $invoice = $service->create($buyer, self::invoicePayload($line->id, $state === 'exception' ? '1400' : '1250'), $state !== 'draft');

        return $state === 'posted' ? $service->post($invoice, User::factory()->withRole('accountant')->create()) : $invoice;
    }

    private static function debitMemo(): DebitMemo
    {
        return app(SupplierInvoiceService::class)->payAtPoPrice(self::invoice('exception'), User::factory()->withRole('buyer')->create());
    }

    /** @return array<string, mixed> */
    private static function orderPayload(?int $supplierId): array
    {
        return [
            'supplier_id' => $supplierId,
            'order_date' => now()->toDateString(),
            'lines' => [[
                'line_type' => 'non_stock',
                'description' => 'Shrink film roll',
                'expense_account' => '6150 Factory supplies',
                'qty' => '10',
                'uom_label' => 'rolls',
                'unit_price' => '1250',
                'vat_type' => 'vatable',
                'ewt_atc' => 'WC158',
            ]],
        ];
    }

    /**
     * A purchase order raised by a buyer, moved to the given status.
     */
    private static function order(PurchaseOrderStatus $status): PurchaseOrder
    {
        $buyer = User::factory()->withRole('buyer')->create();
        $order = app(PurchaseOrderService::class)->createDraft($buyer, self::orderPayload(Supplier::factory()->create()->id));
        $order->status = $status;
        $order->save();

        return $order;
    }

    /**
     * A sent order with a stock, a non-stock and a service line, kept for the payload of the same request.
     */
    private static function receivingOrder(): PurchaseOrder
    {
        $item = self::item();
        $payload = self::orderPayload(Supplier::factory()->create()->id);
        $payload['lines'][] = ['line_type' => 'stock', 'item_id' => $item->id, 'qty' => '10', 'uom_id' => $item->base_uom_id, 'unit_price' => '5', 'vat_type' => 'vatable'];
        $payload['lines'][] = ['line_type' => 'service', 'description' => 'Calibration', 'expense_account' => '6420', 'qty' => '1', 'uom_label' => 'job', 'unit_price' => '1000', 'vat_type' => 'vatable'];
        $order = app(PurchaseOrderService::class)->createDraft(User::factory()->withRole('buyer')->create(), $payload);
        $order->status = PurchaseOrderStatus::Sent;
        $order->save();

        return self::$receivingOrder = $order;
    }

    /** Imports and landed cost switched on (it is an optional feature), for the URL given. */
    private static function landedCostsOn(string $url): string
    {
        $settings = PurchasingSetting::current();
        $settings->features = [...$settings->featureMap(), 'imports_landed_cost' => true];
        $settings->save();

        return $url;
    }

    /** Drop-ship switched on (it is an optional feature), for the URL given. */
    private static function dropshipOn(string $url): string
    {
        $settings = PurchasingSetting::current();
        $settings->features = [...$settings->featureMap(), 'dropship' => true];
        $settings->save();

        return $url;
    }

    private static ?PurchaseOrder $dropshipOrder = null;

    /** A sent drop-ship order for 10 units of one stock item, drop-ship switched on. */
    private static function dropshipOrder(): PurchaseOrder
    {
        app(InventoryBootstrapper::class)->ensureForCompany(Company::current());
        self::dropshipOn('');
        $item = self::item();
        $order = app(PurchaseOrderService::class)->createDraft(User::factory()->withRole('buyer')->create(), [
            'supplier_id' => Supplier::factory()->create()->id,
            'order_date' => now()->toDateString(),
            'is_dropship' => true,
            'dropship_customer_name' => 'Matrix Customer',
            'dropship_address' => 'Matrix Street',
            'lines' => [['line_type' => 'stock', 'item_id' => $item->id, 'qty' => '10', 'uom_id' => $item->base_uom_id, 'unit_price' => '5', 'vat_type' => 'vatable']],
        ]);
        $order->status = PurchaseOrderStatus::Sent;
        $order->save();

        return self::$dropshipOrder = $order->refresh();
    }

    /** A delivery of 1 unit with a proof photo, confirmed by a warehouse clerk on a fresh drop-ship order. */
    private static function dropshipConfirmation(): DropshipConfirmation
    {
        Storage::fake('local');
        $order = self::dropshipOrder();

        return app(DropshipService::class)->confirm($order, User::factory()->withRole('warehouse_clerk')->create(), [
            'delivered_on' => now()->toDateString(),
            'received_by_name' => 'Ana Lim',
            'supplier_dr_no' => 'DR-1',
            'lines' => [['row' => 0, 'purchase_order_line_id' => (int) $order->lines()->value('id'), 'qty' => '1']],
        ], UploadedFile::fake()->image('dr.jpg'), (string) Str::uuid());
    }

    /** @return array<string, mixed> */
    private static function landedCostPayload(): array
    {
        $line = StockDocumentLine::query()->where('purchase_order_line_id', self::returnOrder()->lines()->value('id'))->firstOrFail();

        return [
            'split_method' => 'value',
            'posting_date' => now()->toDateString(),
            'lines' => [['stock_document_line_id' => $line->id]],
            'charges' => [['charge_type' => 'freight', 'amount' => '500']],
        ];
    }

    /** A draft import shipment raised by a buyer on a fresh received order. */
    private static function landedCost(): LandedCost
    {
        self::landedCostsOn('');

        return app(LandedCostService::class)->save(null, User::factory()->withRole('buyer')->create(), ['kind' => 'import', ...self::landedCostPayload()]);
    }

    /** Request-approval URL of a draft goods receipt that was edited above the tolerance. */
    private static function receiptApprovalUrl(): string
    {
        app(InventoryBootstrapper::class)->ensureForCompany(Company::current());
        $order = self::receivingOrder();
        $document = app(ReceivingService::class)->receiveGoods($order, User::factory()->withRole('warehouse_clerk')->create(), [
            'posting_date' => now()->toDateString(),
            'lines' => [[
                'row' => 0,
                'purchase_order_line_id' => (int) self::receivingLine(LineType::Stock)->id,
                'qty' => '1',
                'uom_id' => self::item()->base_uom_id,
                'to_location_id' => (int) Location::query()->where('code', 'MAIN/RCV')->value('id'),
            ]],
        ], null);

        // Saved within the tolerance, then edited above it: no request exists yet.
        StockDocumentLine::query()->where('document_id', $document->id)->update(['qty' => '50', 'qty_base' => '50']);

        return route('purchasing.orders.receipts.request-approval', [$order, $document]);
    }

    private static ?PurchaseOrder $returnOrder = null;

    /** A sent order whose single stock line (10 units) is received and posted, so it can be returned. */
    private static function returnOrder(): PurchaseOrder
    {
        app(InventoryBootstrapper::class)->ensureForCompany(Company::current());
        $item = self::item();
        $buyer = User::factory()->withRole('buyer')->create();
        $order = app(PurchaseOrderService::class)->createDraft($buyer, [
            'supplier_id' => Supplier::factory()->create()->id,
            'order_date' => now()->toDateString(),
            'lines' => [['line_type' => 'stock', 'item_id' => $item->id, 'qty' => '10', 'uom_id' => $item->base_uom_id, 'unit_price' => '5', 'vat_type' => 'vatable']],
        ]);
        $order->status = PurchaseOrderStatus::Sent;
        $order->save();
        app(ReceivingService::class)->receiveGoods($order, $buyer, [
            'posting_date' => now()->toDateString(),
            'lines' => [[
                'row' => 0,
                'purchase_order_line_id' => (int) $order->lines()->value('id'),
                'qty' => '10',
                'uom_id' => $item->base_uom_id,
                'to_location_id' => (int) Location::query()->where('code', 'MAIN/RCV')->value('id'),
            ]],
        ], (string) Str::uuid());

        return self::$returnOrder = $order->refresh();
    }

    /** A return of 1 unit from a fresh received order, in the given status (shipped ones are refunds). */
    private static function vendorReturn(VendorReturnStatus $status): VendorReturn
    {
        $order = self::returnOrder();
        $buyer = User::factory()->withRole('buyer')->create();
        $line = StockDocumentLine::query()->where('purchase_order_line_id', $order->lines()->value('id'))->firstOrFail();
        $service = app(VendorReturnService::class);
        $return = $service->create($order, $buyer, [
            'settlement' => $status === VendorReturnStatus::Shipped ? 'refund' : 'debit_memo',
            'reason' => 'Failed QC.',
            'lines' => [['stock_document_line_id' => $line->id, 'qty' => '1']],
        ]);

        if ($status === VendorReturnStatus::Approved || $status === VendorReturnStatus::Shipped) {
            $return->status = VendorReturnStatus::Approved;
            $return->save();
        }

        return $status === VendorReturnStatus::Shipped ? $service->ship($return, $buyer) : $return->refresh();
    }

    private static function receivingLine(LineType $type): PurchaseOrderLine
    {
        return PurchaseOrderLine::query()
            ->where('purchase_order_id', self::$receivingOrder?->id)
            ->where('line_type', $type)
            ->firstOrFail();
    }

    /**
     * A purchase-order approval step open to any role, on a document someone else created.
     */
    private static function waitingOrderStep(): ApprovalStep
    {
        FakeApprovalDocument::createTable();
        app(ApprovalRegistry::class)->register(ApprovalDocumentType::PurchaseOrder, FakeApprovalDocument::class);

        $document = FakeApprovalDocument::query()->create([
            'amount' => '1000',
            'created_by' => User::factory()->withRole('buyer')->create()->id,
        ]);
        [$step] = app(ApprovalService::class)->start($document);
        $step->approver_role_id = null;
        $step->save();

        return $step;
    }

    /** The first purchasable item, created when there is none. */
    private static function item(): Item
    {
        return Item::query()->where('is_purchasable', true)->first()
            ?? Item::factory()->create(['is_purchasable' => true]);
    }

    private static function price(): SupplierPrice
    {
        $supplier = Supplier::factory()->create();
        $item = self::item();
        $price = new SupplierPrice([
            'item_id' => $item->id,
            'uom_id' => $item->base_uom_id,
            'unit_price' => '10',
            'valid_from' => '2026-01-01',
        ]);
        $price->company_id = $supplier->company_id;
        $price->supplier_id = $supplier->id;
        $price->save();

        return $price;
    }

    private static function draftRequest(): PurchaseRequest
    {
        $item = self::item();

        return app(PurchaseRequestService::class)->createDraft(
            [],
            [['item_id' => $item->id, 'qty' => '5', 'uom_id' => $item->base_uom_id, 'est_unit_cost' => '10']],
            User::factory()->withRole('buyer')->create(),
        );
    }

    private static ?RfqQuote $rfqQuote = null;

    /** @return array<string, mixed> */
    private static function rfqPayload(): array
    {
        $item = self::item();

        return [
            'supplier_ids' => [Supplier::factory()->create()->id],
            'lines' => [['item_id' => $item->id, 'qty' => '10', 'uom_id' => $item->base_uom_id]],
        ];
    }

    /** A request in the given state: draft, sent (invited supplier) or replied (one reply recorded). */
    private static function rfq(string $state): Rfq
    {
        $buyer = User::factory()->withRole('buyer')->create();
        $service = app(RfqService::class);
        $rfq = $service->create($buyer, self::rfqPayload());
        self::$rfqQuote = $rfq->quotes()->firstOrFail();

        if ($state !== 'draft') {
            $rfq = $service->send($rfq, $buyer);
        }

        if ($state === 'replied') {
            $service->recordReply(self::$rfqQuote, $buyer, [
                'lines' => [['rfq_line_id' => (int) $rfq->lines()->value('id'), 'unit_price' => '9.5']],
            ]);
        }

        return $rfq->refresh();
    }

    /** @return array<string, mixed> */
    private static function agreementPayload(): array
    {
        $item = self::item();

        return [
            'supplier_id' => Supplier::factory()->create()->id,
            'valid_from' => '2026-01-01',
            'valid_to' => '2026-12-31',
            'lines' => [['item_id' => $item->id, 'uom_id' => $item->base_uom_id, 'qty_agreed' => '1000', 'unit_price' => '8.5', 'min_call_off_qty' => '10', 'overrun_pct' => '5']],
        ];
    }

    private static function agreement(string $state): BlanketAgreement
    {
        $buyer = User::factory()->withRole('buyer')->create();
        $service = app(BlanketAgreementService::class);
        $agreement = $service->create($buyer, self::agreementPayload());

        return $state === 'draft' ? $agreement : $service->activate($agreement, $buyer);
    }

    private static ?PurchaseOrder $subcontractOrder = null;

    /** Subcontracting switched on (it is an optional feature), for the URL given. */
    private static function subcontractingOn(string $url): string
    {
        app(InventoryBootstrapper::class)->ensureForCompany(Company::current());
        $inventory = InventorySetting::current();
        $inventory->features = [...$inventory->featureMap(), Feature::Manufacturing->value => true];
        $inventory->save();
        $settings = PurchasingSetting::current();
        $settings->features = [...$settings->featureMap(), PurchasingFeature::Subcontracting->value => true];
        $settings->save();

        return $url;
    }

    /**
     * A sent subcontract order (10 finished units, 2 components each) with its production order and 4 components
     * already at the subcontractor, kept for the payload of the same request.
     */
    private static function subcontractOrder(): PurchaseOrder
    {
        self::subcontractingOn('');
        $admin = User::factory()->admin()->create();
        $finished = Item::factory()->create(['item_class' => ItemClass::FinishedGood, 'is_purchasable' => true]);
        $component = Item::factory()->create(['item_class' => ItemClass::RawMaterial]);
        $boms = app(BomService::class);
        $boms->activate($boms->create($admin, [
            'item_id' => $finished->id,
            'output_qty' => '1',
            'output_uom_id' => $finished->base_uom_id,
            'lines' => [['component_item_id' => $component->id, 'qty' => '2', 'uom_id' => $component->base_uom_id, 'scrap_pct' => '0', 'consumption' => 'manual', 'is_phantom' => false]],
            'operations' => [],
        ]), $admin);
        $stock = Location::query()->where('code', 'MAIN/STOCK')->firstOrFail();
        app(PostingService::class)->post(app(DocumentService::class)->createDraft($admin, DocumentType::Receipt, [
            'posting_date' => now()->toDateString(),
            'lines' => [['item_id' => $component->id, 'qty' => '100', 'uom_id' => $component->base_uom_id, 'to_location_id' => $stock->id, 'unit_cost' => '10']],
        ]), $admin, (string) Str::uuid());

        $supplier = Supplier::factory()->create(['is_subcontractor' => true]);
        $subcontracts = app(SubcontractService::class);
        $subcontracts->ensureLocation($supplier);
        $order = app(PurchaseOrderService::class)->createDraft(User::factory()->withRole('buyer')->create(), [
            'supplier_id' => $supplier->id,
            'order_date' => now()->toDateString(),
            'lines' => [['line_type' => 'subcontract', 'item_id' => $finished->id, 'qty' => '10', 'uom_id' => $finished->base_uom_id, 'unit_price' => '15', 'vat_type' => 'vatable']],
        ]);
        $order->status = PurchaseOrderStatus::Sent;
        $order->save();
        $subcontracts->onApproved($order, $admin);
        $subcontracts->sendComponents($order, (int) $order->lines()->value('id'), $admin, [['item_id' => $component->id, 'qty' => '4', 'uom_id' => $component->base_uom_id]], now()->toDateString(), (string) Str::uuid());

        return self::$subcontractOrder = $order;
    }

    /** @return array<string, mixed> one component of the subcontract order made by the last url() call */
    private static function componentsPayload(): array
    {
        $production = ProductionOrder::query()->findOrFail(self::$subcontractOrder?->lines()->value('production_order_id'));
        $material = $production->materials()->with('item')->firstOrFail();

        return [
            'purchase_order_line_id' => self::$subcontractOrder?->lines()->value('id'),
            'date' => now()->toDateString(),
            'idempotency_key' => (string) Str::uuid(),
            'lines' => [['item_id' => $material->item_id, 'qty' => '1', 'uom_id' => $material->item?->base_uom_id]],
        ];
    }
}
