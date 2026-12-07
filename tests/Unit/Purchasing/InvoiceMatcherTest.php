<?php

namespace Tests\Unit\Purchasing;

use App\Purchasing\Enums\MatchMode;
use App\Purchasing\Enums\MatchStatus;
use App\Purchasing\InvoiceMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class InvoiceMatcherTest extends TestCase
{
    /** @return array<string, array{array<string, mixed>, MatchStatus}> */
    public static function cases(): array
    {
        return [
            '3-way exact' => [[], MatchStatus::Ok],
            '3-way qty within 2% of received' => [['qty' => '12240'], MatchStatus::Ok],
            '3-way qty over 2% of received' => [['qty' => '12241'], MatchStatus::Qty],
            '3-way counts other invoices' => [['qty' => '6000', 'qty_invoiced_other' => '6500'], MatchStatus::Qty],
            '3-way nothing received' => [['qty_received' => '0'], MatchStatus::NoReceipt],
            '3-way no receipt beats qty and price' => [['qty_received' => '0', 'unit_price' => '9.99'], MatchStatus::NoReceipt],
            '3-way qty beats price' => [['qty' => '13000', 'unit_price' => '9.99'], MatchStatus::Qty],
            '2-way ignores receipts' => [['mode' => MatchMode::TwoWay, 'qty_received' => '0', 'qty' => '18000'], MatchStatus::Ok],
            '2-way qty over ordered' => [['mode' => MatchMode::TwoWay, 'qty_received' => '0', 'qty' => '18361'], MatchStatus::Qty],
            '2-way service without acceptance is fine' => [['mode' => MatchMode::TwoWay, 'qty_ordered' => '1', 'qty_received' => '0', 'qty' => '1', 'unit_price' => '8000', 'po_price' => '8000'], MatchStatus::Ok],
            '3-way service without acceptance' => [['qty_ordered' => '1', 'qty_received' => '0', 'qty' => '1', 'unit_price' => '8000', 'po_price' => '8000'], MatchStatus::NoReceipt],
            'price within 1%' => [['unit_price' => '8.585'], MatchStatus::Ok],
            'price over 1% and over the amount' => [['unit_price' => '8.75'], MatchStatus::Price],
            'price over 1% but within ₱500' => [['qty' => '1000', 'qty_received' => '1000', 'unit_price' => '8.75'], MatchStatus::Ok],
            'price below the PO beyond tolerance' => [['unit_price' => '8.00'], MatchStatus::Price],
            'zero PO price within the amount' => [['po_price' => '0', 'unit_price' => '0.01'], MatchStatus::Ok],
            'zero PO price over the amount' => [['po_price' => '0', 'unit_price' => '1'], MatchStatus::Price],
        ];
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('cases')]
    public function test_line_status(array $overrides, MatchStatus $expected): void
    {
        $this->assertSame($expected, (new InvoiceMatcher)->line([...self::base(), ...$overrides])['status']);
    }

    public function test_the_mockup_price_exception_reports_the_over_billed_amount(): void
    {
        $result = (new InvoiceMatcher)->line([...self::base(), 'unit_price' => '8.75']);

        $this->assertSame('3000.0000', $result['over_amount']);
        $this->assertSame('2.9412', $result['price_diff_pct']);
        $this->assertTrue($result['qty_ok']);
        $this->assertFalse($result['price_ok']);
    }

    public function test_the_mockup_qty_exception_reports_the_excess_over_received(): void
    {
        $result = (new InvoiceMatcher)->line([...self::base(), 'qty_ordered' => '1000', 'qty_received' => '960', 'qty' => '1000', 'unit_price' => '54', 'po_price' => '54']);

        $this->assertSame(MatchStatus::Qty, $result['status']);
        $this->assertSame('40.0000', $result['qty_over']);
        $this->assertSame('960.0000', $result['qty_allowed']);
        $this->assertSame('2160.0000', $result['over_amount']);
    }

    public function test_the_invoice_takes_the_most_serious_exception(): void
    {
        $matcher = new InvoiceMatcher;

        $result = $matcher->match([
            [...self::base(), 'unit_price' => '8.75'],
            [...self::base(), 'qty' => '13000'],
            self::base(),
        ]);
        $this->assertFalse($result['matched']);
        $this->assertSame(MatchStatus::Qty, $result['exception_type']);

        $this->assertSame(['matched' => true, 'exception_type' => null], array_slice($matcher->match([self::base()]), 0, 2));
    }

    /** @return array{mode: MatchMode, qty: string, unit_price: string, po_price: string, qty_ordered: string, qty_received: string, qty_invoiced_other: string, qty_pct: string, price_pct: string, price_amount: string} */
    private static function base(): array
    {
        return [
            'mode' => MatchMode::ThreeWay,
            'qty' => '12000',
            'unit_price' => '8.50',
            'po_price' => '8.50',
            'qty_ordered' => '18000',
            'qty_received' => '12000',
            'qty_invoiced_other' => '0',
            'qty_pct' => '2',
            'price_pct' => '1',
            'price_amount' => '500',
        ];
    }
}
