<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Services\ZatcaCategorizedChargePricingPlan;
use Modules\ZatcaIntegrationKsa\Services\ZatcaFractionalCategorizedChargeCreditLedger;
use Modules\ZatcaIntegrationKsa\Services\ZatcaFractionalCategorizedChargeReturnPlan;
use PHPUnit\Framework\TestCase;

class ZatcaFractionalCategorizedChargeCreditLedgerTest extends TestCase
{
    public function test_paired_item_and_charge_history_replays_two_complete_partial_credits(): void
    {
        [$snapshot, $first, $second] = $this->twoCredits();
        $history = (new ZatcaFractionalCategorizedChargeCreditLedger)->history($snapshot, [$first, $second]);
        self::assertSame(['57.50', '57.50'], array_column($history['items'][1], 'gross'));
        self::assertSame(['5.19', '5.16'], array_column($history['charges']['shipping_cost'], 'gross'));
        self::assertSame('125.35', bcadd($first['totals']['grand_total'], $second['totals']['grand_total'], 2));
    }

    public function test_omitted_reordered_duplicate_or_modified_combined_plan_is_rejected(): void
    {
        [$snapshot, $first, $second] = $this->twoCredits();
        $modified = $first;
        $modified['item_credit_evidence'][0]['gross'] = '57.49';
        foreach ([[$second], [$second, $first], [$first, $first], [$modified], [1 => $first]] as $invalid) {
            try {
                (new ZatcaFractionalCategorizedChargeCreditLedger)->history($snapshot, $invalid);
                self::fail('Incomplete or changed combined history was accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    private function twoCredits(): array
    {
        $line = ['source_line_id' => '1', 'quantity' => '1', 'taxable_amount' => '100.00',
            'vat_amount' => '15.00', 'line_total' => '115.00', 'vat_rate' => '15.00',
            'tax' => ['category' => 'S', 'rate' => '15.00', 'reason_code' => null, 'reason_text' => null]];
        $pricing = (new ZatcaCategorizedChargePricingPlan)->calculate([$line], [],
            ['shipping_cost' => ['gross_amount' => '10.35', 'vat_category' => 'S', 'vat_rate' => '15.00']]);
        $snapshot = ['schema_version' => 6, 'currency' => 'SAR', 'pricing_plan' => $pricing,
            'document_adjustments' => $pricing['document_adjustments'], 'lines' => $pricing['original_lines'],
            'totals' => ['line_total' => '115.00', 'vat_total' => '16.35', 'grand_total' => '125.35',
                'order_discount' => '0.00', 'coupon_discount' => '0.00',
                'shipping_cost' => '10.35', 'service_charge' => '0.00']];
        $calculator = new ZatcaFractionalCategorizedChargeReturnPlan;
        $request = [['source_line_id' => '1', 'quantity' => '0.5']];
        $first = $calculator->calculate($snapshot, $request, ['shipping_cost' => '5.18']);
        $ledger = new ZatcaFractionalCategorizedChargeCreditLedger;
        $history = $ledger->history($snapshot, [$first]);
        $second = $calculator->calculate($snapshot, $request, ['shipping_cost' => '5.17'],
            $history['items'], $history['charges']);
        return [$snapshot, $first, $second];
    }
}
