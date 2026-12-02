<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Services\ZatcaAmountAllocator;
use PHPUnit\Framework\TestCase;

class ZatcaAmountAllocatorTest extends TestCase
{
    public function test_largest_remainder_is_exact_stable_and_independent_of_input_order(): void
    {
        $allocator = new ZatcaAmountAllocator;
        $expected = ['line-a' => '3.34', 'line-b' => '3.33', 'line-c' => '3.33'];
        self::assertSame($expected, $allocator->split('10.00', ['line-c' => '1', 'line-a' => '1', 'line-b' => '1']));
        self::assertSame($expected, $allocator->split('10.00', ['line-b' => '1', 'line-c' => '1', 'line-a' => '1']));
        self::assertSame(['a' => '0.00', 'b' => '0.01'], $allocator->split('0.01', ['a' => '0', 'b' => '1']));
    }

    public function test_many_small_splits_never_lose_or_create_a_cent(): void
    {
        $allocator = new ZatcaAmountAllocator;
        for ($cents = 0; $cents <= 120; $cents++) {
            $amount = bcdiv((string) $cents, '100', 2);
            $parts = $allocator->split($amount, ['a' => '33.33', 'b' => '11.11', 'c' => '0.01', 'd' => '0']);
            self::assertSame($amount, array_reduce($parts, fn ($sum, $value) => bcadd($sum, $value, 2), '0.00'));
            self::assertSame('0.00', $parts['d']);
        }
    }

    public function test_large_values_do_not_pass_through_float_arithmetic(): void
    {
        self::assertSame(['a' => '500000000000.00', 'b' => '499999999999.99'],
            (new ZatcaAmountAllocator)->split('999999999999.99', ['a' => '1', 'b' => '1']));
    }

    public function test_partial_returns_exhaust_exactly_the_original_allocation(): void
    {
        $allocator = new ZatcaAmountAllocator;
        $first = $allocator->returnShare('10.00', '3', '0', '1', '0.00');
        $second = $allocator->returnShare('10.00', '3', '1', '1', $first);
        $third = $allocator->returnShare('10.00', '3', '2', '1', bcadd($first, $second, 2));
        self::assertSame(['3.33', '3.34', '3.33'], [$first, $second, $third]);
        self::assertSame('10.00', bcadd(bcadd($first, $second, 2), $third, 2));
        self::assertSame('0.50', $allocator->returnShare('1.00', '0.000002', '0', '0.000001', '0.00'));
    }

    public function test_penny_allocation_handles_zero_share_without_over_crediting(): void
    {
        $allocator = new ZatcaAmountAllocator;
        self::assertSame('0.01', $allocator->returnShare('0.02', '3', '0', '1', '0.00'));
        self::assertSame('0.00', $allocator->returnShare('0.02', '3', '1', '1', '0.01'));
        self::assertSame('0.01', $allocator->returnShare('0.02', '3', '2', '1', '0.01'));
    }

    public function test_invalid_money_and_zero_weight_allocation_are_rejected(): void
    {
        foreach (['-1', '1e3', '0.001', 'NaN'] as $amount) {
            try {
                (new ZatcaAmountAllocator)->split($amount, ['a' => '1']);
                self::fail('Invalid amount was accepted');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('decimal strings', $e->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        (new ZatcaAmountAllocator)->split('1.00', ['a' => '0']);
    }

    public function test_over_return_and_inconsistent_history_are_rejected(): void
    {
        foreach ([['1', '1', '1', '1.00'], ['1', '0', '1', '0.01'], ['3', '1', '1', '0.99']] as $case) {
            try {
                (new ZatcaAmountAllocator)->returnShare('1.00', ...$case);
                self::fail('Invalid return allocation accepted');
            } catch (InvalidArgumentException $e) {
                self::assertNotEmpty($e->getMessage());
            }
        }
    }
}
