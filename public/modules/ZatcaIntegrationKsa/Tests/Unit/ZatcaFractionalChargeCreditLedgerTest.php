<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Services\ZatcaCategorizedChargePricingPlan;
use Modules\ZatcaIntegrationKsa\Services\ZatcaFractionalChargeCreditLedger;
use Modules\ZatcaIntegrationKsa\Services\ZatcaFractionalChargeRefundPlan;
use PHPUnit\Framework\TestCase;

class ZatcaFractionalChargeCreditLedgerTest extends TestCase
{
    public function test_replays_all_prior_plans_and_exactly_exhausts_the_original_charge(): void
    {
        $original = $this->original();
        $calculator = new ZatcaFractionalChargeRefundPlan;
        $ledger = new ZatcaFractionalChargeCreditLedger;
        $first = $calculator->calculate($original, ['shipping_cost' => '5.18']);
        $history = $ledger->history($original, [$first]);
        $second = $calculator->calculate($original, ['shipping_cost' => '5.17'], $history);
        $complete = $ledger->history($original, [$first, $second]);
        self::assertSame(['5.19', '5.16'], array_column($complete['shipping_cost'], 'gross'));
        self::assertSame('10.35', $second['cumulative']['shipping_cost']['gross_amount']);
        self::assertSame('0.00', $second['remaining']['shipping_cost']['gross_amount']);
    }

    public function test_missing_reordered_or_duplicate_plans_are_rejected(): void
    {
        $original = $this->original();
        $calculator = new ZatcaFractionalChargeRefundPlan;
        $ledger = new ZatcaFractionalChargeCreditLedger;
        $first = $calculator->calculate($original, ['shipping_cost' => '5.18']);
        $second = $calculator->calculate($original, ['shipping_cost' => '5.17'], $ledger->history($original, [$first]));
        foreach ([[$second], [$second, $first], [$first, $first], [1 => $first]] as $invalid) {
            try {
                $ledger->history($original, $invalid);
                self::fail('Incomplete or reordered charge plans were accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_tampered_evidence_and_a_different_frozen_invoice_are_rejected(): void
    {
        $original = $this->original();
        $first = (new ZatcaFractionalChargeRefundPlan)->calculate($original, ['shipping_cost' => '5.18']);
        $altered = $first;
        $altered['credit_evidence']['shipping_cost']['vat'] = '0.00';
        $other = $this->original('11.50');
        foreach ([[$original, [$altered]], [$other, [$first]]] as [$snapshot, $plans]) {
            try {
                (new ZatcaFractionalChargeCreditLedger)->history($snapshot, $plans);
                self::fail('Tampered or foreign charge evidence was accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    private function original(string $shipping = '10.35'): array
    {
        $line = ['source_line_id' => '1', 'quantity' => '1', 'taxable_amount' => '100.00',
            'vat_amount' => '15.00', 'line_total' => '115.00', 'vat_rate' => '15.00',
            'tax' => ['category' => 'S', 'rate' => '15.00', 'reason_code' => null, 'reason_text' => null]];
        $plan = (new ZatcaCategorizedChargePricingPlan)->calculate([$line], [],
            ['shipping_cost' => ['gross_amount' => $shipping, 'vat_category' => 'S', 'vat_rate' => '15.00']]);
        return ['schema_version' => 6, 'currency' => 'SAR', 'pricing_plan' => $plan,
            'document_adjustments' => $plan['document_adjustments'], 'lines' => $plan['original_lines'],
            'totals' => ['line_total' => '115.00', 'vat_total' => $plan['totals']['vat_total'],
                'grand_total' => $plan['totals']['tax_inclusive_amount'],
                'order_discount' => '0.00', 'coupon_discount' => '0.00',
                'shipping_cost' => $shipping, 'service_charge' => '0.00']];
    }
}
