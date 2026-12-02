<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Services\{ZatcaDiscountedReturnPlan, ZatcaGrossDiscountPlan};
use PHPUnit\Framework\TestCase;

class ZatcaDiscountedReturnPlanTest extends TestCase
{
    private function snapshot(string $qty = '1', string $discount = '11.50', string $coupon = '0', ?array $lines = null): array
    {
        $lines ??= [['source_line_id' => '7', 'quantity' => $qty, 'name' => 'Synthetic item', 'unit_code' => 'PCE',
            'unit_price' => round(100 / (float) $qty, 6), 'taxable_amount' => '100', 'vat_rate' => '15', 'vat_amount' => '15', 'line_total' => '115']];
        $plan = (new ZatcaGrossDiscountPlan)->calculate($lines, ['order_discount' => $discount, 'coupon_discount' => $coupon]);
        return ['schema_version' => 2, 'currency' => 'SAR', 'lines' => $lines,
            'pricing_plan' => $plan, 'document_adjustments' => $plan['document_adjustments'],
            'totals' => ['line_total' => $plan['original_gross'], 'grand_total' => $plan['totals']['tax_inclusive_amount'],
                'vat_total' => $plan['totals']['vat_total'], 'order_discount' => $discount, 'coupon_discount' => $coupon]];
    }

    private function request(string $qty = '0.5', string $id = '7'): array
    {
        return [['source_line_id' => $id, 'quantity' => $qty]];
    }

    private function history(array $result): array
    {
        $history = $result['history'];
        foreach ($result['cumulative'] as $line) {
            $id = $line['source_line_id'];
            unset($line['source_line_id']);
            $history[$id] = $line;
        }
        return $history;
    }

    public function test_two_halves_reconcile_to_discounted_original_without_discounting_twice(): void
    {
        $calculator = new ZatcaDiscountedReturnPlan;
        $snapshot = $this->snapshot();
        $first = $calculator->calculate($snapshot, $this->request());
        $second = $calculator->calculate($snapshot, $this->request(), $this->history($first));
        foreach ([$first, $second] as $result) {
            self::assertSame('45.00', $result['totals']['taxable_total']);
            self::assertSame('6.75', $result['totals']['vat_total']);
            self::assertSame('51.75', $result['totals']['grand_total']);
            self::assertSame('90.000000', $result['lines'][0]['unit_price']);
            self::assertSame('0.00', $result['totals']['order_discount']);
        }
        self::assertSame(['qty' => '1.000000', 'tax' => '13.50', 'total' => '103.50'], $this->history($second)[7]);
    }

    public function test_three_partial_returns_match_a_full_return_and_replay_is_deterministic(): void
    {
        $calculator = new ZatcaDiscountedReturnPlan;
        $snapshot = $this->snapshot('3');
        $history = [];
        for ($i = 0; $i < 3; $i++) {
            $result = $calculator->calculate($snapshot, $this->request('1'), $history);
            self::assertSame($result, $calculator->calculate($snapshot, $this->request('1'), $history));
            self::assertSame('34.50', $result['totals']['grand_total']);
            $history = $this->history($result);
        }
        $full = $calculator->calculate($snapshot, $this->request('3'));
        self::assertSame($full['totals']['grand_total'], $history[7]['total']);
        self::assertSame($full['totals']['vat_total'], $history[7]['tax']);
    }

    public function test_order_and_coupon_both_reduce_the_creditable_amount(): void
    {
        $result = (new ZatcaDiscountedReturnPlan)->calculate($this->snapshot('1', '11.50', '5.75'), $this->request('1'));
        self::assertSame('85.00', $result['totals']['taxable_total']);
        self::assertSame('12.75', $result['totals']['vat_total']);
        self::assertSame('97.75', $result['totals']['grand_total']);
    }

    public function test_quantity_overrun_after_previous_credit_is_rejected(): void
    {
        $calculator = new ZatcaDiscountedReturnPlan;
        $snapshot = $this->snapshot();
        $first = $calculator->calculate($snapshot, $this->request());
        $this->expectException(InvalidArgumentException::class);
        $calculator->calculate($snapshot, $this->request('0.500001'), $this->history($first));
    }

    public function test_unknown_duplicate_invalid_quantities_and_client_prices_are_rejected(): void
    {
        $bad = [[], $this->request('1', '99'), array_merge($this->request(), $this->request()),
            $this->request('0'), $this->request('-1'), $this->request('NaN'), $this->request('0.0000001'),
            [['source_line_id' => '7', 'quantity' => '0.5', 'price' => '1']]];
        foreach ($bad as $request) {
            try {
                (new ZatcaDiscountedReturnPlan)->calculate($this->snapshot(), $request);
                self::fail('Invalid request passed.');
            } catch (InvalidArgumentException $e) { self::assertNotEmpty($e->getMessage()); }
        }
    }

    public function test_malformed_or_inconsistent_history_is_not_silently_ignored(): void
    {
        foreach ([['qty' => '0.5', 'tax' => '6.75', 'total' => '57.50'],
            ['qty' => '0', 'tax' => '0', 'total' => '1'], ['qty' => '2', 'tax' => '0', 'total' => '0'],
            ['qty' => '0.5', 'tax' => '52', 'total' => '51.75'], ['qty' => '0.5', 'total' => '51.75'],
            ['qty' => '-1', 'tax' => '0', 'total' => '0']] as $entry) {
            try {
                (new ZatcaDiscountedReturnPlan)->calculate($this->snapshot(), $this->request(), [7 => $entry]);
                self::fail('Invalid history passed.');
            } catch (InvalidArgumentException $e) { self::assertNotEmpty($e->getMessage()); }
        }
        $this->expectException(InvalidArgumentException::class);
        (new ZatcaDiscountedReturnPlan)->calculate($this->snapshot(), $this->request(), [99 => ['qty' => '0', 'tax' => '0', 'total' => '0']]);
    }

    public function test_unrepresentable_partial_vat_is_blocked_without_changing_refund(): void
    {
        $calculator = new ZatcaDiscountedReturnPlan;
        $snapshot = $this->snapshot('100');
        $first = $calculator->calculate($snapshot, $this->request('10'));
        self::assertSame('1.35', $first['totals']['vat_total']);
        // The proposed 0.90/0.14 credit is valid alone, but its remaining
        // 80.10/12.01 cannot satisfy VAT rounding on a final full return.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('VAT/category rounding allocation');
        $calculator->calculate($snapshot, $this->request('1'), $this->history($first));
    }

    public function test_full_discount_returns_quantity_without_creating_money(): void
    {
        $result = (new ZatcaDiscountedReturnPlan)->calculate($this->snapshot('1', '115'), $this->request('1'));
        self::assertSame('0.00', $result['totals']['grand_total']);
        self::assertSame('0.00', $result['totals']['vat_total']);
        self::assertSame('1.000000', $result['cumulative'][0]['qty']);
    }

    public function test_json_restore_checks_frozen_return_values_and_original_plan(): void
    {
        $calculator = new ZatcaDiscountedReturnPlan;
        $snapshot = $this->snapshot();
        $result = $calculator->calculate($snapshot, $this->request());
        $roundTrip = json_decode(json_encode($result, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($result, $calculator->restore($snapshot, $roundTrip));
        foreach (['totals', 'lines', 'cumulative', 'original_pricing_digest'] as $field) {
            $changed = $result;
            $changed[$field] = [];
            try {
                $calculator->restore($snapshot, $changed);
                self::fail('Altered plan passed.');
            } catch (InvalidArgumentException $e) { self::assertNotEmpty($e->getMessage()); }
        }
        $this->expectException(InvalidArgumentException::class);
        $calculator->restore($this->snapshot('1', '23'), $result);
    }

    public function test_different_tax_rates_and_reordered_request_lines_keep_separate_amounts(): void
    {
        $lines = $this->snapshot()['lines'];
        $second = array_replace($lines[0], ['source_line_id' => '8', 'vat_rate' => '5', 'vat_amount' => '5', 'line_total' => '105']);
        $snapshot = $this->snapshot('1', '22', '0', [$lines[0], $second]);
        $requests = array_merge($this->request('1', '8'), $this->request('1', '7'));
        $calculator = new ZatcaDiscountedReturnPlan;
        $result = $calculator->calculate($snapshot, $requests);
        self::assertSame($result, $calculator->calculate($snapshot, array_reverse($requests)));
        self::assertSame(['13.50', '4.50'], array_column($result['lines'], 'vat_amount'));
        self::assertSame('198.00', $result['totals']['grand_total']);
    }

    public function test_every_permitted_partial_leaves_a_valid_exact_final_return(): void
    {
        $calculator = new ZatcaDiscountedReturnPlan;
        $snapshot = $this->snapshot('100');
        $accepted = $blocked = 0;
        for ($qty = 1; $qty < 100; $qty++) {
            try {
                $first = $calculator->calculate($snapshot, $this->request((string) $qty));
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('rounding allocation', $e->getMessage());
                $blocked++;
                continue;
            }
            // Do not catch errors from the final return: accepting the first
            // while rejecting its full remainder would be a regression.
            $final = $calculator->calculate($snapshot, $this->request((string) (100 - $qty)), $this->history($first));
            self::assertSame('103.50', bcadd($first['totals']['grand_total'], $final['totals']['grand_total'], 2));
            self::assertSame('13.50', bcadd($first['totals']['vat_total'], $final['totals']['vat_total'], 2));
            self::assertSame('90.00', bcadd($first['totals']['taxable_total'], $final['totals']['taxable_total'], 2));
            $accepted++;
        }
        self::assertGreaterThan(0, $accepted);
        self::assertGreaterThan(0, $blocked);
    }

    public function test_original_without_a_frozen_plan_is_not_guessed(): void
    {
        $snapshot = $this->snapshot();
        unset($snapshot['pricing_plan'], $snapshot['document_adjustments']);
        $snapshot['schema_version'] = 1;
        $snapshot['totals'] = ['grand_total' => '115', 'vat_total' => '15'];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('original frozen pricing plan');
        (new ZatcaDiscountedReturnPlan)->calculate($snapshot, $this->request());
    }
}
