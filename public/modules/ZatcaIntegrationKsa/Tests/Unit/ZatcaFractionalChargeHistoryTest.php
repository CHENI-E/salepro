<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Services\ZatcaFractionalChargeAllocation;
use Modules\ZatcaIntegrationKsa\Services\ZatcaFractionalChargeHistory;
use PHPUnit\Framework\TestCase;

class ZatcaFractionalChargeHistoryTest extends TestCase
{
    public function test_two_disclosed_half_refunds_replay_to_exact_original_charge_and_vat(): void
    {
        $credits = $this->twoHalves();
        $totals = (new ZatcaFractionalChargeHistory)->replay('9.00', '1.35', '15.00', $credits);

        self::assertSame('9.00', $totals['net']);
        self::assertSame('1.35', $totals['vat']);
        self::assertSame('10.35', $totals['gross']);
        self::assertSame('0.00', $totals['remaining_net']);
        self::assertSame('0.00', $totals['remaining_vat']);
    }

    public function test_reordered_associative_evidence_keys_do_not_change_the_result(): void
    {
        $credits = $this->twoHalves();
        $credits[0] = array_reverse($credits[0], true);
        self::assertSame('10.35', (new ZatcaFractionalChargeHistory)
            ->replay('9.00', '1.35', '15.00', $credits)['gross']);
    }

    public function test_tampered_omitted_and_reordered_history_is_rejected(): void
    {
        $valid = $this->twoHalves();
        $tampered = $valid;
        $tampered[0]['rounding_adjustment'] = '0.00';
        $omitted = $valid;
        unset($omitted[0]['requested_gross']);
        $extra = $valid;
        $extra[0]['untrusted'] = 'value';
        foreach ([$tampered, $omitted, $extra, array_reverse($valid), [$valid[1]], [1 => $valid[0]]] as $credits) {
            try {
                (new ZatcaFractionalChargeHistory)->replay('9.00', '1.35', '15.00', $credits);
                self::fail('Invalid charge credit history was accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_empty_history_still_validates_the_original_tax_entitlement(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ZatcaFractionalChargeHistory)->replay('9.00', '1.34', '15.00', []);
    }

    private function twoHalves(): array
    {
        $calculator = new ZatcaFractionalChargeAllocation;
        $first = $calculator->calculate('9.00', '1.35', '0.00', '0.00', '5.18', '15.00');
        $second = $calculator->calculate('9.00', '1.35', $first['net'], $first['vat'], '5.17', '15.00');

        return [$first, $second];
    }
}
