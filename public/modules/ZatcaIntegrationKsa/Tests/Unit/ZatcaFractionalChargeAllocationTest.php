<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Services\ZatcaFractionalChargeAllocation;
use PHPUnit\Framework\TestCase;

class ZatcaFractionalChargeAllocationTest extends TestCase
{
    public function test_requested_half_charge_discloses_cent_shift_and_final_credit_exhausts_original(): void
    {
        $calculator = new ZatcaFractionalChargeAllocation;
        $first = $calculator->calculate('9.00', '1.35', '0.00', '0.00', '5.18', '15.00');
        self::assertSame('5.19', $first['gross']);
        self::assertSame('4.51', $first['net']);
        self::assertSame('0.68', $first['vat']);
        self::assertSame('0.01', $first['rounding_adjustment']);
        $second = $calculator->calculate('9.00', '1.35', $first['net'], $first['vat'], '5.17', '15.00');
        self::assertSame('5.16', $second['gross']);
        self::assertSame('-0.01', $second['rounding_adjustment']);
        self::assertSame('0.00', $second['remaining_net']);
        self::assertSame('0.00', $second['remaining_vat']);
        self::assertSame('10.35', bcadd($first['gross'], $second['gross'], 2));
        self::assertSame('1.35', bcadd($first['vat'], $second['vat'], 2));
    }

    public function test_zero_request_stays_zero_and_full_request_preserves_exact_amount(): void
    {
        $calculator = new ZatcaFractionalChargeAllocation;
        self::assertSame('0.00', $calculator->calculate('9.00', '1.35', '0.00', '0.00', '0.00', '15.00')['gross']);
        $full = $calculator->calculate('9.00', '1.35', '0.00', '0.00', '10.35', '15.00');
        self::assertSame('10.35', $full['gross']);
        self::assertSame('0.00', $full['rounding_adjustment']);
    }

    public function test_excess_or_forged_prior_vat_is_rejected(): void
    {
        $calculator = new ZatcaFractionalChargeAllocation;
        foreach ([
            ['0.00', '0.00', '10.36'],
            ['4.51', '0.67', '5.17'],
            ['4.51', '0.68', '5.18'],
        ] as [$net, $vat, $request]) {
            try {
                $calculator->calculate('9.00', '1.35', $net, $vat, $request, '15.00');
                self::fail('Unsupported charge entitlement was accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_adjustment_never_turns_a_positive_request_into_zero(): void
    {
        $calculator = new ZatcaFractionalChargeAllocation;
        $full = $calculator->calculate('9.00', '1.35', '0.00', '0.00', '10.35', '15.00');
        $this->expectException(InvalidArgumentException::class);
        $calculator->calculate('9.00', '1.35', $full['net'], $full['vat'], '0.01', '15.00');
    }

    public function test_supported_two_part_refunds_preserve_every_original_cent_across_small_charges(): void
    {
        $calculator = new ZatcaFractionalChargeAllocation;
        $supported = 0;
        for ($netCents = 1; $netCents <= 200; $netCents++) {
            $net = bcdiv((string) $netCents, '100', 2);
            $vat = bcadd(bcdiv(bcmul($net, '15.00', 4), '100', 6), '0.005', 2);
            $gross = bcadd($net, $vat, 2);
            $grossCents = (int) bcmul($gross, '100', 0);
            $requestedFirst = bcdiv((string) intdiv($grossCents + 1, 2), '100', 2);
            $requestedSecond = bcsub($gross, $requestedFirst, 2);
            try {
                $first = $calculator->calculate($net, $vat, '0.00', '0.00', $requestedFirst, '15.00');
                $second = $calculator->calculate($net, $vat, $first['net'], $first['vat'], $requestedSecond, '15.00');
            } catch (InvalidArgumentException) {
                // Some tiny halves have no positive, tax-representable cent split and must fail closed.
                continue;
            }
            $supported++;
            self::assertSame($net, bcadd($first['net'], $second['net'], 2));
            self::assertSame($vat, bcadd($first['vat'], $second['vat'], 2));
            self::assertSame($gross, bcadd($first['gross'], $second['gross'], 2));
            self::assertSame('0.00', $second['remaining_net']);
            self::assertSame('0.00', $second['remaining_vat']);
        }
        self::assertGreaterThan(100, $supported);
    }
}
