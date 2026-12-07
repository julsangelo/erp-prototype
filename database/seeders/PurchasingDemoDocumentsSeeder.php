<?php

namespace Database\Seeders;

use App\Approvals\ApprovalService;
use App\Models\ApprovalStep;
use App\Models\Company;
use App\Models\Department;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\SupplierPrice;
use App\Models\User;
use App\Purchasing\Enums\ApprovalStepStatus;
use App\Purchasing\Enums\RecordStatus;
use App\Purchasing\PurchaseOrderService;
use App\Purchasing\PurchaseRequestConversion;
use App\Purchasing\PurchaseRequestService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;

/**
 * Local demo documents: supplier prices, purchase requests and purchase orders in every status.
 * Everything goes through the services, so numbers, totals and approval steps are real.
 */
class PurchasingDemoDocumentsSeeder extends Seeder
{
    /** @var array<string, User> */
    private array $approvers = [];

    private User $buyer;

    private User $clerk;

    public function run(): void
    {
        $companyId = Company::current()->id;

        if (PurchaseOrder::query()->where('company_id', $companyId)->exists() || PurchaseRequest::query()->where('company_id', $companyId)->exists()) {
            return;
        }

        $this->buyer = User::query()->where('email', 'j.reyes@example.com')->firstOrFail();
        $this->clerk = User::query()->firstOrCreate(['email' => 't.garcia@example.com'], [
            'name' => 'T. Garcia',
            'role_id' => Role::forKey('warehouse_clerk')->id,
            'password' => 'strongpassword',
        ]);
        $this->approvers = [
            'department_head' => User::query()->where('email', 'm.santos@example.com')->firstOrFail(),
            'ops_head' => User::query()->where('email', 'r.cruz@example.com')->firstOrFail(),
            'finance' => User::query()->where('email', 'l.tan@example.com')->firstOrFail(),
        ];

        $items = Item::query()->where('company_id', $companyId)->get()->keyBy('sku');
        $suppliers = Supplier::query()->where('company_id', $companyId)->get()->keyBy('code');

        foreach (['PK-BTL', 'PK-BOX', 'PK-FILM', 'RM-SUGAR', 'RM-OIL'] as $sku) {
            if (! $items->has($sku)) {
                return; // inventory demo data is not loaded
            }
        }

        $this->prices($items, $suppliers, $companyId);
        $this->requestsAndOrders($items, $suppliers, $companyId);
    }

    /**
     * @param  Collection<string, Item>  $items
     * @param  Collection<string, Supplier>  $suppliers
     */
    private function prices($items, $suppliers, int $companyId): void
    {
        $rows = [
            ['PPS', 'PK-BTL', '0', '8.50', 'PB-320-A', 10],
            ['PPS', 'PK-BTL', '20000', '8.20', 'PB-320-A', 10],
            ['PPS', 'PK-BOX', '0', '14.00', 'CB-22', 7],
            ['PPS', 'PK-FILM', '0', '185.00', 'SF-500', 7],
            ['SWC', 'RM-SUGAR', '0', '62.00', 'REF-50', 5],
            ['SWC', 'RM-SUGAR', '5000', '60.50', 'REF-50', 5],
            ['DFC', 'RM-OIL', '0', '98.00', 'PO-20', 4],
        ];

        foreach ($rows as [$supplier, $sku, $minQty, $price, $supplierSku, $leadTime]) {
            $row = new SupplierPrice([
                'item_id' => $items[$sku]->id,
                'uom_id' => $items[$sku]->base_uom_id,
                'supplier_sku' => $supplierSku,
                'min_qty' => $minQty,
                'unit_price' => $price,
                'currency' => 'PHP',
                'valid_from' => now()->subMonths(2)->toDateString(),
                'lead_time_days' => $leadTime,
            ]);
            $row->company_id = $companyId;
            $row->supplier_id = $suppliers[$supplier]->id;
            $row->status = RecordStatus::Active;
            $row->created_by = $this->buyer->id;
            $row->save();
        }
    }

    /**
     * @param  Collection<string, Item>  $items
     * @param  Collection<string, Supplier>  $suppliers
     */
    private function requestsAndOrders($items, $suppliers, int $companyId): void
    {
        $requests = app(PurchaseRequestService::class);
        $orders = app(PurchaseOrderService::class);
        $production = Department::query()->where('company_id', $companyId)->where('code', 'PROD')->first();
        $warehouse = Department::query()->where('company_id', $companyId)->where('code', 'WH')->first();
        $line = fn (string $sku, string $qty, string $cost, ?string $neededBy = null): array => [
            'item_id' => $items[$sku]->id,
            'qty' => $qty,
            'uom_id' => $items[$sku]->base_uom_id,
            'est_unit_cost' => $cost,
            'needed_by' => $neededBy ?? now()->addDays(14)->toDateString(),
        ];

        // Purchase requests: draft, for approval, approved (partly converted) and converted.
        $requests->createDraft(['department_id' => $warehouse?->id, 'notes' => 'Restock before the holiday run.'], [
            $line('PK-BOX', '2000', '14'),
            $line('RM-OIL', '200', '98'),
        ], $this->clerk);

        $pending = $requests->createDraft(['department_id' => $production?->id], [$line('RM-SUGAR', '5000', '62')], $this->clerk);
        $requests->submit($pending, $this->clerk);

        $open = $requests->createDraft(['department_id' => $production?->id, 'notes' => 'Banana ketchup run, week 3.'], [
            $line('PK-BTL', '18000', '8.5'),
            $line('PK-FILM', '40', '185'),
            $line('PK-BOX', '3000', '14'),
        ], $this->clerk);
        $requests->submit($open, $this->clerk);
        $this->approveAll($open);
        $open->refresh()->load('lines');

        $converted = $requests->createDraft(['department_id' => $production?->id], [$line('RM-SUGAR', '3000', '62')], $this->clerk);
        $requests->submit($converted, $this->clerk);
        $this->approveAll($converted);
        $converted->refresh()->load('lines');

        // 1. Draft: the mixed order from the mockup (stock lines come from the open request).
        $orders->createDraft($this->buyer, $this->order($suppliers['PPS'], [
            $this->stock($items['PK-BTL'], '18000', '8.50', $open->lines[0]->id),
            $this->stock($items['PK-FILM'], '40', '185', $open->lines[1]->id),
            ['line_type' => 'non_stock', 'description' => 'Safety gloves, nitrile', 'expense_account' => '6150 Factory supplies', 'qty' => '10', 'uom_label' => 'box', 'unit_price' => '320', 'vat_type' => 'vatable', 'ewt_atc' => 'WC158'],
            ['line_type' => 'service', 'description' => 'Label artwork revision', 'expense_account' => '6420 Design services', 'qty' => '1', 'uom_label' => 'job', 'unit_price' => '8000', 'vat_type' => 'vatable', 'ewt_atc' => 'WC160'],
            ['line_type' => 'asset', 'description' => 'Handheld label applicator', 'asset_class' => 'Equipment', 'qty' => '1', 'uom_label' => 'unit', 'unit_price' => '45000', 'vat_type' => 'vatable', 'ewt_atc' => 'WC158'],
        ], 'Demo: mixed line types.'));

        // 2. For approval: first step pending, the rest waiting.
        $waiting = $orders->createDraft($this->buyer, $this->order($suppliers['CPS'], [
            ['line_type' => 'service', 'description' => 'Quarterly plant sanitation', 'expense_account' => '6430 Sanitation', 'qty' => '3', 'uom_label' => 'visit', 'unit_price' => '85000', 'vat_type' => 'vatable', 'ewt_atc' => 'WC160'],
            ['line_type' => 'non_stock', 'description' => 'Sanitizer concentrate, 20 L', 'expense_account' => '6150 Factory supplies', 'qty' => '12', 'uom_label' => 'pail', 'unit_price' => '2400', 'vat_type' => 'vatable', 'ewt_atc' => 'WC158'],
        ], 'Demo: waiting for approval.'));
        $orders->submit($waiting, $this->buyer);

        // 3. Approved, not yet sent.
        $approved = $orders->createDraft($this->buyer, $this->order($suppliers['DFC'], [
            $this->stock($items['RM-OIL'], '400', '98'),
        ], 'Demo: approved, ready to send.'));
        $orders->submit($approved, $this->buyer);
        $this->approveAll($approved);

        // 4. Sent, from the converted request (which turns the request to converted).
        $sent = $orders->createDraft($this->buyer, $this->order($suppliers['SWC'], [
            $this->stock($items['RM-SUGAR'], '3000', '62', $converted->lines[0]->id),
        ], 'Demo: sent to the supplier.'));
        $orders->submit($sent, $this->buyer);
        $this->approveAll($sent);
        $orders->send($sent->refresh(), $this->buyer);

        // 5. Sent with an amendment waiting for approval.
        $amendable = $orders->createDraft($this->buyer, $this->order($suppliers['PPS'], [
            $this->stock($items['PK-BOX'], '3000', '14'),
        ], 'Demo: sent, amendment pending.'));
        $orders->submit($amendable, $this->buyer);
        $this->approveAll($amendable);
        $orders->send($amendable->refresh(), $this->buyer);
        $amendable->refresh()->load('lines');
        $orders->amend($amendable, $this->buyer, $this->order($suppliers['PPS'], [
            [...$this->stock($items['PK-BOX'], '3500', '14'), 'id' => $amendable->lines[0]->id],
        ], 'Demo: sent, amendment pending.'), 'Production needs 500 more cartons.');

        // 6. Cancelled after sending, with a reason.
        $cancelled = $orders->createDraft($this->buyer, $this->order($suppliers['DFC'], [
            $this->stock($items['RM-OIL'], '100', '98'),
        ], 'Demo: cancelled.'));
        $orders->submit($cancelled, $this->buyer);
        $this->approveAll($cancelled);
        $orders->send($cancelled->refresh(), $this->buyer);
        $orders->cancel($cancelled->refresh(), $this->buyer, 'Supplier could not meet the delivery date.');

        app(PurchaseRequestConversion::class)->refresh([$open->id, $converted->id]);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    private function order(Supplier $supplier, array $lines, string $notes): array
    {
        return [
            'supplier_id' => $supplier->id,
            'order_date' => now()->toDateString(),
            'expected_date' => now()->addDays(10)->toDateString(),
            'notes' => $notes,
            'lines' => $lines,
        ];
    }

    /** @return array<string, mixed> */
    private function stock(Item $item, string $qty, string $price, ?int $requestLineId = null): array
    {
        return [
            'request_line_id' => $requestLineId,
            'line_type' => 'stock',
            'item_id' => $item->id,
            'qty' => $qty,
            'uom_id' => $item->base_uom_id,
            'unit_price' => $price,
            'vat_type' => 'vatable',
            'ewt_atc' => 'WC158',
        ];
    }

    /** Approve every waiting step with the demo user of the step's role. */
    private function approveAll(PurchaseOrder|PurchaseRequest $document): void
    {
        $approvals = app(ApprovalService::class);
        $type = $document->approvalDocumentType();

        while (($step = ApprovalStep::query()->where('document_type', $type)->where('document_id', $document->id)->where('status', ApprovalStepStatus::Waiting)->first()) !== null) {
            $key = $step->approver_role_id === null ? 'finance' : (string) Role::query()->whereKey($step->approver_role_id)->value('key');
            $approvals->approve($document->refresh(), $this->approvers[$key] ?? $this->approvers['finance'], null, $step);
        }
    }
}
