<?php

namespace Tests\Feature\Purchasing;

use App\Models\PurchasingSetting;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\SupplierInvoiceService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class EwtExportTest extends TestCase
{
    use LazilyRefreshDatabase;
    use SupplierInvoiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoiceFixtures();
    }

    public function test_posted_invoice_lines_with_ewt_are_exported_in_pesos_and_voided_ones_are_left_out(): void
    {
        $settings = PurchasingSetting::current();
        $settings->features = [...$settings->featureMap(), PurchasingFeature::MultiCurrency->value => true];
        $settings->save();
        $service = app(SupplierInvoiceService::class);

        $order = $this->sentOrder(received: ['18000', '20000']);
        $posted = $service->post($service->create($this->buyer, $this->invoicePayload($order, [['12000', '8.50'], ['20000', '0.45']], 'SI-88213'), true), $this->accountant);

        $usd = $this->sentOrder(received: ['1000', '0'], currency: 'USD', fxRate: '56.5', prices: ['2', '1']);
        $foreign = $service->post($service->create($this->buyer, $this->invoicePayload($usd, [['1000', '2']], 'US-1'), true), $this->accountant);

        $voided = $service->post($service->create($this->buyer, $this->invoicePayload($order, [['6000', '8.50']], 'SI-90000'), true), $this->accountant);
        $service->void($voided, $this->accountant, 'Duplicate.');
        $service->create($this->buyer, $this->invoicePayload($order, [['10', '8.50']], 'SI-DRAFT'), false);

        $response = $this->actingAs($this->accountant)
            ->get(route('purchasing.invoices.export-ewt', ['from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString()]))
            ->assertOk()
            ->assertDownload();
        $rows = array_map(str_getcsv(...), array_values(array_filter(explode("\n", (string) $response->streamedContent()))));

        $this->assertSame(['Supplier code', 'Supplier name', 'TIN', 'Supplier invoice no.', 'SI number', 'Invoice date', 'PO number', 'ATC', 'EWT rate %', 'Tax base (PHP)', 'Tax withheld (PHP)', 'Currency', 'FX rate'], $rows[0]);
        $this->assertCount(4, $rows);
        $today = now()->toDateString();
        $this->assertSame(['PPS', 'Pacific Pack & Supply Inc.', '123-456-789-00000', 'SI-88213', $posted->number, $today, $order->number, 'WC158', '1', '102000.00', '1020.00', 'PHP', '1'], $rows[1]);
        $this->assertSame(['SI-88213', '9000.00', '90.00'], [$rows[2][3], $rows[2][9], $rows[2][10]]);
        $this->assertSame(['US-1', $foreign->number, '113000.00', '1130.00', 'USD', '56.5'], [$rows[3][3], $rows[3][4], $rows[3][9], $rows[3][10], $rows[3][11], $rows[3][12]]);

        $filtered = $this->actingAs($this->accountant)
            ->get(route('purchasing.invoices.export-ewt', ['supplier' => $this->otherSupplier()->id]));
        $this->assertCount(1, array_filter(explode("\n", (string) $filtered->streamedContent())));

        $earlier = $this->actingAs($this->accountant)
            ->get(route('purchasing.invoices.export-ewt', ['from' => '2020-01-01', 'to' => '2020-12-31']));
        $this->assertCount(1, array_filter(explode("\n", (string) $earlier->streamedContent())));
    }

    public function test_the_export_needs_the_journal_posting_key(): void
    {
        $this->actingAs($this->buyer)->get(route('purchasing.invoices.export-ewt'))->assertForbidden();
        $this->actingAs($this->finance)->get(route('purchasing.invoices.export-ewt'))->assertForbidden();
        $this->actingAs($this->accountant)->get(route('purchasing.invoices.export-ewt'))->assertOk();
    }
}
