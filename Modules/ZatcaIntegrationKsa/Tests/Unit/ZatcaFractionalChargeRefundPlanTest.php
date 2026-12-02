<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Services\ZatcaCategorizedChargePricingPlan;
use Modules\ZatcaIntegrationKsa\Services\ZatcaFractionalChargeRefundPlan;
use PHPUnit\Framework\TestCase;

class ZatcaFractionalChargeRefundPlanTest extends TestCase
{
    public function test_two_disclosed_partial_credits_exactly_exhaust_coupon_reduced_charge_and_vat(): void
    {
        $snapshot = $this->snapshot();
        $calculator = new ZatcaFractionalChargeRefundPlan;
        $first = $calculator->calculate($snapshot, ['shipping_cost' => '5.18']);
        self::assertSame('5.19', $first['totals']['gross_amount']);
        self::assertSame('0.01', $first['rounding_adjustments'][0]['rounding_adjustment']);
        self::assertSame('5.16', $first['remaining']['shipping_cost']['gross_amount']);

        $second = $calculator->calculate($snapshot, ['shipping_cost' => '5.17'],
            ['shipping_cost' => [$first['credit_evidence']['shipping_cost']]]);
        self::assertSame('5.16', $second['totals']['gross_amount']);
        self::assertSame('-0.01', $second['rounding_adjustments'][0]['rounding_adjustment']);
        self::assertSame(['net_amount' => '9.00', 'vat_amount' => '1.35',
            'gross_amount' => '10.35'], $second['cumulative']['shipping_cost']);
        self::assertSame('0.00', $second['remaining']['shipping_cost']['gross_amount']);
        self::assertSame($second, $calculator->restore($snapshot, json_decode(json_encode($second), true)));
    }

    public function test_every_original_charge_must_be_requested_and_keeps_its_own_history(): void
    {
        $snapshot = $this->snapshot(withService: true);
        $calculator = new ZatcaFractionalChargeRefundPlan;
        $serviceGross = $snapshot['pricing_plan']['charge_allocations']['service_charge']['remaining_gross'];
        $shippingGross = $snapshot['pricing_plan']['charge_allocations']['shipping_cost']['remaining_gross'];
        $first = $calculator->calculate($snapshot, ['shipping_cost' => '0', 'service_charge' => $serviceGross]);
        self::assertSame('0.00', $first['remaining']['service_charge']['gross_amount']);
        self::assertSame($shippingGross, $first['remaining']['shipping_cost']['gross_amount']);
        self::assertSame('service_charge', $first['charges'][0]['source']);
        $second = $calculator->calculate($snapshot, ['shipping_cost' => $shippingGross, 'service_charge' => '0'],
            ['service_charge' => [$first['credit_evidence']['service_charge']]]);
        self::assertSame(bcadd($serviceGross, $shippingGross, 2),
            bcadd($first['totals']['gross_amount'], $second['totals']['gross_amount'], 2));
        self::assertSame('0.00', $second['remaining']['service_charge']['gross_amount']);
        self::assertSame('0.00', $second['remaining']['shipping_cost']['gross_amount']);
    }

    public function test_missing_unknown_approximate_and_over_entitlement_requests_fail(): void
    {
        $snapshot = $this->snapshot();
        foreach ([[], ['shipping_cost' => '0', 'extra' => '0'], ['shipping_cost' => 5.18],
            ['shipping_cost' => '10.36'], ['shipping_cost' => '-1'], ['shipping_cost' => '0.001']] as $requests) {
            try {
                (new ZatcaFractionalChargeRefundPlan)->calculate($snapshot, $requests);
                self::fail('Invalid charge credit request passed.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_final_requested_shares_cannot_silently_leave_a_halala_uncredited(): void
    {
        $snapshot = $this->snapshot();
        $calculator = new ZatcaFractionalChargeRefundPlan;
        $first = $calculator->calculate($snapshot, ['shipping_cost' => '5.17']);
        self::assertSame('5.16', $first['totals']['gross_amount']);
        $history = ['shipping_cost' => [$first['credit_evidence']['shipping_cost']]];
        try {
            $calculator->calculate($snapshot, ['shipping_cost' => '5.18'], $history);
            self::fail('The requested full charge split left one halala outstanding.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }
        $final = $calculator->calculate($snapshot, ['shipping_cost' => '5.19'], $history);
        self::assertSame('0.00', $final['remaining']['shipping_cost']['gross_amount']);
        self::assertSame('10.35', $final['cumulative']['shipping_cost']['gross_amount']);
    }

    public function test_tampered_ordered_history_and_stored_result_fail_closed(): void
    {
        $snapshot = $this->snapshot();
        $calculator = new ZatcaFractionalChargeRefundPlan;
        $first = $calculator->calculate($snapshot, ['shipping_cost' => '5.18']);
        $credit = $first['credit_evidence']['shipping_cost'];
        foreach ([['shipping_cost' => [array_replace($credit, ['gross' => '5.18'])]],
            ['shipping_cost' => [array_diff_key($credit, ['requested_gross' => true])]],
            ['unknown' => [$credit]], ['shipping_cost' => [$credit, $credit]]] as $history) {
            try {
                $calculator->calculate($snapshot, ['shipping_cost' => '5.17'], $history);
                self::fail('Invalid ordered charge history passed.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        $stored = $first;
        $stored['rounding_adjustments'][0]['rounding_adjustment'] = '0.00';
        $this->expectException(InvalidArgumentException::class);
        $calculator->restore($snapshot, $stored);
    }

    private function snapshot(bool $withService = false): array
    {
        $lines = [
            ['source_line_id' => '9', 'quantity' => '1', 'taxable_amount' => '100.00', 'vat_amount' => '15.00',
                'vat_rate' => '15.00', 'line_total' => '115.00',
                'tax' => ['category' => 'S', 'rate' => '15.00', 'reason_code' => null, 'reason_text' => null]],
            ['source_line_id' => '10', 'quantity' => '1', 'taxable_amount' => '100.00', 'vat_amount' => '0.00',
                'vat_rate' => '0.00', 'line_total' => '100.00',
                'tax' => ['category' => 'E', 'rate' => '0.00', 'reason_code' => 'VATEX-SA-29',
                    'reason_text' => 'Synthetic exempt supply only']],
        ];
        $charges = ['shipping_cost' => ['gross_amount' => '11.50', 'vat_category' => 'S', 'vat_rate' => '15.00']];
        if ($withService) {
            $charges['service_charge'] = ['gross_amount' => '5.75', 'vat_category' => 'S', 'vat_rate' => '15.00'];
        }
        $plan = (new ZatcaCategorizedChargePricingPlan)->calculate($lines,
            ['order_discount' => '21.50', 'coupon_discount' => '20.50'], $charges);
        return ['schema_version' => 6, 'currency' => 'SAR', 'pricing_plan' => $plan,
            'document_adjustments' => $plan['document_adjustments'], 'lines' => $plan['original_lines'],
            'totals' => ['line_total' => '215.00', 'vat_total' => $plan['totals']['vat_total'],
                'grand_total' => $plan['totals']['tax_inclusive_amount'],
                'order_discount' => '21.50', 'coupon_discount' => '20.50',
                'shipping_cost' => '11.50', 'service_charge' => $withService ? '5.75' : '0.00']];
    }
}
