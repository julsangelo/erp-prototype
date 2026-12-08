<?php

namespace Tests\Unit\Purchasing;

use App\Purchasing\PurchaseOrderCalculator;
use PHPUnit\Framework\TestCase;

class PurchaseOrderCalculatorTest extends TestCase
{
    /** Lines of PUR-2026-0146 in the PurchaseOrder mockup. */
    private const array MOCKUP_LINES = [
        ['qty' => '18000', 'unit_price' => '8.50', 'vat_type' => 'vatable', 'ewt_rate' => '1'],
        ['qty' => '20000', 'unit_price' => '0.45', 'vat_type' => 'vatable', 'ewt_rate' => '1'],
        ['qty' => '10', 'unit_price' => '1250', 'vat_type' => 'vatable', 'ewt_rate' => '1'],
        ['qty' => '1', 'unit_price' => '8000', 'vat_type' => 'vatable', 'ewt_rate' => '2'],
        ['qty' => '1', 'unit_price' => '45000', 'vat_type' => 'vatable', 'ewt_rate' => '1'],
    ];

    public function test_it_reproduces_the_mockup_totals(): void
    {
        $result = (new PurchaseOrderCalculator)->calculate(self::MOCKUP_LINES);

        $this->assertSame(['153000.0000', '9000.0000', '12500.0000', '8000.0000', '45000.0000'], array_column($result['lines'], 'amount'));
        $this->assertSame('227500.0000', $result['totals']['vatable_amount']);
        $this->assertSame('0.0000', $result['totals']['zero_rated_amount']);
        $this->assertSame('0.0000', $result['totals']['exempt_amount']);
        $this->assertSame('227500.0000', $result['totals']['subtotal']);
        $this->assertSame('27300.0000', $result['totals']['vat_amount']);
        $this->assertSame('254800.0000', $result['totals']['total']);
        $this->assertSame('2355.0000', $result['totals']['ewt_amount']);
        $this->assertSame('252445.0000', $result['totals']['net_payable']);
    }

    public function test_amounts_round_half_up_to_four_places(): void
    {
        $line = (new PurchaseOrderCalculator)->line(['qty' => '3', 'unit_price' => '0.333335', 'vat_type' => 'vatable', 'ewt_rate' => null]);

        $this->assertSame('1.0000', $line['amount']);
        $this->assertSame('0.1200', $line['vat_amount']);
        $this->assertSame('0.0000', $line['ewt_amount']);
    }

    public function test_zero_rated_and_exempt_lines_carry_no_vat(): void
    {
        $result = (new PurchaseOrderCalculator)->calculate([
            ['qty' => '2', 'unit_price' => '500', 'vat_type' => 'zero_rated', 'ewt_rate' => '1'],
            ['qty' => '1', 'unit_price' => '300', 'vat_type' => 'exempt'],
            ['qty' => '1', 'unit_price' => '100', 'vat_type' => 'vatable'],
        ]);

        $this->assertSame('100.0000', $result['totals']['vatable_amount']);
        $this->assertSame('1000.0000', $result['totals']['zero_rated_amount']);
        $this->assertSame('300.0000', $result['totals']['exempt_amount']);
        $this->assertSame('12.0000', $result['totals']['vat_amount']);
        $this->assertSame('1412.0000', $result['totals']['total']);
        $this->assertSame('10.0000', $result['totals']['ewt_amount']);
        $this->assertSame('1402.0000', $result['totals']['net_payable']);
    }

    public function test_vat_inclusive_prices_are_split_and_ewt_uses_the_net_base(): void
    {
        $result = (new PurchaseOrderCalculator(pricesIncludeVat: true))->calculate([
            ['qty' => '1', 'unit_price' => '1120', 'vat_type' => 'vatable', 'ewt_rate' => '1'],
        ]);

        $this->assertSame('1120.0000', $result['lines'][0]['amount']);
        $this->assertSame('1000.0000', $result['lines'][0]['base']);
        $this->assertSame('120.0000', $result['totals']['vat_amount']);
        $this->assertSame('1120.0000', $result['totals']['total']);
        $this->assertSame('10.0000', $result['totals']['ewt_amount']);
    }

    public function test_no_ewt_when_withholding_is_switched_off(): void
    {
        $result = (new PurchaseOrderCalculator(ewtEnabled: false))->calculate(self::MOCKUP_LINES);

        $this->assertSame('0.0000', $result['totals']['ewt_amount']);
        $this->assertSame('254800.0000', $result['totals']['net_payable']);
    }
}
