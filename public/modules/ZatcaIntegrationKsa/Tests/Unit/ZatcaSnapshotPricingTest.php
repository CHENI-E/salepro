<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Services\{ZatcaGrossDiscountPlan, ZatcaSnapshotPricing};
use PHPUnit\Framework\TestCase;

class ZatcaSnapshotPricingTest extends TestCase
{
    private function snapshot(): array
    {
        $lines = [['source_line_id' => '7', 'quantity' => '1', 'unit_price' => '100',
            'taxable_amount' => '100', 'vat_amount' => '15', 'vat_rate' => '15', 'line_total' => '115']];
        $plan = (new ZatcaGrossDiscountPlan)->calculate($lines, ['order_discount' => '11.50']);
        return ['schema_version' => 2, 'currency' => 'SAR', 'lines' => $lines, 'pricing_plan' => $plan,
            'document_adjustments' => $plan['document_adjustments'], 'totals' => [
                'line_total' => '115', 'grand_total' => '103.50', 'vat_total' => '13.50',
                'order_discount' => '11.50', 'coupon_discount' => '0', 'shipping_cost' => '0', 'service_charge' => '0']];
    }

    public function test_restores_json_snapshot_and_accepts_object_key_reordering(): void
    {
        $snapshot = json_decode(json_encode($this->snapshot(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $snapshot['document_adjustments'][0] = array_reverse($snapshot['document_adjustments'][0], true);
        self::assertSame($snapshot['pricing_plan'], (new ZatcaSnapshotPricing)->validate($snapshot, 'invoice'));
    }

    public function test_tampering_or_unsupported_features_fail_closed(): void
    {
        $mutations = [
            fn (&$s) => $s['lines'][0]['quantity'] = '2',
            fn (&$s) => $s['lines'][0]['source_line_id'] = '8',
            fn (&$s) => $s['lines'][0]['unit_price'] = '99',
            fn (&$s) => $s['lines'][0]['vat_amount'] = '14',
            fn (&$s) => $s['lines'][] = $s['lines'][0],
            fn (&$s) => $s['lines'] = [],
            fn (&$s) => $s['totals']['grand_total'] = '103.51',
            fn (&$s) => $s['totals']['vat_total'] = '15',
            fn (&$s) => $s['totals']['order_discount'] = '10',
            fn (&$s) => $s['totals']['shipping_cost'] = '1',
            fn (&$s) => $s['totals']['order_tax_rate'] = '15',
            fn (&$s) => $s['document_adjustments'][0]['amount'] = '9.00',
            fn (&$s) => $s['pricing_plan']['totals']['vat_total'] = '15.00',
            fn (&$s) => $s['currency'] = 'USD',
            fn (&$s) => $s['schema_version'] = 1,
            fn (&$s) => $s['pricing_plan'] = null,
        ];
        foreach ($mutations as $mutate) {
            $snapshot = $this->snapshot();
            $mutate($snapshot);
            try {
                (new ZatcaSnapshotPricing)->validate($snapshot, 'invoice');
                self::fail('Inconsistent planned snapshot passed.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotEmpty($exception->getMessage());
            }
        }
    }

    public function test_plan_cannot_enable_an_unmapped_credit_or_debit_note(): void
    {
        foreach (['credit_note', 'debit_note'] as $type) {
            try {
                (new ZatcaSnapshotPricing)->validate($this->snapshot(), $type);
                self::fail('Adjusted note passed without a return/debit mapping.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('sale invoice snapshot', $exception->getMessage());
            }
        }
    }

    public function test_removing_plan_cannot_fall_back_to_unadjusted_amounts(): void
    {
        $snapshot = $this->snapshot();
        unset($snapshot['pricing_plan']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('missing pricing plan');
        (new ZatcaSnapshotPricing)->validate($snapshot, 'invoice');
    }

    public function test_legacy_unadjusted_snapshot_remains_supported(): void
    {
        $snapshot = $this->snapshot();
        unset($snapshot['pricing_plan'], $snapshot['document_adjustments']);
        $snapshot['schema_version'] = 1;
        $snapshot['totals'] = ['grand_total' => '115', 'vat_total' => '15'];
        self::assertNull((new ZatcaSnapshotPricing)->validate($snapshot, 'invoice'));
        self::assertNull((new ZatcaSnapshotPricing)->validate($snapshot, 'credit_note'));
    }
}
