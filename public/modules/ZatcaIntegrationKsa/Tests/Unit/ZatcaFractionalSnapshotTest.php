<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use Corecave\Zatca\Enums\{InvoiceSubType, InvoiceType};
use Corecave\Zatca\Invoice\InvoiceBuilder;
use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Services\{SaleProUblGenerator, SaleProXmlValidator, ZatcaCategorizedInvoice, ZatcaCategorizedPricingPlan, ZatcaFiscalPrintAmounts, ZatcaFractionalCategorizedReturnPlan, ZatcaSnapshotPricing};
use PHPUnit\Framework\TestCase;

class ZatcaFractionalSnapshotTest extends TestCase
{
    private function snapshots(bool $second = false): array
    {
        $pricing = new ZatcaCategorizedPricingPlan;
        $originalPlan = $pricing->calculate([[
            'source_line_id' => '1', 'quantity' => '1', 'taxable_amount' => '100.00',
            'vat_amount' => '15.00', 'line_total' => '115.00', 'vat_rate' => '15.00',
            'tax' => ['category' => 'S', 'rate' => '15.00', 'reason_code' => null, 'reason_text' => null],
        ]], ['order_discount' => '11.50', 'coupon_discount' => '10.35']);
        $original = ['schema_version' => 4, 'currency' => 'SAR', 'pricing_plan' => $originalPlan,
            'document_adjustments' => $originalPlan['document_adjustments'],
            'totals' => ['line_total' => '115.00', 'grand_total' => '93.15', 'vat_total' => '12.15',
                'order_discount' => '11.50', 'coupon_discount' => '10.35',
                'shipping_cost' => '0.00', 'service_charge' => '0.00'],
            'lines' => [array_replace($originalPlan['original_lines'][0], [
                'name' => 'Synthetic item', 'unit_price' => '100.000000', 'unit_code' => 'PCE',
                'identifiers' => [], 'salepro_discount' => '0.00'])]];
        $calculator = new ZatcaFractionalCategorizedReturnPlan;
        $request = [['source_line_id' => '1', 'quantity' => '0.5']];
        $first = $calculator->calculate($originalPlan, $request);
        $evidence = $first['credit_evidence'][0];
        unset($evidence['source_line_id']);
        $credit = $second ? $calculator->calculate($originalPlan, $request, ['1' => [$evidence]]) : $first;
        $returnId = $second ? 3 : 2;
        $line = array_replace($credit['lines'][0], ['original_source_line_id' => '1',
            'source_line_id' => (string) $returnId, 'name' => 'Synthetic item', 'unit_code' => 'PCE',
            'identifiers' => [], 'salepro_discount' => '0.00']);
        $snapshot = ['schema_version' => 8, 'currency' => 'SAR',
            'original_pricing_snapshot' => $original, 'document_adjustments' => [],
            'return_pricing' => ['version' => 5, 'plan' => $credit,
                'line_links' => [['product_sale_id' => '1', 'product_return_id' => $returnId]]],
            'totals' => $credit['totals'], 'lines' => [$line]];
        return [$snapshot, $credit];
    }

    public function test_schema_eight_reconstructs_disclosed_fractional_credit_from_frozen_original(): void
    {
        [$snapshot, $credit] = $this->snapshots();
        $plan = (new ZatcaSnapshotPricing)->validate($snapshot, 'credit_note');
        self::assertSame('46.59', $plan['totals']['tax_inclusive_amount']);
        self::assertSame('6.08', $plan['totals']['vat_total']);
        self::assertSame($credit['totals']['vat_breakdown'], $plan['totals']['vat_breakdown']);
    }

    public function test_schema_eight_rejects_changed_return_line_or_consent_amount(): void
    {
        [$snapshot] = $this->snapshots();
        foreach (['vat_amount' => '6.07', 'line_total' => '46.58'] as $field => $value) {
            $changed = $snapshot;
            $changed['lines'][0][$field] = $value;
            try {
                (new ZatcaSnapshotPricing)->validate($changed, 'credit_note');
                self::fail('Changed credit line was accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        $snapshot['return_pricing']['plan']['rounding_adjustments'][0]['gross'] = '46.58';
        $this->expectException(InvalidArgumentException::class);
        (new ZatcaSnapshotPricing)->validate($snapshot, 'credit_note');
    }

    public function test_fractional_credit_cannot_masquerade_as_older_schema_or_charge_credit(): void
    {
        [$snapshot] = $this->snapshots();
        foreach ([
            ['schema_version' => 5],
            ['schema_version' => 7],
            ['document_adjustments' => [['kind' => 'charge']]],
        ] as $change) {
            $changed = array_replace($snapshot, $change);
            try {
                (new ZatcaSnapshotPricing)->validate($changed, 'credit_note');
                self::fail('Fractional credit used an unrelated schema or adjustment.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_schema_eight_credit_xml_and_print_preserve_reviewed_cent(): void
    {
        $identity = ['name' => 'Unit Test Only', 'vat_number' => '300000000000003',
            'registration_number' => '1010010000', 'address' => ['street' => 'Test Street',
                'building' => '1234', 'district' => 'Test', 'city' => 'Riyadh',
                'postal_code' => '12214', 'country' => 'SA']];
        foreach ([false, true] as $second) {
            [$snapshot] = $this->snapshots($second);
            $line = $snapshot['lines'][0];
            $plan = (new ZatcaSnapshotPricing)->validate($snapshot, 'credit_note');
            $builder = FractionalCreditUnitBuilder::creditNoteWithoutLaravel()
                ->setUuid('c5ce3b28-8517-4297-9e41-aeae7379eb44')
                ->setInvoiceNumber('UNIT-FRACTIONAL-CREDIT')
                ->setIssueDate('2026-09-25 10:00:00')->setSupplyDate('2026-09-25')
                ->setCurrency('SAR')->setIcv(2)
                ->setPreviousInvoiceHash(base64_encode(hash('sha256', '0', true)))
                ->setSeller($identity)->setBuyer($identity)
                ->setOriginalInvoice('UNIT-ORIGINAL')->setReason('Synthetic partial return');
            $builder->addLineItem(['id' => (int) $line['source_line_id'], 'name' => $line['name'],
                'quantity' => $line['quantity'], 'unit_price' => $line['unit_price'],
                'vat_category' => $line['tax']['category'], 'vat_rate' => $line['vat_rate'],
                'unit_code' => 'PCE']);
            $invoice = new ZatcaCategorizedInvoice($builder->build(), $plan);
            $xml = (new SaleProUblGenerator)->generateForClearance($invoice);
            $expected = $second ? '46.56' : '46.59';
            $expectedVat = $second ? '6.07' : '6.08';
            self::assertTrue((new SaleProXmlValidator)->validate($xml));
            self::assertStringContainsString('<cbc:PayableAmount currencyID="SAR">'.$expected.'</cbc:PayableAmount>', $xml);
            $print = (new ZatcaFiscalPrintAmounts)->fromSnapshot($snapshot, $xml, 'credit_note');
            self::assertSame($expected, $print['tax_inclusive_amount']);
            self::assertSame($expectedVat, $print['vat_total']);
        }
    }
}

/** Mirrors the package credit-note factory while injecting test config directly. */
class FractionalCreditUnitBuilder extends InvoiceBuilder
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
