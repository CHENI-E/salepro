<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Services\ZatcaCategorizedChargePricingPlan;
use Modules\ZatcaIntegrationKsa\Services\ZatcaFractionalCategorizedChargeReturnPlan;
use PHPUnit\Framework\TestCase;

class ZatcaFractionalCategorizedChargeReturnPlanTest extends TestCase
{
    public function test_two_half_item_and_charge_credits_recover_every_original_halala(): void
    {
        $snapshot = $this->snapshot();
        $calculator = new ZatcaFractionalCategorizedChargeReturnPlan;
        $request = [['source_line_id' => '1', 'quantity' => '0.5']];
        $first = $calculator->calculate($snapshot, $request, ['shipping_cost' => '5.18']);
        self::assertSame('62.69', $first['totals']['grand_total']);
        self::assertSame('8.18', $first['totals']['vat_total']);
        self::assertSame([['kind' => 'charge', 'source' => 'shipping_cost',
            'requested_gross' => '5.18', 'gross' => '5.19',
            'rounding_adjustment' => '0.01']], $first['rounding_adjustments']);

        $itemCredit = $first['item_credit_evidence'][0];
        unset($itemCredit['source_line_id']);
        $second = $calculator->calculate($snapshot, $request, ['shipping_cost' => '5.17'],
            ['1' => [$itemCredit]],
            ['shipping_cost' => [$first['charge_refund_plan']['credit_evidence']['shipping_cost']]]);
        self::assertSame('62.66', $second['totals']['grand_total']);
        self::assertSame('8.17', $second['totals']['vat_total']);
        self::assertSame('125.35', bcadd($first['totals']['grand_total'], $second['totals']['grand_total'], 2));
        self::assertSame('16.35', bcadd($first['totals']['vat_total'], $second['totals']['vat_total'], 2));
        self::assertSame([], $second['remaining_lines']);
        self::assertSame('0.00', $second['charge_refund_plan']['remaining']['shipping_cost']['gross_amount']);
        self::assertSame($second, $calculator->restore($snapshot, json_decode(json_encode($second), true)));
    }

    public function test_incomplete_charge_request_and_changed_combined_totals_fail_closed(): void
    {
        $snapshot = $this->snapshot();
        $calculator = new ZatcaFractionalCategorizedChargeReturnPlan;
        $request = [['source_line_id' => '1', 'quantity' => '0.5']];
        try {
            $calculator->calculate($snapshot, $request, []);
            self::fail('Missing explicit charge amount was accepted.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }
        $plan = $calculator->calculate($snapshot, $request, ['shipping_cost' => '5.18']);
        $plan['totals']['vat_total'] = '0.00';
        $this->expectException(InvalidArgumentException::class);
        $calculator->restore($snapshot, $plan);
    }

    public function test_discounted_mixed_category_credit_keeps_exempt_vat_zero_and_reconciles(): void
    {
        $snapshot = $this->mixedSnapshot();
        $calculator = new ZatcaFractionalCategorizedChargeReturnPlan;
        $requests = [['source_line_id' => '9', 'quantity' => '0.5'],
            ['source_line_id' => '10', 'quantity' => '0.5']];
        $first = $calculator->calculate($snapshot, $requests, ['shipping_cost' => '5.17']);
        self::assertSame('92.25', $first['totals']['grand_total']);
        self::assertSame('6.75', $first['totals']['vat_total']);
        self::assertSame('0.00', array_column($first['lines'], null, 'source_line_id')['10']['vat_amount']);
        self::assertSame('-0.01', $first['charge_refund_plan']['rounding_adjustments'][0]['rounding_adjustment']);

        $itemHistory = [];
        foreach ($first['item_credit_evidence'] as $credit) {
            $source = $credit['source_line_id'];
            unset($credit['source_line_id']);
            $itemHistory[$source][] = $credit;
        }
        $chargeHistory = ['shipping_cost' => [$first['charge_refund_plan']['credit_evidence']['shipping_cost']]];
        try {
            $calculator->calculate($snapshot, $requests, ['shipping_cost' => '5.18'],
                $itemHistory, $chargeHistory);
            self::fail('A final requested share silently left a charge halala uncredited.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }
        $second = $calculator->calculate($snapshot, $requests, ['shipping_cost' => '5.19'],
            $itemHistory, $chargeHistory);
        self::assertSame('92.25', $second['totals']['grand_total']);
        self::assertSame('184.50', bcadd($first['totals']['grand_total'], $second['totals']['grand_total'], 2));
        self::assertSame('13.50', bcadd($first['totals']['vat_total'], $second['totals']['vat_total'], 2));
        self::assertSame([], $second['remaining_lines']);
        self::assertSame('0.00', $second['charge_refund_plan']['remaining']['shipping_cost']['gross_amount']);
    }

    public function test_unrepresentable_mixed_category_split_is_rejected_before_a_credit_exists(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ZatcaFractionalCategorizedChargeReturnPlan)->calculate($this->mixedSnapshot(),
            [['source_line_id' => '9', 'quantity' => '0.5'],
                ['source_line_id' => '10', 'quantity' => '0.5']], ['shipping_cost' => '5.18']);
    }

    public function test_first_item_credit_can_explicitly_keep_shipping_for_the_final_return(): void
    {
        $snapshot = $this->snapshot();
        $calculator = new ZatcaFractionalCategorizedChargeReturnPlan;
        $ledger = new \Modules\ZatcaIntegrationKsa\Services\ZatcaFractionalCategorizedChargeCreditLedger;
        $requests = [['source_line_id' => '1', 'quantity' => '0.5']];
        $first = $calculator->calculate($snapshot, $requests, ['shipping_cost' => '0.00']);
        self::assertSame('57.50', $first['totals']['grand_total']);
        self::assertSame('10.35', $first['charge_refund_plan']['remaining']['shipping_cost']['gross_amount']);
        self::assertSame([], $first['charge_refund_plan']['charges']);
        $history = $ledger->history($snapshot, [$first]);
        $second = $calculator->calculate($snapshot, $requests, ['shipping_cost' => '10.35'],
            $history['items'], $history['charges']);
        self::assertSame('67.85', $second['totals']['grand_total']);
        self::assertSame('125.35', bcadd($first['totals']['grand_total'], $second['totals']['grand_total'], 2));
        self::assertSame('0.00', $second['charge_refund_plan']['remaining']['shipping_cost']['gross_amount']);
    }

    private function snapshot(): array
    {
        $line = ['source_line_id' => '1', 'quantity' => '1', 'taxable_amount' => '100.00',
            'vat_amount' => '15.00', 'line_total' => '115.00', 'vat_rate' => '15.00',
            'tax' => ['category' => 'S', 'rate' => '15.00', 'reason_code' => null, 'reason_text' => null]];
        $plan = (new ZatcaCategorizedChargePricingPlan)->calculate([$line], [],
            ['shipping_cost' => ['gross_amount' => '10.35', 'vat_category' => 'S', 'vat_rate' => '15.00']]);
        return ['schema_version' => 6, 'currency' => 'SAR', 'pricing_plan' => $plan,
            'document_adjustments' => $plan['document_adjustments'], 'lines' => $plan['original_lines'],
            'totals' => ['line_total' => '115.00', 'vat_total' => '16.35', 'grand_total' => '125.35',
                'order_discount' => '0.00', 'coupon_discount' => '0.00',
                'shipping_cost' => '10.35', 'service_charge' => '0.00']];
    }

    private function mixedSnapshot(): array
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
        $plan = (new ZatcaCategorizedChargePricingPlan)->calculate($lines,
            ['order_discount' => '21.50', 'coupon_discount' => '20.50'],
            ['shipping_cost' => ['gross_amount' => '11.50', 'vat_category' => 'S', 'vat_rate' => '15.00']]);
        return ['schema_version' => 6, 'currency' => 'SAR', 'pricing_plan' => $plan,
            'document_adjustments' => $plan['document_adjustments'], 'lines' => $plan['original_lines'],
            'totals' => ['line_total' => '215.00', 'vat_total' => '13.50', 'grand_total' => '184.50',
                'order_discount' => '21.50', 'coupon_discount' => '20.50',
                'shipping_cost' => '11.50', 'service_charge' => '0.00']];
    }
}
