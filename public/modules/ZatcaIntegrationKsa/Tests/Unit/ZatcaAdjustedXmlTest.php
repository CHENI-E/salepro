<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use Corecave\Zatca\Enums\InvoiceSubType;
use Corecave\Zatca\Invoice\InvoiceBuilder;
use Corecave\Zatca\Contracts\InvoiceInterface;
use Modules\ZatcaIntegrationKsa\Services\ZatcaAdjustedInvoice;
use Modules\ZatcaIntegrationKsa\Services\SaleProUblGenerator;
use Modules\ZatcaIntegrationKsa\Services\SaleProXmlValidator;
use PHPUnit\Framework\TestCase;

class ZatcaAdjustedXmlTest extends TestCase
{
    private function source(InvoiceSubType $subtype = InvoiceSubType::STANDARD): InvoiceInterface
    {
        return (new InvoiceBuilder([], ['currency' => 'SAR']))->setSubType($subtype)
            ->setUuid('c5ce3b28-8517-4297-9e41-aeae7379eb44')->setInvoiceNumber('UNIT-ONLY-ADJUSTMENTS')
            ->setIssueDate('2026-09-22 10:00:00')->setSupplyDate('2026-09-22')->setCurrency('SAR')
            ->setIcv(1)->setPreviousInvoiceHash(base64_encode(hash('sha256', '0', true)))
            ->setSeller(['name' => 'Unit Test Only', 'vat_number' => '300000000000003', 'registration_number' => '1010010000',
                'address' => ['street' => 'Test Street', 'building' => '1234', 'district' => 'Test', 'city' => 'Riyadh', 'postal_code' => '12214', 'country' => 'SA']])
            ->setBuyer(['name' => 'Unit Test Buyer', 'vat_number' => '300000000000003', 'registration_number' => '1010010000',
                'address' => ['street' => 'Test Street', 'building' => '1234', 'district' => 'Test', 'city' => 'Riyadh', 'postal_code' => '12214', 'country' => 'SA']])
            ->addLineItem(['name' => 'Test service', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 15])->build();
    }

    private function xml(array $adjustments): string
    {
        return (new SaleProUblGenerator)->generate(new ZatcaAdjustedInvoice($this->source(), $adjustments));
    }

    public function test_adjusted_xml_totals_and_invoice_values_agree(): void
    {
        $source = $this->source();
        $invoice = new ZatcaAdjustedInvoice($source, [
            ['kind' => 'allowance', 'reason' => 'Order discount', 'amount' => '10', 'vat_rate' => '15'],
            ['kind' => 'allowance', 'reason' => 'Coupon', 'amount' => '5', 'vat_rate' => '15'],
            ['kind' => 'charge', 'reason' => 'Shipping & handling', 'amount' => '20', 'vat_rate' => '15'],
        ]);
        $xml = (new SaleProUblGenerator)->generate($invoice);
        self::assertTrue((new SaleProXmlValidator)->validate($xml));
        self::assertSame(15.75, $invoice->getTotalVat());
        self::assertSame(120.75, $invoice->getTotalWithVat());
        self::assertSame(115.0, $source->getTotalWithVat());
        self::assertStringContainsString('Shipping &amp; handling', $xml);
        self::assertStringContainsString('<cbc:TaxExclusiveAmount currencyID="SAR">105.00</cbc:TaxExclusiveAmount>', $xml);
        self::assertStringContainsString('<cbc:AllowanceTotalAmount currencyID="SAR">15.00</cbc:AllowanceTotalAmount>', $xml);
        self::assertSame(3, substr_count($xml, '<cac:AllowanceCharge>'));
        self::assertLessThan(strpos($xml, '<cac:TaxTotal>'), strpos($xml, '<cac:AllowanceCharge>'));
    }

    public function test_charge_only_invoice_is_not_skipped_by_package_discount_hook(): void
    {
        $xml = $this->xml([['kind' => 'charge', 'reason' => 'Service charge', 'amount' => '10', 'vat_rate' => '15']]);
        self::assertTrue((new SaleProXmlValidator)->validate($xml));
        self::assertSame(1, substr_count($xml, '<cac:AllowanceCharge>'));
        self::assertStringContainsString('<cbc:ChargeIndicator>true</cbc:ChargeIndicator>', $xml);
        self::assertStringContainsString('<cbc:PayableAmount currencyID="SAR">126.50</cbc:PayableAmount>', $xml);
    }

    public function test_unadjusted_invoice_still_passes_stronger_totals_validation(): void
    {
        self::assertTrue((new SaleProXmlValidator)->validate((new SaleProUblGenerator)->generate($this->source())));
    }

    public function test_restored_gross_discount_plan_drives_matching_xml_and_qr_amount_getters(): void
    {
        $calculator = new \Modules\ZatcaIntegrationKsa\Services\ZatcaGrossDiscountPlan;
        $plan = $calculator->calculate([['source_line_id' => '7', 'quantity' => '1',
            'taxable_amount' => '100', 'vat_amount' => '15', 'vat_rate' => '15', 'line_total' => '115']], ['order_discount' => '11.50']);
        $restored = $calculator->restore(json_decode(json_encode($plan, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));
        $invoice = new ZatcaAdjustedInvoice($this->source(), $restored['document_adjustments']);
        $xml = (new SaleProUblGenerator)->generate($invoice);
        self::assertTrue((new SaleProXmlValidator)->validate($xml));
        self::assertSame($plan['totals'], $invoice->amounts());
        self::assertSame(103.5, $invoice->getTotalWithVat());
        self::assertSame(13.5, $invoice->getTotalVat());
        self::assertStringContainsString('<cbc:AllowanceTotalAmount currencyID="SAR">10.00</cbc:AllowanceTotalAmount>', $xml);
        self::assertStringContainsString('<cbc:PayableAmount currencyID="SAR">103.50</cbc:PayableAmount>', $xml);
    }

    public function test_six_decimal_price_and_quantity_are_preserved_before_signing(): void
    {
        foreach ([[3, 33.333333, '3', '33.333333'], [0.000001, 100000000, '0.000001', '100000000.00']] as [$qty, $price, $xmlQty, $xmlPrice]) {
            $invoice = $this->source();
            $line = $invoice->getLineItems()[0];
            foreach (['quantity' => $qty, 'unitPrice' => $price] as $property => $value) {
                (new \ReflectionProperty($line, $property))->setValue($line, $value);
            }
            $xml = (new SaleProUblGenerator)->generate($invoice);
            self::assertStringContainsString('<cbc:InvoicedQuantity unitCode="PCE">'.$xmlQty.'</cbc:InvoicedQuantity>', $xml);
            self::assertStringContainsString('<cbc:PriceAmount currencyID="SAR">'.$xmlPrice.'</cbc:PriceAmount>', $xml);
            self::assertTrue((new SaleProXmlValidator)->validate($xml));
            $bad = str_replace('<cbc:PriceAmount currencyID="SAR">'.$xmlPrice.'</cbc:PriceAmount>',
                '<cbc:PriceAmount currencyID="SAR">0.00</cbc:PriceAmount>', $xml);
            self::assertNotEmpty((new SaleProXmlValidator)->getErrors($bad));
        }
    }

    public function test_zero_or_truncated_quantity_is_rejected_even_when_document_totals_match(): void
    {
        $xml = (new SaleProUblGenerator)->generate($this->source());
        $bad = str_replace('<cbc:InvoicedQuantity unitCode="PCE">1</cbc:InvoicedQuantity>',
            '<cbc:InvoicedQuantity unitCode="PCE">0</cbc:InvoicedQuantity>', $xml);
        self::assertNotEmpty((new SaleProXmlValidator)->getErrors($bad));
    }

    public function test_corrupt_totals_are_rejected_for_each_monetary_relationship(): void
    {
        $xml = $this->xml([['kind' => 'allowance', 'reason' => 'Discount', 'amount' => '10', 'vat_rate' => '15']]);
        foreach (['LineExtensionAmount', 'AllowanceTotalAmount', 'ChargeTotalAmount', 'TaxExclusiveAmount', 'TaxInclusiveAmount', 'PayableAmount'] as $tag) {
            $bad = preg_replace('/(<cbc:'.$tag.' currencyID="SAR">)[^<]+/', '${1}999.00', $xml, 1);
            self::assertNotEmpty((new SaleProXmlValidator)->getErrors($bad), $tag.' corruption was accepted');
        }
        $bad = str_replace('<cbc:TaxAmount currencyID="SAR">13.50</cbc:TaxAmount>', '<cbc:TaxAmount currencyID="SAR">12.00</cbc:TaxAmount>', $xml);
        self::assertNotEmpty((new SaleProXmlValidator)->getErrors($bad));
        $bad = str_replace('<cbc:TaxableAmount currencyID="SAR">90.00</cbc:TaxableAmount>', '<cbc:TaxableAmount currencyID="SAR">100.00</cbc:TaxableAmount>', $xml);
        self::assertNotEmpty((new SaleProXmlValidator)->getErrors($bad));
    }

    public function test_doctype_is_rejected_without_changing_libxml_error_mode(): void
    {
        $previous = libxml_use_internal_errors(true);
        try {
            self::assertNotEmpty((new SaleProXmlValidator)->getErrors('<!DOCTYPE Invoice [<!ENTITY x SYSTEM "file:///not-read">]><Invoice>&x;</Invoice>'));
            self::assertTrue(libxml_use_internal_errors());
        } finally {
            libxml_use_internal_errors($previous);
        }
    }

    public function test_adjusted_simplified_xml_signature_and_qr_share_the_same_amounts(): void
    {
        $invoice = new ZatcaAdjustedInvoice($this->source(InvoiceSubType::SIMPLIFIED), [
            ['kind' => 'allowance', 'reason' => 'Discount', 'amount' => '10', 'vat_rate' => '15'],
        ]);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp256k1']);
        self::assertNotFalse($key);
        $csr = openssl_csr_new(['commonName' => 'Local unit test only'], $key, ['digest_alg' => 'sha256']);
        $certificate = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
        self::assertTrue(openssl_pkey_export($key, $privateKey));
        self::assertTrue(openssl_x509_export($certificate, $certificatePem));
        $cert = new \Corecave\Zatca\Certificate\Certificate('production', $certificatePem, $privateKey, 'unit-test-only');
        $generator = new SaleProUblGenerator;
        $signer = new \Corecave\Zatca\Xml\XmlSigner;
        $xml = $generator->generate($invoice);
        $hash = $signer->generateInvoiceHash($xml);
        $invoice->setHash($hash);
        $signed = $signer->sign($xml, $privateKey, $certificatePem);
        $qr = new \Corecave\Zatca\Qr\QrGenerator;
        $encoded = $qr->generate($invoice, $signer->getSignatureValue($signed), $cert->getPublicKeyRaw(), $cert->getCertificateSignature());
        $decoded = $qr->decode($encoded);
        self::assertSame('103.50', $decoded[4]);
        self::assertSame('13.50', $decoded[5]);
        self::assertSame($hash, $decoded[6]);
        $withQr = $generator->addQrCode($signed, $encoded);
        self::assertSame($hash, $signer->generateInvoiceHash($withQr));
        self::assertTrue($signer->verify($withQr, openssl_pkey_get_details($key)['key']));
        self::assertTrue((new SaleProXmlValidator)->validate($withQr));
    }
}
