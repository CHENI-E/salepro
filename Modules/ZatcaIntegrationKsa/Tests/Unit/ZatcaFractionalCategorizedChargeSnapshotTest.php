<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use Corecave\Zatca\Enums\{InvoiceSubType, InvoiceType};
use Corecave\Zatca\Invoice\InvoiceBuilder;
use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Services\{SaleProUblGenerator, SaleProXmlValidator, ZatcaCategorizedChargePricingPlan, ZatcaCategorizedInvoice, ZatcaFiscalPrintAmounts, ZatcaFractionalCategorizedChargeCreditLedger, ZatcaFractionalCategorizedChargeReturnPlan, ZatcaSnapshotPricing};
use PHPUnit\Framework\TestCase;

class ZatcaFractionalCategorizedChargeSnapshotTest extends TestCase
{
    public function test_schema_nine_reconstructs_both_partial_credit_amounts(): void
    {
        foreach ([false, true] as $second) {
            [$snapshot] = $this->snapshot($second);
            $pricing = (new ZatcaSnapshotPricing)->validate($snapshot, 'credit_note');
            self::assertSame($second ? '62.66' : '62.69', $pricing['totals']['tax_inclusive_amount']);
            self::assertSame($second ? '8.17' : '8.18', $pricing['totals']['vat_total']);
            self::assertSame($second ? '5.16' : '5.19', $pricing['totals']['gross_charge_total'] ??
                $snapshot['return_pricing']['plan']['charge_refund_plan']['totals']['gross_amount']);
        }
    }

    public function test_schema_nine_rejects_changed_charge_line_and_wrong_schema(): void
    {
        [$snapshot] = $this->snapshot();
        $changes = [
            ['lines' => [array_replace($snapshot['lines'][0], ['vat_amount' => '7.49'])]],
            ['document_adjustments' => []],
            ['schema_version' => 7],
            ['schema_version' => 8],
        ];
        foreach ($changes as $change) {
            try {
                (new ZatcaSnapshotPricing)->validate(array_replace($snapshot, $change), 'credit_note');
                self::fail('Tampered fractional charge credit snapshot was accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        $snapshot['return_pricing']['plan']['charge_refund_plan']['credit_evidence']['shipping_cost']['gross'] = '5.18';
        $this->expectException(InvalidArgumentException::class);
        (new ZatcaSnapshotPricing)->validate($snapshot, 'credit_note');
    }

    public function test_schema_nine_xml_and_print_match_the_reviewed_charge_and_vat(): void
    {
        $identity = ['name' => 'Unit Test Only', 'vat_number' => '300000000000003',
            'registration_number' => '1010010000', 'address' => ['street' => 'Test Street',
                'building' => '1234', 'district' => 'Test', 'city' => 'Riyadh',
                'postal_code' => '12214', 'country' => 'SA']];
        foreach ([false, true] as $second) {
            [$snapshot] = $this->snapshot($second);
            $line = $snapshot['lines'][0];
            $pricing = (new ZatcaSnapshotPricing)->validate($snapshot, 'credit_note');
            $builder = FractionalChargedCreditUnitBuilder::creditNoteWithoutLaravel()
                ->setUuid('c5ce3b28-8517-4297-9e41-aeae7379eb44')
                ->setInvoiceNumber('UNIT-FRACTIONAL-CHARGED-CREDIT')
                ->setIssueDate('2026-09-25 10:00:00')->setSupplyDate('2026-09-25')
                ->setCurrency('SAR')->setIcv(2)
                ->setPreviousInvoiceHash(base64_encode(hash('sha256', '0', true)))
                ->setSeller($identity)->setBuyer($identity)
                ->setOriginalInvoice('UNIT-ORIGINAL')->setReason('Synthetic partial return');
            $builder->addLineItem(['id' => (int) $line['source_line_id'], 'name' => $line['name'],
                'quantity' => $line['quantity'], 'unit_price' => $line['unit_price'],
                'vat_category' => $line['tax']['category'], 'vat_rate' => $line['vat_rate'],
                'unit_code' => 'PCE']);
            $xml = (new SaleProUblGenerator)->generateForClearance(
                new ZatcaCategorizedInvoice($builder->build(), $pricing));
            self::assertTrue((new SaleProXmlValidator)->validate($xml));
            $expected = $second ? '62.66' : '62.69';
            self::assertStringContainsString('<cbc:PayableAmount currencyID="SAR">'.$expected.'</cbc:PayableAmount>', $xml);
            $print = (new ZatcaFiscalPrintAmounts)->fromSnapshot($snapshot, $xml, 'credit_note');
            self::assertSame($expected, $print['tax_inclusive_amount']);
            self::assertSame($second ? '8.17' : '8.18', $print['vat_total']);
            self::assertSame($second ? '4.49' : '4.51', $print['charge_total']);
        }
    }

    private function snapshot(bool $second = false): array
    {
        $line = ['source_line_id' => '1', 'quantity' => '1', 'taxable_amount' => '100.00',
            'vat_amount' => '15.00', 'line_total' => '115.00', 'vat_rate' => '15.00',
            'tax' => ['category' => 'S', 'rate' => '15.00', 'reason_code' => null, 'reason_text' => null]];
        $pricing = (new ZatcaCategorizedChargePricingPlan)->calculate([$line], [],
            ['shipping_cost' => ['gross_amount' => '10.35', 'vat_category' => 'S', 'vat_rate' => '15.00']]);
        $original = ['schema_version' => 6, 'currency' => 'SAR', 'pricing_plan' => $pricing,
            'document_adjustments' => $pricing['document_adjustments'],
            'totals' => ['line_total' => '115.00', 'vat_total' => '16.35', 'grand_total' => '125.35',
                'order_discount' => '0.00', 'coupon_discount' => '0.00',
                'shipping_cost' => '10.35', 'service_charge' => '0.00'],
            'lines' => [array_replace($pricing['original_lines'][0], ['name' => 'Synthetic item',
                'unit_price' => '100.000000', 'unit_code' => 'PCE', 'identifiers' => [],
                'salepro_discount' => '0.00'])]];
        $calculator = new ZatcaFractionalCategorizedChargeReturnPlan;
        $request = [['source_line_id' => '1', 'quantity' => '0.5']];
        $first = $calculator->calculate($original, $request, ['shipping_cost' => '5.18']);
        $history = (new ZatcaFractionalCategorizedChargeCreditLedger)->history($original, [$first]);
        $credit = $second ? $calculator->calculate($original, $request, ['shipping_cost' => '5.17'],
            $history['items'], $history['charges']) : $first;
        $returnedId = $second ? 3 : 2;
        $returnLine = array_replace($credit['lines'][0], ['original_source_line_id' => '1',
            'source_line_id' => (string) $returnedId, 'name' => 'Synthetic item',
            'unit_code' => 'PCE', 'identifiers' => [], 'salepro_discount' => '0.00']);
        $snapshot = ['schema_version' => 9, 'currency' => 'SAR',
            'original_pricing_snapshot' => $original,
            'document_adjustments' => $credit['document_adjustments'],
            'return_pricing' => ['version' => 6, 'plan' => $credit,
                'line_links' => [['product_sale_id' => '1', 'product_return_id' => $returnedId]]],
            'totals' => $credit['totals'], 'lines' => [$returnLine]];
        return [$snapshot, $credit];
    }
}

class FractionalChargedCreditUnitBuilder extends InvoiceBuilder
{
    public static function creditNoteWithoutLaravel(): self
    {
        $builder = new self([], ['currency' => 'SAR']);
        $builder->isSimplified = false;
        $builder->isCreditNote = true;
        $builder->type = InvoiceType::CREDIT_NOTE;
        $builder->subType = InvoiceSubType::STANDARD;
        return $builder;
    }
}
