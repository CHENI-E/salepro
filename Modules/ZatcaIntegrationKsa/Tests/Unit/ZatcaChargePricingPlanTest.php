<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Services\ZatcaGrossDiscountPlan;
use PHPUnit\Framework\TestCase;

class ZatcaChargePricingPlanTest extends TestCase
{
    private function lines(): array
    {
        return [['source_line_id' => '41', 'quantity' => '1', 'taxable_amount' => '100.00',
            'vat_amount' => '15.00', 'vat_rate' => '15.00', 'line_total' => '115.00']];
    }

    private function charge(string $gross = '11.50', string $rate = '15.00'): array
    {
        return ['gross_amount' => $gross, 'vat_category' => 'S', 'vat_rate' => $rate];
    }

    public function test_shipping_and_service_preserve_gross_amount_and_serialize_explicit_net_charges(): void
    {
        $calculator = new ZatcaGrossDiscountPlan;
        $plan = $calculator->calculate($this->lines(), [], ['shipping_cost' => $this->charge(), 'service_charge' => $this->charge('5.75')]);
        self::assertSame(2, $plan['version']);
        self::assertSame('17.25', $plan['gross_charge_total']);
        self::assertSame('15.00', $plan['totals']['charge_total']);
        self::assertSame('17.25', $plan['totals']['vat_total']);
        self::assertSame('132.25', $plan['totals']['tax_inclusive_amount']);
        self::assertSame(['charge', 'charge'], array_column($plan['document_adjustments'], 'kind'));
        self::assertSame($plan, $calculator->restore($plan));
        self::assertSame('115.00', $plan['line_allocations'][0]['remaining_gross']);
        self::assertSame('11.50', $plan['charge_allocations']['shipping_cost']['remaining_gross']);
    }

    public function test_order_discount_precedes_charges_and_coupon_reduces_items_and_charges(): void
    {
        $plan = (new ZatcaGrossDiscountPlan)->calculate($this->lines(), ['order_discount' => '11.50', 'coupon_discount' => '11.50'], ['shipping_cost' => $this->charge()]);
        self::assertSame('103.50', $plan['totals']['tax_inclusive_amount']);
        self::assertSame('13.50', $plan['totals']['vat_total']);
        self::assertSame('20.00', $plan['totals']['allowance_total']);
        self::assertSame('93.15', $plan['line_allocations'][0]['remaining_gross']);
        self::assertSame('10.35', $plan['charge_allocations']['shipping_cost']['remaining_gross']);
        self::assertSame('41', $plan['document_adjustments'][2]['line_allocations'][0]['source_line_id']);
        self::assertSame('shipping_cost', $plan['document_adjustments'][2]['charge_allocations'][0]['source']);
    }

    public function test_charge_can_create_a_separate_explicit_standard_rate_group(): void
    {
        // Arithmetic fixtures, not legal authorization for any tax rate.
        $plan = (new ZatcaGrossDiscountPlan)->calculate($this->lines(), [], ['shipping_cost' => $this->charge('10.50', '5.00')]);
        self::assertSame('125.50', $plan['totals']['tax_inclusive_amount']);
        self::assertSame('15.50', $plan['totals']['vat_total']);
        self::assertCount(2, $plan['totals']['vat_breakdown']);
    }

    public function test_full_coupon_zeroes_item_and_charge_entitlement(): void
    {
        $plan = (new ZatcaGrossDiscountPlan)->calculate($this->lines(), ['coupon_discount' => '126.50'], ['shipping_cost' => $this->charge()]);
        self::assertSame('0.00', $plan['totals']['tax_inclusive_amount']);
        self::assertSame('0.00', $plan['totals']['vat_total']);
        self::assertSame('0.00', $plan['line_allocations'][0]['remaining_gross']);
        self::assertSame('0.00', $plan['charge_allocations']['shipping_cost']['remaining_gross']);
    }

    public function test_unmapped_unknown_overprecision_negative_and_unrepresentable_charges_fail(): void
    {
        foreach ([['shipping_cost' => ['gross_amount' => '11.50', 'vat_rate' => '15']],
            ['shipping_cost' => $this->charge('11.50', '0')], ['unknown' => $this->charge()],
            ['shipping_cost' => $this->charge('-1')], ['shipping_cost' => $this->charge('0.001')],
            ['shipping_cost' => $this->charge('0.04')], ['shipping_cost' => $this->charge('0')],
            ['shipping_cost' => array_replace($this->charge(), ['vat_category' => 'E'])]] as $charges) {
            try { (new ZatcaGrossDiscountPlan)->calculate($this->lines(), [], $charges); self::fail('Invalid charge must fail.'); }
            catch (InvalidArgumentException $error) { self::assertNotEmpty($error->getMessage()); }
        }
    }

    public function test_version_one_is_unchanged_and_version_two_tampering_is_rejected(): void
    {
        $calculator = new ZatcaGrossDiscountPlan;
        $legacy = $calculator->calculate($this->lines(), ['order_discount' => '11.50']);
        self::assertSame(1, $legacy['version']);
        self::assertArrayNotHasKey('charge_inputs', $legacy);
        self::assertSame($legacy, $calculator->restore($legacy));
        $plan = $calculator->calculate($this->lines(), [], ['shipping_cost' => $this->charge()]);
        foreach (['charge_inputs', 'charge_allocations', 'totals', 'document_adjustments', 'version'] as $key) {
            $changed = $plan;
            $changed[$key] = $key === 'version' ? 1 : [];
            try { $calculator->restore($changed); self::fail('Changed charge plan must fail.'); }
            catch (InvalidArgumentException $error) { self::assertNotEmpty($error->getMessage()); }
        }
    }
}
