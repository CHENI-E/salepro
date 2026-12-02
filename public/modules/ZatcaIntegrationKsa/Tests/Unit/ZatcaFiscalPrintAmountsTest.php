<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use Corecave\Zatca\Enums\InvoiceSubType;
use Corecave\Zatca\Enums\InvoiceType;
use Corecave\Zatca\Invoice\InvoiceBuilder;
use Modules\ZatcaIntegrationKsa\Services\{SaleProUblGenerator, ZatcaAdjustedInvoice, ZatcaFiscalPrintAmounts, ZatcaGrossDiscountPlan};
use PHPUnit\Framework\TestCase;

class ZatcaFiscalPrintAmountsTest extends TestCase
{
    private function fixture(bool $planned = true, bool $credit = false, string $qty = '1', string $price = '100'): array
    {
        $line = ['source_line_id' => '7', 'name' => 'Test & item', 'quantity' => $qty, 'unit_price' => $price,
            'unit_code' => 'PCE', 'taxable_amount' => '100', 'vat_amount' => '15', 'vat_rate' => '15', 'line_total' => '115'];
        $builder = (new InvoiceBuilder([], ['currency' => 'SAR']))->setSubType(InvoiceSubType::SIMPLIFIED)
            ->setUuid('c5ce3b28-8517-4297-9e41-aeae7379eb44')->setInvoiceNumber('UNIT-PRINT-ONLY')
            ->setIssueDate('2026-09-23 10:00:00')->setSupplyDate('2026-09-23')->setCurrency('SAR')
            ->setIcv(1)->setPreviousInvoiceHash(base64_encode(hash('sha256', '0', true)))
            ->setSeller(['name' => 'Unit Test Only', 'vat_number' => '300000000000003', 'registration_number' => '1010010000',
                'address' => ['street' => 'Test Street', 'building' => '1234', 'district' => 'Test', 'city' => 'Riyadh', 'postal_code' => '12214', 'country' => 'SA']])
            ->setBuyer(['name' => 'Synthetic buyer', 'vat_number' => '310000000000003',
                'address' => ['street' => 'Buyer Street', 'building' => '4321', 'district' => 'Test', 'city' => 'Riyadh', 'postal_code' => '12214', 'country' => 'SA']])
            ->addLineItem($line);
        if ($credit) {
            // Avoid the static factory's container dependency in this pure unit fixture.
            (new \ReflectionProperty($builder, 'type'))->setValue($builder, InvoiceType::CREDIT_NOTE);
            $builder->setOriginalInvoice('UNIT-ORIGINAL')->setReason('Test return');
        }
        $invoice = $builder->build();
        $snapshot = ['schema_version' => 1, 'currency' => 'SAR', 'lines' => [$line],
            'totals' => ['line_total' => '115', 'grand_total' => '115', 'vat_total' => '15']];
        if ($planned) {
            $plan = (new ZatcaGrossDiscountPlan)->calculate([$line], ['order_discount' => '11.50', 'coupon_discount' => '5.75']);
            $snapshot['schema_version'] = 2;
            $snapshot['pricing_plan'] = $plan;
            $snapshot['document_adjustments'] = $plan['document_adjustments'];
            $snapshot['totals'] = ['line_total' => '115', 'grand_total' => '97.75', 'vat_total' => '12.75',
                'order_discount' => '11.50', 'coupon_discount' => '5.75'];
            $invoice = new ZatcaAdjustedInvoice($invoice, $plan['document_adjustments']);
        }
        return [$snapshot, (new SaleProUblGenerator)->generate($invoice)];
    }

    public function test_discount_and_coupon_summary_reconciles_without_deducting_gross_twice(): void
    {
        [$snapshot, $xml] = $this->fixture();
        $amounts = (new ZatcaFiscalPrintAmounts)->fromSnapshot($snapshot, $xml, 'invoice');
        foreach (['line_extension_amount' => '100.00', 'allowance_total' => '15.00', 'tax_exclusive_amount' => '85.00',
            'vat_total' => '12.75', 'tax_inclusive_amount' => '97.75', 'gross_discount_total' => '17.25'] as $key => $expected) {
            self::assertSame($expected, $amounts[$key]);
        }
        self::assertSame(['order_discount', 'coupon_discount'], array_column($amounts['adjustments'], 'source'));
    }

    public function test_legacy_invoice_and_credit_note_keep_existing_totals(): void
    {
        foreach ([false, true] as $credit) {
            [$snapshot, $xml] = $this->fixture(false, $credit);
            $amounts = (new ZatcaFiscalPrintAmounts)->fromSnapshot($snapshot, $xml, $credit ? 'credit_note' : 'invoice');
            self::assertSame('100.00', $amounts['tax_exclusive_amount']);
            self::assertSame('115.00', $amounts['tax_inclusive_amount']);
            self::assertSame([], $amounts['adjustments']);
        }
    }

    public function test_fractional_unit_price_is_not_rounded_to_two_decimals_on_print(): void
    {
        [$snapshot, $xml] = $this->fixture(true, false, '3', '33.333333');
        self::assertSame(['33.333333'], (new ZatcaFiscalPrintAmounts)->fromSnapshot($snapshot, $xml, 'invoice')['unit_prices']);
        [$snapshot, $xml] = $this->fixture();
        self::assertSame(['100.00'], (new ZatcaFiscalPrintAmounts)->fromSnapshot($snapshot, $xml, 'invoice')['unit_prices']);
    }

    public function test_different_but_individually_valid_xml_cannot_be_printed_from_snapshot(): void
    {
        [$snapshot] = $this->fixture();
        [, $xml] = $this->fixture(false);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('XML and snapshot amounts differ');
        (new ZatcaFiscalPrintAmounts)->fromSnapshot($snapshot, $xml, 'invoice');
    }

    public function test_different_line_description_and_discount_reason_are_blocked(): void
    {
        [$snapshot, $xml] = $this->fixture();
        foreach ([str_replace('Test &amp; item', 'Different item', $xml),
            str_replace('Order discount', 'Different discount', $xml)] as $changed) {
            self::assertNotSame($xml, $changed);
            try {
                (new ZatcaFiscalPrintAmounts)->fromSnapshot($snapshot, $changed, 'invoice');
                self::fail('Different XML content passed print validation.');
            } catch (\RuntimeException $exception) {
                self::assertStringContainsString('differ', $exception->getMessage());
            }
        }
    }

    public function test_unsafe_xml_is_rejected(): void
    {
        [$snapshot] = $this->fixture();
        $this->expectException(\Corecave\Zatca\Exceptions\ValidationException::class);
        (new ZatcaFiscalPrintAmounts)->fromSnapshot($snapshot, '<!DOCTYPE Invoice><Invoice/>', 'invoice');
    }

    public function test_invoice_cannot_be_printed_as_a_credit_note_with_identical_amounts(): void
    {
        [$snapshot, $xml] = $this->fixture(false);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('document types differ');
        (new ZatcaFiscalPrintAmounts)->fromSnapshot($snapshot, $xml, 'credit_note');
    }
}
