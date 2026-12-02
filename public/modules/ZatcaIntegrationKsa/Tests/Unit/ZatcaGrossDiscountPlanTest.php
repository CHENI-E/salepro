<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Services\ZatcaGrossDiscountPlan;
use PHPUnit\Framework\TestCase;

class ZatcaGrossDiscountPlanTest extends TestCase
{
    private function line(string $id = '7', string $net = '100.00', string $vat = '15.00', string $rate = '15.00'): array
    {
        return ['source_line_id' => $id, 'quantity' => '1', 'taxable_amount' => $net,
            'vat_amount' => $vat, 'vat_rate' => $rate, 'line_total' => bcadd($net, $vat, 2)];
    }

    public function test_gross_discount_maps_to_net_allowance_and_reduced_vat_without_changing_payable(): void
    {
        $result = (new ZatcaGrossDiscountPlan)->calculate([$this->line()], ['order_discount' => '11.50']);
        self::assertSame('10.00', $result['totals']['allowance_total']);
        self::assertSame('90.00', $result['totals']['tax_exclusive_amount']);
        self::assertSame('13.50', $result['totals']['vat_total']);
        self::assertSame('103.50', $result['totals']['tax_inclusive_amount']);
        self::assertSame('1.50', $result['line_allocations'][0]['vat_reduction']);
        self::assertSame('11.50', $result['document_adjustments'][0]['line_allocations'][0]['gross_discount']);
    }

    public function test_order_then_coupon_uses_remaining_balances_and_fixed_sequence(): void
    {
        $calculator = new ZatcaGrossDiscountPlan;
        $inputs = ['order_discount' => '11.50', 'coupon_discount' => '5.75'];
        $result = $calculator->calculate([$this->line()], $inputs);
        self::assertSame($result, $calculator->calculate([$this->line()], array_reverse($inputs, true)));
        self::assertSame('97.75', $result['totals']['tax_inclusive_amount']);
        self::assertSame('15.00', $result['totals']['allowance_total']);
        self::assertSame('12.75', $result['totals']['vat_total']);
    }

    public function test_line_order_does_not_change_allocations_and_original_input_is_unchanged(): void
    {
        $calculator = new ZatcaGrossDiscountPlan;
        $lines = [$this->line('9'), $this->line('7')];
        $copy = $lines;
        $result = $calculator->calculate($lines, ['order_discount' => '23.00']);
        self::assertSame($result, $calculator->calculate(array_reverse($lines), ['order_discount' => '23.00']));
        self::assertSame($copy, $lines);
        self::assertSame(['7', '9'], array_column($result['line_allocations'], 'source_line_id'));
        self::assertSame(['10.00', '10.00'], array_column($result['line_allocations'], 'net_allowance'));
        self::assertSame(['1.50', '1.50'], array_column($result['line_allocations'], 'vat_reduction'));
    }

    public function test_explicit_different_standard_rates_keep_separate_allowances(): void
    {
        // Arithmetic fixtures only; this does not authorize use of either rate.
        $result = (new ZatcaGrossDiscountPlan)->calculate([$this->line(), $this->line('8', '100', '5', '5')], ['order_discount' => '22']);
        self::assertSame('198.00', $result['totals']['tax_inclusive_amount']);
        self::assertSame('18.00', $result['totals']['vat_total']);
        self::assertSame(['15.00', '5.00'], array_column($result['document_adjustments'], 'vat_rate'));
        self::assertSame(['11.50', '10.50'], array_column($result['document_adjustments'], 'gross_amount'));
    }

    public function test_unrepresentable_penny_amount_is_rejected_instead_of_changing_payment(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('explicit rounding policy');
        (new ZatcaGrossDiscountPlan)->calculate([$this->line('7', '0.04', '0.01')], ['order_discount' => '0.01']);
    }

    public function test_all_small_discount_amounts_either_reconcile_exactly_or_explicitly_fail_rounding(): void
    {
        for ($cents = 0; $cents <= 23; $cents++) {
            $amount = bcdiv((string) $cents, '100', 2);
            try {
                $result = (new ZatcaGrossDiscountPlan)->calculate([$this->line('7', '0.20', '0.03')], ['order_discount' => $amount]);
                self::assertSame(bcsub('0.23', $amount, 2), $result['totals']['tax_inclusive_amount']);
                $allocation = $result['line_allocations'][0];
                self::assertSame($result['totals']['tax_inclusive_amount'], $allocation['remaining_gross']);
                self::assertSame($amount, bcadd($allocation['net_allowance'], $allocation['vat_reduction'], 2));
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('explicit rounding policy', $exception->getMessage());
            }
        }
    }

    public function test_zero_and_full_discount_preserve_balances(): void
    {
        $calculator = new ZatcaGrossDiscountPlan;
        $zero = $calculator->calculate([$this->line()], []);
        self::assertSame([], $zero['document_adjustments']);
        self::assertSame('115.00', $zero['line_allocations'][0]['remaining_gross']);
        $full = $calculator->calculate([$this->line()], ['order_discount' => '115.00']);
        self::assertSame('0.00', $full['totals']['tax_inclusive_amount']);
        self::assertSame('100.00', $full['line_allocations'][0]['net_allowance']);
        self::assertSame('15.00', $full['line_allocations'][0]['vat_reduction']);
    }

    public function test_bad_inputs_unknown_scope_and_duplicate_original_lines_are_rejected(): void
    {
        foreach ([['order_discount' => '-1'], ['order_discount' => null], ['order_discount' => 11.50], ['order_discount' => '0.001'],
            ['order_discount' => '116'], ['shipping_cost' => '10']] as $inputs) {
            try {
                (new ZatcaGrossDiscountPlan)->calculate([$this->line()], $inputs);
                self::fail('Invalid discounts accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotEmpty($exception->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        (new ZatcaGrossDiscountPlan)->calculate([$this->line(), $this->line()], []);
    }

    public function test_round_trip_ignores_json_object_key_order_but_detects_altered_allocations(): void
    {
        $calculator = new ZatcaGrossDiscountPlan;
        $plan = $calculator->calculate([$this->line()], ['order_discount' => '11.50']);
        $json = json_decode(json_encode($plan, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $json['inputs'] = array_reverse($json['inputs'], true);
        self::assertSame($plan, $calculator->restore(array_reverse($json, true)));
        foreach (['totals', 'line_allocations', 'version'] as $field) {
            $bad = $json;
            if ($field === 'totals') { $bad[$field]['vat_total'] = '14.00'; }
            elseif ($field === 'line_allocations') { $bad[$field][0]['remaining_vat'] = '14.00'; }
            else { $bad[$field] = 2; }
            try {
                $calculator->restore($bad);
                self::fail('Changed pricing plan accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotEmpty($exception->getMessage());
            }
        }
    }
}
