<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Services\{ZatcaCategorizedPricingPlan, ZatcaCategorizedReturnPlan, ZatcaGrossDiscountPlan};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ZatcaCategorizedPricingTest extends TestCase
{
    private function line(string $id, string $category, string $net = '100.00', string $qty = '1', ?string $reason = null): array
    {
        $code = $reason ?? match ($category) { 'Z' => 'VATEX-SA-32', 'E' => 'VATEX-SA-29', 'O' => 'VATEX-SA-OOS', default => null };
        $vat = $category === 'S' ? bcadd(bcmul($net, '0.15', 6), '0.005', 2) : '0.00';
        return ['source_line_id' => $id, 'quantity' => $qty, 'taxable_amount' => $net, 'vat_amount' => $vat,
            'line_total' => bcadd($net, $vat, 2), 'vat_rate' => $category === 'S' ? '15.00' : '0.00',
            'tax' => ['category' => $category, 'rate' => $category === 'S' ? '15.00' : '0.00',
                'reason_code' => $code, 'reason_text' => $code ? 'Synthetic '.$code.' only' : null]];
    }

    public function test_mixed_standard_zero_and_exempt_discounts_preserve_tax_and_entitlements(): void
    {
        $calculator = new ZatcaCategorizedPricingPlan;
        $lines = [$this->line('1', 'S'), $this->line('2', 'Z'), $this->line('3', 'E')];
        $plan = $calculator->calculate($lines, ['order_discount' => '31.50', 'coupon_discount' => '28.35']);
        self::assertSame('255.15', $plan['totals']['tax_inclusive_amount']);
        self::assertSame('12.15', $plan['totals']['vat_total']);
        self::assertSame('243.00', $plan['totals']['tax_exclusive_amount']);
        self::assertSame('57.00', $plan['totals']['allowance_total']);
        self::assertCount(3, $plan['totals']['vat_breakdown']);
        self::assertCount(6, $plan['document_adjustments']);
        $allocations = array_column($plan['line_allocations'], null, 'source_line_id');
        self::assertSame('93.15', $allocations[1]['remaining_gross']);
        self::assertSame('81.00', $allocations[2]['remaining_gross']);
        self::assertSame('81.00', $allocations[3]['remaining_gross']);
        self::assertSame('VATEX-SA-32', $allocations[2]['tax']['reason_code']);
        self::assertSame($plan, $calculator->restore(json_decode(json_encode($plan), true)));
        self::assertSame($plan, $calculator->calculate(array_reverse($lines), ['coupon_discount' => '28.35', 'order_discount' => '31.50']));
    }

    public function test_distinct_reasons_and_explanations_do_not_merge_at_zero_percent(): void
    {
        $a = $this->line('1', 'Z');
        $b = $this->line('2', 'Z', reason: 'VATEX-SA-33');
        $c = $this->line('3', 'Z');
        $c['tax']['reason_text'] = 'Different verified supply explanation';
        $plan = (new ZatcaCategorizedPricingPlan)->calculate([$a, $b, $c], ['order_discount' => '30']);
        self::assertCount(3, $plan['totals']['vat_breakdown']);
        self::assertCount(3, $plan['document_adjustments']);
        self::assertSame('0.00', $plan['totals']['vat_total']);
        self::assertSame('270.00', $plan['totals']['tax_inclusive_amount']);
    }

    public function test_standard_only_result_matches_existing_version_one_monetary_contract(): void
    {
        $lines = [$this->line('1', 'S'), $this->line('2', 'S', '200')];
        $discounts = ['order_discount' => '34.50', 'coupon_discount' => '31.05'];
        $old = (new ZatcaGrossDiscountPlan)->calculate($lines, $discounts);
        $new = (new ZatcaCategorizedPricingPlan)->calculate($lines, $discounts);
        foreach (['line_extension_amount', 'allowance_total', 'charge_total', 'tax_exclusive_amount', 'vat_total', 'tax_inclusive_amount'] as $key) {
            self::assertSame($old['totals'][$key], $new['totals'][$key], $key);
        }
        self::assertSame($old, (new ZatcaGrossDiscountPlan)->restore($old));
        $this->expectException(InvalidArgumentException::class);
        (new ZatcaGrossDiscountPlan)->restore($new); // Not silently enabled in existing checkout/storage.
    }

    public function test_full_zero_rate_discount_leaves_exact_zero_and_zero_credit(): void
    {
        $plan = (new ZatcaCategorizedPricingPlan)->calculate([$this->line('1', 'E', '0.01')], ['order_discount' => '0.01']);
        self::assertSame('0.00', $plan['totals']['tax_inclusive_amount']);
        $credit = (new ZatcaCategorizedReturnPlan)->calculate($plan, [['source_line_id' => '1', 'quantity' => '1']]);
        self::assertSame('0.00', $credit['totals']['tax_inclusive_amount']);
        self::assertSame([], $credit['remaining_lines']);
    }

    public function test_repeated_zero_rate_returns_exhaust_discounted_amount_and_keep_frozen_reason(): void
    {
        $calculator = new ZatcaCategorizedPricingPlan;
        $plan = $calculator->calculate([$this->line('1', 'E', '1.00', '3')], ['order_discount' => '0.01']);
        $returns = new ZatcaCategorizedReturnPlan;
        $history = [];
        for ($i = 0; $i < 3; $i++) {
            $credit = $returns->calculate($plan, [['source_line_id' => '1', 'quantity' => '1']], $history);
            self::assertSame('0.33', $credit['totals']['tax_inclusive_amount']);
            self::assertSame('E', $credit['lines'][0]['tax']['category']);
            self::assertSame('VATEX-SA-29', $credit['lines'][0]['tax']['reason_code']);
            self::assertSame($credit, $returns->restore($plan, json_decode(json_encode($credit), true)));
            $entry = $credit['cumulative'][0];
            unset($entry['source_line_id']);
            $history[1] = $entry;
        }
        self::assertSame([], $credit['remaining_lines']);
        self::assertSame('0.99', $history[1]['total']);
        $this->expectException(InvalidArgumentException::class);
        $returns->calculate($plan, [['source_line_id' => '1', 'quantity' => '1']], $history);
    }

    public function test_partial_mixed_credit_preserves_categories_and_does_not_discount_twice(): void
    {
        $plan = (new ZatcaCategorizedPricingPlan)->calculate([$this->line('1', 'S'), $this->line('2', 'Z')], ['order_discount' => '21.50']);
        $calculator = new ZatcaCategorizedReturnPlan;
        $requests = [['source_line_id' => '1', 'quantity' => '0.4'], ['source_line_id' => '2', 'quantity' => '0.4']];
        $first = $calculator->calculate($plan, $requests);
        self::assertSame('77.40', $first['totals']['tax_inclusive_amount']);
        self::assertSame('5.40', $first['totals']['vat_total']);
        self::assertSame('0.00', $first['totals']['allowance_total']);
        $history = [];
        foreach ($first['cumulative'] as $row) { $id = $row['source_line_id']; unset($row['source_line_id']); $history[$id] = $row; }
        foreach ($requests as &$row) { $row['quantity'] = '0.6'; }
        unset($row);
        $last = $calculator->calculate($plan, $requests, $history);
        self::assertSame('116.10', $last['totals']['tax_inclusive_amount']);
        self::assertSame([], $last['remaining_lines']);
        self::assertSame('193.50', bcadd($first['totals']['tax_inclusive_amount'], $last['totals']['tax_inclusive_amount'], 2));
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_or_ambiguous_pricing_is_rejected(string $case): void
    {
        $lines = [$this->line('1', 'Z')];
        $discount = [];
        switch ($case) {
            case 'missing tax': unset($lines[0]['tax']); break;
            case 'missing reason': $lines[0]['tax']['reason_code'] = null; break;
            case 'wrong reason': $lines[0]['tax']['reason_code'] = 'VATEX-SA-29'; break;
            case 'positive zero VAT': $lines[0]['vat_amount'] = '1'; break;
            case 'wrong gross': $lines[0]['line_total'] = '99'; break;
            case 'rate mismatch': $lines[0]['vat_rate'] = '15'; break;
            case 'zero quantity': $lines[0]['quantity'] = '0'; break;
            case 'duplicate id': $lines[] = $lines[0]; break;
            case 'overdiscount': $discount['order_discount'] = '100.01'; break;
            case 'fractional cent': $discount['coupon_discount'] = '0.001'; break;
            case 'unmapped charges': $discount['shipping_cost'] = '1'; break;
            case 'outside allowance conflict': $lines[] = $this->line('2', 'O'); $discount['order_discount'] = '2'; break;
        }
        $this->expectException(InvalidArgumentException::class);
        (new ZatcaCategorizedPricingPlan)->calculate($lines, $discount);
    }

    public static function invalidInputs(): iterable
    {
        foreach (['missing tax', 'missing reason', 'wrong reason', 'positive zero VAT', 'wrong gross', 'rate mismatch',
            'zero quantity', 'duplicate id', 'overdiscount', 'fractional cent', 'unmapped charges', 'outside allowance conflict'] as $case) { yield $case => [$case]; }
    }

    public function test_outside_only_allowance_and_return_preserve_specific_explanation(): void
    {
        $plan = (new ZatcaCategorizedPricingPlan)->calculate([$this->line('1', 'O')], ['order_discount' => '10']);
        $credit = (new ZatcaCategorizedReturnPlan)->calculate($plan, [['source_line_id' => '1', 'quantity' => '1']]);
        self::assertSame('90.00', $credit['totals']['tax_inclusive_amount']);
        self::assertSame($plan['original_lines'][0]['tax'], $credit['lines'][0]['tax']);
    }

    public function test_modified_allocations_history_and_classification_are_not_restored(): void
    {
        $calculator = new ZatcaCategorizedPricingPlan;
        $plan = $calculator->calculate([$this->line('1', 'E')], ['order_discount' => '10']);
        $bad = $plan;
        $bad['line_allocations'][0]['tax']['reason_text'] = 'Changed';
        try { $calculator->restore($bad); self::fail('Changed classification was accepted.'); } catch (InvalidArgumentException) { self::assertTrue(true); }
        $returns = new ZatcaCategorizedReturnPlan;
        $request = [['source_line_id' => '1', 'quantity' => '0.5']];
        try { $returns->calculate($plan, $request, [1 => ['qty' => '0.25', 'tax' => '0', 'total' => '1']]); self::fail('Forged history accepted.'); }
        catch (InvalidArgumentException) { self::assertTrue(true); }
        $credit = $returns->calculate($plan, $request);
        $credit['lines'][0]['tax']['reason_code'] = 'VATEX-SA-30';
        $this->expectException(InvalidArgumentException::class);
        $returns->restore($plan, $credit);
    }
}
