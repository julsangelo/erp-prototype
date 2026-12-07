<?php

namespace Tests\Support;

use App\Approvals\ApprovalRegistry;
use App\Approvals\ApprovalService;
use App\Models\ApprovalStep;
use App\Models\Department;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Purchasing\Enums\ApprovalDocumentType;

/**
 * Purchasing rows, URLs and valid payloads for RoutePermissionMatrixTest.
 */
final class PurchasingRouteFixtures
{
    /** @return array<string, array{string, string}> route name => [method, permission key] */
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
            'purchasing.approvals.index' => ['get', 'purchasing.orders.approve'],
            'purchasing.approvals.approve' => ['post', 'purchasing.orders.approve'],
            'purchasing.approvals.reject' => ['post', 'purchasing.orders.approve'],
        ];
    }

    public static function url(string $name): string
    {
        return match ($name) {
            'purchasing.departments.update' => route($name, Department::factory()->create()),
            'purchasing.suppliers.show', 'purchasing.suppliers.edit', 'purchasing.suppliers.update', 'purchasing.suppliers.archive' => route($name, Supplier::factory()->create()),
            'purchasing.approvals.approve', 'purchasing.approvals.reject' => route($name, self::waitingOrderStep()),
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
            default => [],
        };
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
}
