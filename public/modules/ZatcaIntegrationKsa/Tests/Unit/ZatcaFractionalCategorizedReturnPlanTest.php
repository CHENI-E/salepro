<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Services\{ZatcaCategorizedPricingPlan, ZatcaFractionalCategorizedReturnPlan};
use PHPUnit\Framework\TestCase;

class ZatcaFractionalCategorizedReturnPlanTest extends TestCase
{
    private function original(): array
    {
        return (new ZatcaCategorizedPricingPlan)->calculate([[
            'source_line_id' => '1', 'quantity' => '1', 'taxable_amount' => '100.00',
            'vat_amount' => '15.00', 'line_total' => '115.00', 'vat_rate' => '15.00',
            'tax' => ['category' => 'S', 'rate' => '15.00', 'reason_code' => null, 'reason_text' => null],
        ]], ['order_discount' => '11.50', 'coupon_discount' => '10.35']);
    }

    public function test_two_consented_candidate_halves_reconcile_exact_original_entitlement(): void
    {
        $calculator = new ZatcaFractionalCategorizedReturnPlan;
        $request = [['source_line_id' => '1', 'quantity' => '0.5']];
        $original = $this->original();
        $first = $calculator->calculate($original, $request);
        self::assertSame('81.00', $original['line_allocations'][0]['remaining_taxable']);
        self::assertSame('12.15', $original['line_allocations'][0]['remaining_vat']);
        self::assertSame('46.59', $first['totals']['grand_total']);
        self::assertSame([['source_line_id' => '1', 'ideal_gross' => '46.58',
            'gross' => '46.59', 'rounding_adjustment' => '0.01']], $first['rounding_adjustments']);
        self::assertSame($first, $calculator->restore($original, $first));

        $evidence = $first['credit_evidence'][0];
        unset($evidence['source_line_id']);
        $second = $calculator->calculate($original, $request, ['1' => [$evidence]]);
        self::assertSame('46.56', $second['totals']['grand_total']);
        self::assertSame([], $second['remaining_lines']);
        self::assertSame('93.15', bcadd($first['totals']['grand_total'], $second['totals']['grand_total'], 2));
        self::assertSame('12.15', bcadd($first['totals']['vat_total'], $second['totals']['vat_total'], 2));
        self::assertSame($second, $calculator->restore($original, $second));
    }

    public function test_tampered_prior_credit_is_rejected(): void
    {
        $calculator = new ZatcaFractionalCategorizedReturnPlan;
        $request = [['source_line_id' => '1', 'quantity' => '0.5']];
        $first = $calculator->calculate($this->original(), $request);
        $evidence = $first['credit_evidence'][0];
        unset($evidence['source_line_id']);
        $evidence['gross'] = '46.58';
        $this->expectException(InvalidArgumentException::class);
        $calculator->calculate($this->original(), $request, ['1' => [$evidence]]);
    }

    public function test_full_credit_needs_no_rounding_consent_and_tampered_plan_cannot_restore(): void
    {
        $calculator = new ZatcaFractionalCategorizedReturnPlan;
        $original = $this->original();
        $credit = $calculator->calculate($original, [['source_line_id' => '1', 'quantity' => '1']]);
        self::assertSame('93.15', $credit['totals']['grand_total']);
        self::assertSame([], $credit['rounding_adjustments']);
        self::assertSame([], $credit['remaining_lines']);
        $credit['lines'][0]['vat_amount'] = '12.14';
        $this->expectException(InvalidArgumentException::class);
        $calculator->restore($original, $credit);
    }

    public function test_mixed_standard_zero_and_exempt_halves_preserve_categories_and_money(): void
    {
        $original = $this->original();
        $lines = $original['original_lines'];
        foreach (['Z' => 'VATEX-SA-32', 'E' => 'VATEX-SA-29'] as $category => $reason) {
            $lines[] = ['source_line_id' => (string) (count($lines) + 1), 'quantity' => '1',
                'taxable_amount' => '100.00', 'vat_amount' => '0.00',
                'line_total' => '100.00', 'vat_rate' => '0.00',
                'tax' => ['category' => $category, 'rate' => '0.00', 'reason_code' => $reason,
                    'reason_text' => 'Synthetic '.$reason.' only']];
        }
        $mixed = (new ZatcaCategorizedPricingPlan)->calculate($lines,
            ['order_discount' => '31.50', 'coupon_discount' => '28.35']);
        $request = array_map(static fn (array $line): array =>
            ['source_line_id' => $line['source_line_id'], 'quantity' => '0.5'], $lines);
        $calculator = new ZatcaFractionalCategorizedReturnPlan;
        $first = $calculator->calculate($mixed, $request);
        $history = [];
        foreach ($first['credit_evidence'] as $credit) {
            $id = $credit['source_line_id'];
            unset($credit['source_line_id']);
            $history[$id] = [$credit];
        }
        $second = $calculator->calculate($mixed, $request, $history);
        self::assertSame(['S', 'Z', 'E'], array_column(array_column($first['lines'], 'tax'), 'category'));
        self::assertSame(['12.15', '0.00', '0.00'], array_column($mixed['line_allocations'], 'remaining_vat'));
        self::assertSame('255.15', bcadd($first['totals']['grand_total'], $second['totals']['grand_total'], 2));
        self::assertSame('12.15', bcadd($first['totals']['vat_total'], $second['totals']['vat_total'], 2));
        self::assertSame([], $second['remaining_lines']);
        self::assertSame($first, $calculator->restore($mixed, $first));
        self::assertSame($second, $calculator->restore($mixed, $second));
    }

    public function test_fully_discounted_exempt_item_cannot_create_refund_or_vat(): void
    {
        $line = ['source_line_id' => '1', 'quantity' => '1', 'taxable_amount' => '0.01',
            'vat_amount' => '0.00', 'line_total' => '0.01', 'vat_rate' => '0.00',
            'tax' => ['category' => 'E', 'rate' => '0.00', 'reason_code' => 'VATEX-SA-29',
                'reason_text' => 'Synthetic exempt supply only']];
        $original = (new ZatcaCategorizedPricingPlan)->calculate([$line], ['order_discount' => '0.01']);
        $calculator = new ZatcaFractionalCategorizedReturnPlan;
        $first = $calculator->calculate($original, [['source_line_id' => '1', 'quantity' => '0.5']]);
        self::assertSame('0.00', $first['totals']['grand_total']);
        self::assertSame('0.00', $first['totals']['vat_total']);
        self::assertSame([], $first['rounding_adjustments']);
        $evidence = $first['credit_evidence'][0];
        unset($evidence['source_line_id']);
        $second = $calculator->calculate($original, [['source_line_id' => '1', 'quantity' => '0.5']],
            ['1' => [$evidence]]);
        self::assertSame('0.00', $second['totals']['grand_total']);
        self::assertSame([], $second['remaining_lines']);
    }
}
