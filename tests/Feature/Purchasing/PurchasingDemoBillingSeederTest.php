<?php

namespace Tests\Feature\Purchasing;

use App\Inventory\InventoryBootstrapper;
use App\Models\Company;
use App\Models\DebitMemo;
use App\Models\PurchaseOrder;
use App\Models\SupplierInvoice;
use App\Purchasing\Enums\DebitMemoStatus;
use App\Purchasing\Enums\MatchStatus;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\SupplierInvoiceStatus;
use Database\Seeders\DemoUserSeeder;
use Database\Seeders\InventoryDemoSeeder;
use Database\Seeders\PurchasingDemoBillingSeeder;
use Database\Seeders\PurchasingDemoDocumentsSeeder;
use Database\Seeders\PurchasingSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class PurchasingDemoBillingSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_it_seeds_received_orders_invoices_and_a_draft_debit_memo_once(): void
    {
        $this->seed(DemoUserSeeder::class);
        $this->seed(InventoryDemoSeeder::class);
        app(InventoryBootstrapper::class)->ensureForCompany(Company::current());
        $this->seed(PurchasingSeeder::class);
        $this->seed(PurchasingDemoDocumentsSeeder::class);
        $this->seed(PurchasingDemoBillingSeeder::class);

        $orders = PurchaseOrder::query()->where('notes', 'like', 'Demo billing%')->get();
        $this->assertCount(4, $orders);
        $this->assertContains(PurchaseOrderStatus::Billed, $orders->pluck('status')->all());
        $this->assertSame(2, $orders->where('status', PurchaseOrderStatus::PartiallyReceived)->count());
        $this->assertSame(1, $orders->where('status', PurchaseOrderStatus::Received)->count());

        $this->assertSame(1, SupplierInvoice::query()->where('status', SupplierInvoiceStatus::Posted)->count());
        $this->assertSame(1, SupplierInvoice::query()->where('status', SupplierInvoiceStatus::Exception)->where('exception_type', MatchStatus::Price)->count());
        $this->assertSame(1, DebitMemo::query()->where('status', DebitMemoStatus::Draft)->count());

        $this->seed(PurchasingDemoBillingSeeder::class);
        $this->assertSame(4, PurchaseOrder::query()->where('notes', 'like', 'Demo billing%')->count());
        $this->assertSame(3, SupplierInvoice::query()->count());
    }
}
