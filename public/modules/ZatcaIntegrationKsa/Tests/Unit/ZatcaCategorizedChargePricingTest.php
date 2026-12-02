<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Services\{ZatcaCategorizedChargePricingPlan, ZatcaCategorizedChargeReturnPlan, ZatcaChargePricingPlan, ZatcaChargeRefundPlan};
use PHPUnit\Framework\TestCase;

class ZatcaCategorizedChargePricingTest extends TestCase
{
    private function lines(): array
    {
        return [
            ['source_line_id' => '9', 'quantity' => '1', 'taxable_amount' => '100.00', 'vat_amount' => '15.00',
                'vat_rate' => '15.00', 'line_total' => '115.00',
                'tax' => ['category' => 'S', 'rate' => '15.00', 'reason_code' => null, 'reason_text' => null]],
            ['source_line_id' => '10', 'quantity' => '1', 'taxable_amount' => '100.00', 'vat_amount' => '0.00',
                'vat_rate' => '0.00', 'line_total' => '100.00',
                'tax' => ['category' => 'E', 'rate' => '0.00', 'reason_code' => 'VATEX-SA-29',
                    'reason_text' => 'Synthetic exempt supply only']],
        ];
    }

    private function charge(): array
    {
        return ['shipping_cost' => ['gross_amount' => '11.50', 'vat_category' => 'S', 'vat_rate' => '15.00']];
    }

    public function test_order_discount_then_standard_charge_then_coupon_preserves_mixed_tax(): void
    {
        $calculator = new ZatcaCategorizedChargePricingPlan;
        $plan = $calculator->calculate($this->lines(), ['order_discount' => '21.50', 'coupon_discount' => '20.50'], $this->charge());
        self::assertSame(4, $plan['version']);
        self::assertSame('184.50', $plan['totals']['tax_inclusive_amount']);
        self::assertSame('13.50', $plan['totals']['vat_total']);
        self::assertSame('171.00', $plan['totals']['tax_exclusive_amount']);
        self::assertSame('200.00', $plan['totals']['line_extension_amount']);
        self::assertSame('10.00', $plan['totals']['charge_total']);
        self::assertSame('39.00', $plan['totals']['allowance_total']);
        self::assertSame('42.00', $plan['gross_discount_total']);
        self::assertSame('11.50', $plan['gross_charge_total']);
        self::assertCount(2, $plan['totals']['vat_breakdown']);
        self::assertCount(5, $plan['document_adjustments']);
        $items = array_column($plan['line_allocations'], null, 'source_line_id');
        self::assertSame('93.15', $items[9]['remaining_gross']);
        self::assertSame('81.00', $items[10]['remaining_gross']);
        self::assertSame('10.35', $plan['charge_allocations']['shipping_cost']['remaining_gross']);
        self::assertSame('E', $items[10]['tax']['category']);
        self::assertSame($plan, $calculator->restore(json_decode(json_encode($plan), true)));
    }

    public function test_tampered_charge_entitlement_and_missing_mapping_are_rejected(): void
    {
        $calculator = new ZatcaCategorizedChargePricingPlan;
        $plan = $calculator->calculate($this->lines(), ['order_discount' => '21.50'], $this->charge());
        $plan['charge_allocations']['shipping_cost']['remaining_vat'] = '0.00';
        try { $calculator->restore($plan); self::fail('Changed charge VAT was accepted.'); }
        catch (InvalidArgumentException) { self::assertTrue(true); }
        $bad = $this->charge();
        $bad['shipping_cost']['vat_category'] = 'E';
        $this->expectException(InvalidArgumentException::class);
        $calculator->calculate($this->lines(), [], $bad);
    }

    public function test_standard_only_monetary_totals_match_the_existing_charged_plan(): void
    {
        $line = $this->lines()[0];
        $discounts = ['order_discount' => '11.50', 'coupon_discount' => '10.35'];
        $old = (new ZatcaChargePricingPlan)->calculate([$line], $discounts, $this->charge());
        $candidate = (new ZatcaCategorizedChargePricingPlan)->calculate([$line], $discounts, $this->charge());
        foreach (['line_extension_amount', 'allowance_total', 'charge_total', 'tax_exclusive_amount',
            'vat_total', 'tax_inclusive_amount'] as $key) {
            self::assertSame($old['totals'][$key], $candidate['totals'][$key], $key);
        }
    }

    public function test_shipping_and_service_have_separate_frozen_entitlements(): void
    {
        $charges = $this->charge() + ['service_charge' => [
            'gross_amount' => '23.00', 'vat_category' => 'S', 'vat_rate' => '15.00',
        ]];
        $plan = (new ZatcaCategorizedChargePricingPlan)->calculate($this->lines(), [], $charges);
        self::assertSame('249.50', $plan['totals']['tax_inclusive_amount']);
        self::assertSame('19.50', $plan['totals']['vat_total']);
        self::assertSame('30.00', $plan['totals']['charge_total']);
        self::assertSame('11.50', $plan['charge_allocations']['shipping_cost']['remaining_gross']);
        self::assertSame('23.00', $plan['charge_allocations']['service_charge']['remaining_gross']);
        self::assertSame(['shipping_cost', 'service_charge'], array_keys($plan['charge_allocations']));
    }

    public function test_partial_combined_credit_preserves_item_and_charge_entitlements(): void
    {
        $plan = (new ZatcaCategorizedChargePricingPlan)->calculate($this->lines(), [], $this->charge());
        $snapshot = ['schema_version' => 6, 'currency' => 'SAR', 'pricing_plan' => $plan,
            'document_adjustments' => $plan['document_adjustments'],
            'totals' => ['line_total' => '215.00', 'vat_total' => '16.50', 'grand_total' => '226.50',
                'order_discount' => '0.00', 'coupon_discount' => '0.00',
                'shipping_cost' => '11.50', 'service_charge' => '0.00'],
            'lines' => $plan['original_lines']];
        $requests = [['source_line_id' => '9', 'quantity' => '0.5'],
            ['source_line_id' => '10', 'quantity' => '0.5']];
        $calculator = new ZatcaCategorizedChargeReturnPlan;
        $first = $calculator->calculate($snapshot, $requests, ['shipping_cost' => '5.75']);
        self::assertSame('113.25', $first['totals']['grand_total']);
        self::assertSame('8.25', $first['totals']['vat_total']);
        self::assertSame('5.75', $first['totals']['shipping_cost']);
        self::assertSame($first, $calculator->restore($snapshot, $first));
        $history = [];
        foreach ($first['cumulative'] as $line) {
            $id = $line['source_line_id'];
            unset($line['source_line_id']);
            $history[$id] = $line;
        }
        $second = $calculator->calculate($snapshot, $requests, ['shipping_cost' => '5.75'],
            $history, $first['charge_refund_plan']['cumulative']);
        self::assertSame('113.25', $second['totals']['grand_total']);
        self::assertSame([], $second['remaining_lines']);
        self::assertSame('0.00', $second['charge_refund_plan']['remaining']['shipping_cost']['gross_amount']);
        try {
            $calculator->calculate($snapshot, [['source_line_id' => '9', 'quantity' => '0.6']],
                ['shipping_cost' => '0.00'],
                $history, $first['charge_refund_plan']['cumulative']);
            self::fail('Repeated item credit was accepted.');
        } catch (InvalidArgumentException) { self::assertTrue(true); }
        $forged = $first;
        $forged['charge_refund_plan']['totals']['gross_amount'] = '6.75';
        try {
            $calculator->restore($snapshot, $forged);
            self::fail('Forged charge refund was accepted.');
        } catch (InvalidArgumentException) { self::assertTrue(true); }
    }

    public function test_full_credit_after_mixed_discount_and_coupon_does_not_repeat_allowances(): void
    {
        $plan = (new ZatcaCategorizedChargePricingPlan)->calculate($this->lines(),
            ['order_discount' => '21.50', 'coupon_discount' => '20.50'], $this->charge());
        $snapshot = ['schema_version' => 6, 'currency' => 'SAR', 'pricing_plan' => $plan,
            'document_adjustments' => $plan['document_adjustments'],
            'totals' => ['line_total' => '215.00', 'vat_total' => '13.50', 'grand_total' => '184.50',
                'order_discount' => '21.50', 'coupon_discount' => '20.50',
                'shipping_cost' => '11.50', 'service_charge' => '0.00'],
            'lines' => $plan['original_lines']];
        $credit = (new ZatcaCategorizedChargeReturnPlan)->calculate($snapshot,
            [['source_line_id' => '9', 'quantity' => '1'], ['source_line_id' => '10', 'quantity' => '1']],
            ['shipping_cost' => '10.35']);
        self::assertSame('184.50', $credit['totals']['grand_total']);
        self::assertSame('13.50', $credit['totals']['vat_total']);
        self::assertSame('10.35', $credit['totals']['shipping_cost']);
        self::assertSame('0.00', $credit['totals']['allowance_total']);
        self::assertSame([], $credit['remaining_lines']);
        self::assertSame('0.00', $credit['charge_refund_plan']['remaining']['shipping_cost']['gross_amount']);
        try {
            (new ZatcaChargeRefundPlan)->combinedTotals($snapshot, $credit['charge_refund_plan'], $credit['lines']);
            self::fail('Legacy standard-only combined totals accepted categorized credit lines.');
        } catch (InvalidArgumentException) { self::assertTrue(true); }
    }

    public function test_fractional_discounted_credit_requires_a_reconcilable_charge_split(): void
    {
        $plan = (new ZatcaCategorizedChargePricingPlan)->calculate($this->lines(),
            ['order_discount' => '21.50', 'coupon_discount' => '20.50'], $this->charge());
        $snapshot = ['schema_version' => 6, 'currency' => 'SAR', 'pricing_plan' => $plan,
            'document_adjustments' => $plan['document_adjustments'],
            'totals' => ['line_total' => '215.00', 'vat_total' => '13.50', 'grand_total' => '184.50',
                'order_discount' => '21.50', 'coupon_discount' => '20.50',
                'shipping_cost' => '11.50', 'service_charge' => '0.00'],
            'lines' => $plan['original_lines']];
        $calculator = new ZatcaCategorizedChargeReturnPlan;
        try {
            $calculator->calculate($snapshot, [
                ['source_line_id' => '9', 'quantity' => '0.5'],
                ['source_line_id' => '10', 'quantity' => '0.5'],
            ], ['shipping_cost' => '5.17']);
            self::fail('Unrepresentable half-quantity VAT split was accepted.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('No credit was saved', $error->getMessage());
        }
        $credit = $calculator->calculate($snapshot, [
            ['source_line_id' => '9', 'quantity' => '0.4'],
            ['source_line_id' => '10', 'quantity' => '0.4'],
        ], ['shipping_cost' => '4.14']);
        self::assertSame($credit, $calculator->restore($snapshot, $credit));
    }
}
