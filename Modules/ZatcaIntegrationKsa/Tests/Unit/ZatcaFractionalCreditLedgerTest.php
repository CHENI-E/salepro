<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Services\{ZatcaCategorizedPricingPlan, ZatcaFractionalCategorizedReturnPlan, ZatcaFractionalCreditLedger};
use PHPUnit\Framework\TestCase;

class ZatcaFractionalCreditLedgerTest extends TestCase
{
    private function original(): array
    {
        return (new ZatcaCategorizedPricingPlan)->calculate([[
            'source_line_id' => '1', 'quantity' => '1', 'taxable_amount' => '100.00',
            'vat_amount' => '15.00', 'line_total' => '115.00', 'vat_rate' => '15.00',
            'tax' => ['category' => 'S', 'rate' => '15.00', 'reason_code' => null, 'reason_text' => null],
        ]], ['order_discount' => '11.50', 'coupon_discount' => '10.35']);
    }

    public function test_history_is_reconstructed_from_every_verified_previous_plan(): void
    {
        $original = $this->original();
        $calculator = new ZatcaFractionalCategorizedReturnPlan;
        $ledger = new ZatcaFractionalCreditLedger;
        $request = [['source_line_id' => '1', 'quantity' => '0.5']];
        $first = $calculator->calculate($original, $request);
        $history = $ledger->history($original, [$first]);
        self::assertSame('46.59', $history[1][0]['gross']);
        $second = $calculator->calculate($original, $request, $history);
        $complete = $ledger->history($original, [$first, $second]);
        self::assertSame(['46.59', '46.56'], array_column($complete[1], 'gross'));
        self::assertSame('93.15', bcadd($complete[1][0]['gross'], $complete[1][1]['gross'], 2));
    }

    public function test_missing_or_reordered_previous_plan_is_rejected(): void
    {
        $original = $this->original();
        $calculator = new ZatcaFractionalCategorizedReturnPlan;
        $ledger = new ZatcaFractionalCreditLedger;
        $request = [['source_line_id' => '1', 'quantity' => '0.5']];
        $first = $calculator->calculate($original, $request);
        $second = $calculator->calculate($original, $request, $ledger->history($original, [$first]));
        foreach ([[$second], [$second, $first]] as $invalid) {
            try {
                $ledger->history($original, $invalid);
                self::fail('Missing or reordered credit was accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_changed_persisted_money_is_rejected(): void
    {
        $original = $this->original();
        $calculator = new ZatcaFractionalCategorizedReturnPlan;
        $credit = $calculator->calculate($original, [['source_line_id' => '1', 'quantity' => '0.5']]);
        $credit['credit_evidence'][0]['gross'] = '46.58';
        $this->expectException(InvalidArgumentException::class);
        (new ZatcaFractionalCreditLedger)->history($original, [$credit]);
    }

    public function test_credit_from_a_different_frozen_invoice_plan_is_rejected(): void
    {
        $original = $this->original();
        $credit = (new ZatcaFractionalCategorizedReturnPlan)->calculate($original,
            [['source_line_id' => '1', 'quantity' => '0.5']]);
        $other = (new ZatcaCategorizedPricingPlan)->calculate($original['original_lines'],
            ['order_discount' => '10.00', 'coupon_discount' => '10.35']);
        $this->expectException(InvalidArgumentException::class);
        (new ZatcaFractionalCreditLedger)->history($other, [$credit]);
    }
}
