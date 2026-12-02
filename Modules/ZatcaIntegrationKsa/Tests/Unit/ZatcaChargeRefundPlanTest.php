<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Services\{ZatcaChargeRefundPlan, ZatcaGrossDiscountPlan, ZatcaDiscountedReturnPlan};
use PHPUnit\Framework\TestCase;

class ZatcaChargeRefundPlanTest extends TestCase
{
    private function snapshot(string $shipping = '11.50', string $order = '0', string $coupon = '0', ?string $service = null): array
    {
        $lines = [['source_line_id' => '7', 'quantity' => '1', 'name' => 'Synthetic item', 'unit_code' => 'PCE',
            'unit_price' => '100', 'taxable_amount' => '100', 'vat_rate' => '15', 'vat_amount' => '15', 'line_total' => '115']];
        $charges = ['shipping_cost' => ['gross_amount' => $shipping, 'vat_category' => 'S', 'vat_rate' => '15']];
        if ($service !== null) { $charges['service_charge'] = ['gross_amount' => $service, 'vat_category' => 'S', 'vat_rate' => '15']; }
        $plan = (new ZatcaGrossDiscountPlan)->calculate($lines, ['order_discount' => $order, 'coupon_discount' => $coupon], $charges);
        return ['schema_version' => 2, 'currency' => 'SAR', 'lines' => $lines,
            'pricing_plan' => $plan, 'document_adjustments' => $plan['document_adjustments'],
            'totals' => ['line_total' => $plan['original_gross'], 'grand_total' => $plan['totals']['tax_inclusive_amount'],
                'vat_total' => $plan['totals']['vat_total'], 'order_discount' => $order, 'coupon_discount' => $coupon,
                'shipping_cost' => $shipping, 'service_charge' => $service ?? '0']];
    }

    public function test_explicit_zero_keeps_charges_without_inventing_a_refund(): void
    {
        $result = (new ZatcaChargeRefundPlan)->calculate($this->snapshot(service: '5.75'), ['shipping_cost' => '0', 'service_charge' => '0']);
        self::assertSame([], $result['charges']);
        self::assertSame('0.00', $result['totals']['gross_amount']);
        self::assertSame('11.50', $result['remaining']['shipping_cost']['gross_amount']);
        self::assertSame('5.75', $result['remaining']['service_charge']['gross_amount']);
    }

    public function test_coupon_reduced_charge_and_item_credit_exactly_exhaust_original_payable(): void
    {
        $calculator = new ZatcaChargeRefundPlan;
        $snapshot = $this->snapshot('11.50', '11.50', '11.50');
        $result = $calculator->calculate($snapshot, ['shipping_cost' => '10.35']);
        self::assertSame(['net_amount' => '9.00', 'vat_amount' => '1.35', 'gross_amount' => '10.35'], $result['totals']);
        self::assertSame('0.00', $result['remaining']['shipping_cost']['gross_amount']);
        $totals = $calculator->combinedTotals($snapshot, $result, [['quantity' => '1', 'unit_price' => '81',
            'taxable_amount' => '81', 'vat_rate' => '15', 'vat_amount' => '12.15', 'line_total' => '93.15']]);
        self::assertSame('103.50', $totals['tax_inclusive_amount']);
        self::assertSame('13.50', $totals['vat_total']);
        self::assertSame('9.00', $totals['charge_total']);
        self::assertSame($result, $calculator->restore($snapshot, json_decode(json_encode($result), true)));
        $this->expectException(InvalidArgumentException::class);
        $calculator->calculate($snapshot, ['shipping_cost' => '11.50']);
    }

    public function test_two_partial_charge_refunds_preserve_tax_and_prevent_a_third(): void
    {
        $calculator = new ZatcaChargeRefundPlan;
        $snapshot = $this->snapshot();
        $first = $calculator->calculate($snapshot, ['shipping_cost' => '5.75']);
        $second = $calculator->calculate($snapshot, ['shipping_cost' => '5.75'], $first['cumulative']);
        self::assertSame($first['totals'], $second['totals']);
        self::assertSame(['net_amount' => '10.00', 'vat_amount' => '1.50', 'gross_amount' => '11.50'], $second['cumulative']['shipping_cost']);
        self::assertSame('0.00', $second['remaining']['shipping_cost']['gross_amount']);
        $this->expectException(InvalidArgumentException::class);
        $calculator->calculate($snapshot, ['shipping_cost' => '0.01'], $second['cumulative']);
    }

    public function test_separate_charges_keep_separate_entitlements(): void
    {
        $calculator = new ZatcaChargeRefundPlan;
        $snapshot = $this->snapshot(service: '5.75');
        $first = $calculator->calculate($snapshot, ['service_charge' => '5.75', 'shipping_cost' => '0']);
        self::assertSame('service_charge', $first['charges'][0]['source']);
        self::assertSame('11.50', $first['remaining']['shipping_cost']['gross_amount']);
        $second = $calculator->calculate($snapshot, ['shipping_cost' => '11.50', 'service_charge' => '0'], $first['cumulative']);
        self::assertSame('11.50', $second['totals']['gross_amount']);
        self::assertSame('0.00', $second['remaining']['service_charge']['gross_amount']);
    }

    public function test_missing_unknown_approximate_negative_or_overprecision_requests_fail(): void
    {
        foreach ([[], ['shipping_cost' => null], ['service_charge' => '1'], ['shipping_cost' => '0', 'extra' => '1'],
            ['shipping_cost' => '-1'], ['shipping_cost' => '0.001'], ['shipping_cost' => 0.1],
            ['shipping_cost' => ['gross_amount' => '1', 'vat_rate' => '5']]] as $request) {
            try { (new ZatcaChargeRefundPlan)->calculate($this->snapshot(), $request); self::fail('Invalid request passed.'); }
            catch (InvalidArgumentException $error) { self::assertNotEmpty($error->getMessage()); }
        }
    }

    public function test_unknown_excessive_or_inconsistent_history_fails_even_when_refunding_zero(): void
    {
        foreach ([['service_charge' => ['net_amount' => '0', 'vat_amount' => '0', 'gross_amount' => '0']],
            ['shipping_cost' => null], ['shipping_cost' => ['gross_amount' => '1']],
            ['shipping_cost' => ['net_amount' => '5', 'vat_amount' => '0.74', 'gross_amount' => '5.74']],
            ['shipping_cost' => ['net_amount' => '11', 'vat_amount' => '1.65', 'gross_amount' => '12.65']],
            ['shipping_cost' => ['net_amount' => '-1', 'vat_amount' => '0', 'gross_amount' => '0']]] as $history) {
            try { (new ZatcaChargeRefundPlan)->calculate($this->snapshot(), ['shipping_cost' => '0'], $history); self::fail('Invalid history passed.'); }
            catch (InvalidArgumentException $error) { self::assertNotEmpty($error->getMessage()); }
        }
    }

    public function test_unrepresentable_current_or_remaining_vat_is_rejected(): void
    {
        foreach (['0.04', '0.12'] as $gross) {
            try { (new ZatcaChargeRefundPlan)->calculate($this->snapshot('1.15'), ['shipping_cost' => $gross]); self::fail('Invalid rounding passed.'); }
            catch (InvalidArgumentException $error) { self::assertNotEmpty($error->getMessage()); }
        }
        $calculator = new ZatcaChargeRefundPlan;
        $history = [];
        for ($i = 0; $i < 5; $i++) {
            $result = $calculator->calculate($this->snapshot('1.15'), ['shipping_cost' => '0.23'], $history);
            $history = $result['cumulative'];
            self::assertSame('0.03', $result['totals']['vat_amount']);
        }
        self::assertSame('0.00', $result['remaining']['shipping_cost']['gross_amount']);
        self::assertSame('0.15', $history['shipping_cost']['vat_amount']);
    }

    public function test_combined_item_charge_category_rounding_cannot_be_silently_changed(): void
    {
        $calculator = new ZatcaChargeRefundPlan;
        $snapshot = $this->snapshot('0.03');
        $result = $calculator->calculate($snapshot, ['shipping_cost' => '0.03']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('category-rounding');
        $calculator->combinedTotals($snapshot, $result, [['quantity' => '1', 'unit_price' => '0.03',
            'taxable_amount' => '0.03', 'vat_rate' => '15', 'vat_amount' => '0', 'line_total' => '0.03']]);
    }

    public function test_fully_discounted_charge_has_no_monetary_refund(): void
    {
        $snapshot = $this->snapshot('11.50', '0', '126.50');
        $calculator = new ZatcaChargeRefundPlan;
        $result = $calculator->calculate($snapshot, ['shipping_cost' => '0']);
        self::assertSame('0.00', $result['remaining']['shipping_cost']['gross_amount']);
        $this->expectException(InvalidArgumentException::class);
        $calculator->calculate($snapshot, ['shipping_cost' => '0.01']);
    }

    public function test_modified_plan_or_original_snapshot_cannot_be_restored(): void
    {
        $calculator = new ZatcaChargeRefundPlan;
        $snapshot = $this->snapshot();
        $original = $calculator->calculate($snapshot, ['shipping_cost' => '5.75']);
        foreach (['totals', 'remaining', 'cumulative', 'original_pricing_digest'] as $field) {
            $modified = $original;
            $modified[$field] = 'tampered';
            try { $calculator->restore($snapshot, $modified); self::fail('Modified plan passed.'); }
            catch (InvalidArgumentException $error) { self::assertNotEmpty($error->getMessage()); }
        }
        $snapshot['totals']['shipping_cost'] = '0';
        $this->expectException(InvalidArgumentException::class);
        $calculator->restore($snapshot, $original);
    }

    public function test_charge_only_credit_is_not_disguised_as_an_inventory_return(): void
    {
        $calculator = new ZatcaChargeRefundPlan;
        $snapshot = $this->snapshot();
        $result = $calculator->calculate($snapshot, ['shipping_cost' => '11.50']);
        $this->expectException(InvalidArgumentException::class);
        $calculator->combinedTotals($snapshot, $result, []);
    }

    public function test_combined_item_and_charge_return_restores_and_does_not_double_discount(): void
    {
        $snapshot = $this->snapshot('11.50', '11.50', '11.50');
        $calculator = new ZatcaDiscountedReturnPlan;
        $result = $calculator->calculateWithCharges($snapshot, [['source_line_id' => '7', 'quantity' => '1']], ['shipping_cost' => '10.35']);
        self::assertSame(2, $result['version']);
        self::assertSame('93.15', $result['lines'][0]['line_total']);
        self::assertSame('93.15', $result['totals']['line_total']);
        self::assertSame('103.50', $result['totals']['grand_total']);
        self::assertSame('90.00', $result['totals']['taxable_total']);
        self::assertSame('13.50', $result['totals']['vat_total']);
        self::assertSame('10.35', $result['totals']['shipping_cost']);
        self::assertSame('0.00', $result['totals']['order_discount']);
        self::assertSame('9.00', $result['document_adjustments'][0]['amount']);
        self::assertSame($result, $calculator->restore($snapshot, json_decode(json_encode($result), true)));
        $result['totals']['grand_total'] = '115.00';
        $this->expectException(InvalidArgumentException::class);
        $calculator->restore($snapshot, $result);
    }

    public function test_partial_items_can_keep_shipping_then_explicitly_refund_it_on_final_return(): void
    {
        $snapshot = $this->snapshot();
        $calculator = new ZatcaDiscountedReturnPlan;
        $requests = [['source_line_id' => '7', 'quantity' => '0.5']];
        $first = $calculator->calculateWithCharges($snapshot, $requests, ['shipping_cost' => '0']);
        self::assertSame('57.50', $first['totals']['grand_total']);
        $entry = $first['cumulative'][0];
        unset($entry['source_line_id']);
        $second = $calculator->calculateWithCharges($snapshot, $requests, ['shipping_cost' => '11.50'],
            [7 => $entry], $first['charge_refund_plan']['cumulative']);
        self::assertSame('69.00', $second['totals']['grand_total']);
        self::assertSame('9.00', $second['totals']['vat_total']);
        self::assertSame('126.50', bcadd($first['totals']['grand_total'], $second['totals']['grand_total'], 2));
        self::assertSame('0.00', $second['charge_refund_plan']['remaining']['shipping_cost']['gross_amount']);
        self::assertSame($second, $calculator->restore($snapshot, $second));
    }

    public function test_live_item_only_entry_still_refuses_charged_originals(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('explicit charge refund allocation');
        (new ZatcaDiscountedReturnPlan)->calculate($this->snapshot(), [['source_line_id' => '7', 'quantity' => '1']]);
    }

    public function test_valid_current_credit_cannot_strand_a_combined_remainder_vat_cent(): void
    {
        // Current item .04/.01 and charge .01/0 combine correctly. The
        // remainder 99.96/14.99 plus .01/0 does not: 99.97 at 15% needs 15.00.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('remaining VAT/category');
        (new ZatcaDiscountedReturnPlan)->calculateWithCharges($this->snapshot('0.02'),
            [['source_line_id' => '7', 'quantity' => '0.0004']], ['shipping_cost' => '0.01']);
    }
}
