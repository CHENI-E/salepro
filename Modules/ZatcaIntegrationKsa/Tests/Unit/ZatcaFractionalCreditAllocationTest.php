<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Services\ZatcaFractionalCreditAllocation;
use Modules\ZatcaIntegrationKsa\Services\ZatcaFractionalCreditHistory;
use PHPUnit\Framework\TestCase;

class ZatcaFractionalCreditAllocationTest extends TestCase
{
    public function test_discounted_standard_item_half_returns_disclose_one_halala_shift_and_exhaust_exactly(): void
    {
        $allocator = new ZatcaFractionalCreditAllocation;
        $first = $allocator->calculate('81.00', '12.15', '1', '0', '0', '0', '0.5', '15');
        self::assertSame('46.58', $first['ideal_gross']);
        self::assertSame('40.51', $first['net']);
        self::assertSame('6.08', $first['vat']);
        self::assertSame('46.59', $first['gross']);
        self::assertSame('0.01', $first['rounding_adjustment']);

        $second = $allocator->calculate('81.00', '12.15', '1', $first['net'], $first['vat'], '0.5', '0.5', '15');
        self::assertSame('40.49', $second['net']);
        self::assertSame('6.07', $second['vat']);
        self::assertSame('46.56', $second['gross']);
        self::assertSame('0.00', $second['remaining_net']);
        self::assertSame('0.00', $second['remaining_vat']);
        self::assertSame('93.15', bcadd($first['gross'], $second['gross'], 2));
    }

    public function test_standard_charge_half_returns_also_reconcile_without_losing_original_vat(): void
    {
        $allocator = new ZatcaFractionalCreditAllocation;
        $first = $allocator->calculate('9.00', '1.35', '1', '0', '0', '0', '0.5', '15');
        $second = $allocator->calculate('9.00', '1.35', '1', $first['net'], $first['vat'], '0.5', '0.5', '15');
        self::assertSame('5.19', $first['gross']);
        self::assertSame('5.16', $second['gross']);
        self::assertSame('10.35', bcadd($first['gross'], $second['gross'], 2));
        self::assertSame('1.35', bcadd($first['vat'], $second['vat'], 2));
    }

    public function test_invalid_or_excess_credit_cannot_be_reallocated(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ZatcaFractionalCreditAllocation)->calculate('81.00', '12.15', '1', '40.51', '6.08', '0.5', '0.6', '15');
    }

    public function test_ordered_fractional_history_replays_each_credit_and_rejects_tampering(): void
    {
        $allocator = new ZatcaFractionalCreditAllocation;
        $first = $allocator->calculate('81.00', '12.15', '1', '0', '0', '0', '0.5', '15');
        $second = $allocator->calculate('81.00', '12.15', '1', $first['net'], $first['vat'], '0.5', '0.5', '15');
        $entries = [array_merge(['quantity' => '0.500000'], $first),
            array_merge(['quantity' => '0.500000'], $second)];
        $history = new ZatcaFractionalCreditHistory;
        self::assertSame(['quantity' => '1.000000', 'net' => '81.00', 'vat' => '12.15',
            'gross' => '93.15', 'remaining_net' => '0.00', 'remaining_vat' => '0.00'],
            $history->replay('81.00', '12.15', '1', '15', $entries));

        $reordered = $entries;
        ksort($reordered[0], SORT_STRING); // JSON/canonical storage may reorder object fields.
        self::assertSame('46.59', $history->replay('81.00', '12.15', '1', '15', [$reordered[0]])['gross']);

        $entries[0]['gross'] = '46.58';
        $this->expectException(InvalidArgumentException::class);
        $history->replay('81.00', '12.15', '1', '15', $entries);
    }
}
