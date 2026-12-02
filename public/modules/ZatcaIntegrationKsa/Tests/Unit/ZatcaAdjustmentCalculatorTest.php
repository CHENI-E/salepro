<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Services\ZatcaAdjustmentCalculator;
use PHPUnit\Framework\TestCase;

class ZatcaAdjustmentCalculatorTest extends TestCase
{
    public function test_net_discount_coupon_and_charges_reconcile_without_double_tax(): void
    {
        $result = (new ZatcaAdjustmentCalculator)->calculate([
            ['taxable_amount' => '100.00', 'vat_rate' => '15'],
            ['taxable_amount' => '33.33', 'vat_rate' => '15.00'],
        ], [
            ['kind' => 'allowance', 'reason' => 'Order discount', 'amount' => '10', 'vat_rate' => '15'],
            ['kind' => 'allowance', 'reason' => 'Coupon', 'amount' => '5', 'vat_rate' => '15'],
            ['kind' => 'charge', 'reason' => 'Shipping', 'amount' => '20', 'vat_rate' => '15'],
            ['kind' => 'charge', 'reason' => 'Service', 'amount' => '2', 'vat_rate' => '15'],
        ]);
        self::assertSame('133.33', $result['line_extension_amount']);
        self::assertSame('15.00', $result['allowance_total']);
        self::assertSame('22.00', $result['charge_total']);
        self::assertSame('140.33', $result['tax_exclusive_amount']);
        self::assertSame('21.05', $result['vat_total']);
        self::assertSame('161.38', $result['tax_inclusive_amount']);
        self::assertCount(1, $result['vat_breakdown']);
    }

    public function test_tax_is_rounded_on_each_category_total_not_each_tiny_line(): void
    {
        $result = (new ZatcaAdjustmentCalculator)->calculate([
            ['taxable_amount' => '0.03', 'vat_rate' => '15'],
            ['taxable_amount' => '0.03', 'vat_rate' => '15'],
        ]);
        self::assertSame('0.01', $result['vat_total']);
        self::assertSame('0.07', $result['tax_inclusive_amount']);
    }

    public function test_separate_rates_and_adjustment_order_do_not_change_result(): void
    {
        $lines = [['taxable_amount' => '100', 'vat_rate' => '15'], ['taxable_amount' => '100', 'vat_rate' => '5']];
        $adjustments = [
            ['kind' => 'allowance', 'reason' => 'Discount', 'amount' => '110', 'vat_rate' => '15'],
            ['kind' => 'charge', 'reason' => 'Shipping', 'amount' => '20', 'vat_rate' => '15'],
        ];
        $calculator = new ZatcaAdjustmentCalculator;
        $result = $calculator->calculate($lines, $adjustments);
        self::assertSame($result, $calculator->calculate($lines, array_reverse($adjustments)));
        self::assertSame('6.50', $result['vat_total']);
        self::assertCount(2, $result['vat_breakdown']);
    }

    public function test_invalid_or_ambiguous_money_and_zero_rate_are_rejected(): void
    {
        foreach (['-1', '1e3', '1.001', 'NaN', 1.5, null] as $value) {
            try {
                (new ZatcaAdjustmentCalculator)->calculate([['taxable_amount' => $value, 'vat_rate' => '15']]);
                self::fail('Invalid monetary value was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('decimal string', $exception->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        (new ZatcaAdjustmentCalculator)->calculate([['taxable_amount' => '100', 'vat_rate' => '0']]);
    }

    public function test_over_discount_cannot_be_hidden_by_another_vat_group(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ZatcaAdjustmentCalculator)->calculate([
            ['taxable_amount' => '10', 'vat_rate' => '15'], ['taxable_amount' => '100', 'vat_rate' => '5'],
        ], [['kind' => 'allowance', 'reason' => 'Discount', 'amount' => '11', 'vat_rate' => '15']]);
    }
}
