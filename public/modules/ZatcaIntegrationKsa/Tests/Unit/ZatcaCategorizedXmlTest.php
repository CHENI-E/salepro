<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use Corecave\Zatca\Contracts\InvoiceInterface;
use Corecave\Zatca\Enums\InvoiceSubType;
use Corecave\Zatca\Invoice\InvoiceBuilder;
use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Services\{SaleProUblGenerator, SaleProXmlValidator, ZatcaCategorizedChargePricingPlan, ZatcaCategorizedInvoice, ZatcaCategorizedPricingPlan, ZatcaCategorizedReturnPlan, ZatcaFiscalPrintAmounts, ZatcaSnapshotPricing, ZatcaTaxCategory};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ZatcaCategorizedXmlTest extends TestCase
{
    private function line(string $id, string $category, ?string $code = null): array
    {
        return ['source_line_id' => $id, 'quantity' => '1', 'taxable_amount' => '100',
            'vat_amount' => $category === 'S' ? '15' : '0', 'line_total' => $category === 'S' ? '115' : '100',
            'tax' => ['category' => $category, 'rate' => $category === 'S' ? '15' : '0', 'reason_code' => $code,
                'reason_text' => $code ? 'Synthetic <reason> & explanation / اختبار '.$code : null]];
    }

    private function source(array $lines, InvoiceSubType $subtype = InvoiceSubType::STANDARD): InvoiceInterface
    {
        $builder = (new InvoiceBuilder([], ['currency' => 'SAR']))->setSubType($subtype)
            ->setUuid('c5ce3b28-8517-4297-9e41-aeae7379eb44')->setInvoiceNumber('UNIT-ONLY-CATEGORIES')
            ->setIssueDate('2026-09-24 10:00:00')->setSupplyDate('2026-09-24')->setCurrency('SAR')
            ->setIcv(1)->setPreviousInvoiceHash(base64_encode(hash('sha256', '0', true)))
            ->setSeller(['name' => 'Unit Test Only', 'vat_number' => '300000000000003', 'registration_number' => '1010010000',
                'address' => ['street' => 'Test Street', 'building' => '1234', 'district' => 'Test', 'city' => 'Riyadh', 'postal_code' => '12214', 'country' => 'SA']])
            ->setBuyer(['name' => 'Unit Test Buyer', 'vat_number' => '300000000000003', 'registration_number' => '1010010000',
                'address' => ['street' => 'Test Street', 'building' => '1234', 'district' => 'Test', 'city' => 'Riyadh', 'postal_code' => '12214', 'country' => 'SA']]);
        foreach ($lines as $line) {
            $builder->addLineItem(['id' => (int) $line['source_line_id'], 'name' => 'Synthetic item '.$line['source_line_id'],
                'quantity' => $line['quantity'], 'unit_price' => (new ZatcaCategorizedPricingPlan)->unitPrice($line['taxable_amount'], $line['quantity']),
                'vat_category' => $line['tax']['category'], 'vat_rate' => $line['tax']['rate']]);
        }
        return $builder->build();
    }

    public function test_mixed_discount_xml_uses_frozen_categories_reasons_and_amounts(): void
    {
        $plan = (new ZatcaCategorizedPricingPlan)->calculate([
            $this->line('1', 'S'), $this->line('2', 'Z', 'VATEX-SA-34-1'), $this->line('3', 'E', 'VATEX-SA-29'),
        ], ['order_discount' => '31.50', 'coupon_discount' => '28.35']);
        foreach ([InvoiceSubType::STANDARD, InvoiceSubType::SIMPLIFIED] as $subtype) {
            $source = $this->source($plan['original_lines'], $subtype);
            $invoice = new ZatcaCategorizedInvoice($source, $plan);
            $generator = new SaleProUblGenerator;
            $xml = $subtype === InvoiceSubType::STANDARD ? $generator->generateForClearance($invoice) : $generator->generate($invoice);
            self::assertTrue((new SaleProXmlValidator)->validate($xml));
            self::assertSame(255.15, $invoice->getTotalWithVat());
            self::assertSame(12.15, $invoice->getTotalVat());
            self::assertSame(315.0, $source->getTotalWithVat());
            self::assertSame($plan['totals'], $invoice->amounts());
            self::assertSame($plan, $invoice->toArray()['categorized_pricing']);
            self::assertSame(6, substr_count($xml, '<cac:AllowanceCharge>'));
            self::assertStringContainsString('Synthetic &lt;reason&gt; &amp; explanation / اختبار VATEX-SA-34-1', $xml);
            self::assertStringContainsString('<cbc:PayableAmount currencyID="SAR">255.15</cbc:PayableAmount>', $xml);
            $dom = new \DOMDocument;
            $dom->loadXML($xml, LIBXML_NONET);
            $xp = new \DOMXPath($dom);
            $xp->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
            $xp->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
            foreach (['S', 'Z', 'E'] as $category) {
                self::assertSame(2, $xp->query("/*/cac:AllowanceCharge[cac:TaxCategory/cbc:ID='$category']")->length);
            }
        }
    }

    public function test_mixed_discount_and_standard_charge_xml_keeps_frozen_category_totals(): void
    {
        $plan = (new ZatcaCategorizedChargePricingPlan)->calculate([
            $this->line('1', 'S'), $this->line('2', 'E', 'VATEX-SA-29'),
        ], ['order_discount' => '21.50', 'coupon_discount' => '20.50'], [
            'shipping_cost' => ['gross_amount' => '11.50', 'vat_category' => 'S', 'vat_rate' => '15.00'],
        ]);
        $snapshot = ['schema_version' => 6, 'currency' => 'SAR', 'pricing_plan' => $plan,
            'document_adjustments' => $plan['document_adjustments'],
            'totals' => ['line_total' => '215.00', 'vat_total' => '13.50', 'grand_total' => '184.50',
                'order_discount' => '21.50', 'coupon_discount' => '20.50',
                'shipping_cost' => '11.50', 'service_charge' => '0.00'],
            'lines' => array_map(static fn (array $line): array => $line + [
                'name' => 'Synthetic item '.$line['source_line_id'], 'unit_price' => '100.00',
                'unit_code' => 'PCE', 'identifiers' => [], 'salepro_discount' => '0.00',
            ], $plan['original_lines'])];
        self::assertSame($plan, (new ZatcaSnapshotPricing)->validate($snapshot, 'invoice'));
        foreach ([InvoiceSubType::STANDARD, InvoiceSubType::SIMPLIFIED] as $subtype) {
            $invoice = new ZatcaCategorizedInvoice($this->source($plan['original_lines'], $subtype), $plan);
            $generator = new SaleProUblGenerator;
            $xml = $subtype === InvoiceSubType::STANDARD ? $generator->generateForClearance($invoice) : $generator->generate($invoice);
            self::assertTrue((new SaleProXmlValidator)->validate($xml));
            self::assertSame($plan['totals'], $invoice->amounts());
            self::assertSame(184.5, $invoice->getTotalWithVat());
            self::assertSame(13.5, $invoice->getTotalVat());
            self::assertSame(5, substr_count($xml, '<cac:AllowanceCharge>'));
            self::assertStringContainsString('<cbc:ChargeTotalAmount currencyID="SAR">10.00</cbc:ChargeTotalAmount>', $xml);
            self::assertStringContainsString('<cbc:PayableAmount currencyID="SAR">184.50</cbc:PayableAmount>', $xml);
            self::assertStringContainsString('VATEX-SA-29', $xml);
            $amounts = (new ZatcaFiscalPrintAmounts)->fromSnapshot($snapshot, $xml, 'invoice');
            self::assertSame('184.50', $amounts['tax_inclusive_amount']);
            self::assertSame('13.50', $amounts['vat_total']);
        }
    }

    #[DataProvider('reasons')]
    public function test_each_reason_is_either_serialized_or_blocked_for_missing_buyer_context(string $category, string $code): void
    {
        $plan = (new ZatcaCategorizedPricingPlan)->calculate([$this->line('1', $category, $code)], ['order_discount' => '10']);
        if (in_array($code, ['VATEX-SA-EDU', 'VATEX-SA-HEA', 'VATEX-SA-32', 'VATEX-SA-33'], true)) {
            $this->expectException(InvalidArgumentException::class);
            new ZatcaCategorizedInvoice($this->source($plan['original_lines']), $plan);
            return;
        }
        $invoice = new ZatcaCategorizedInvoice($this->source($plan['original_lines']), $plan);
        $xml = (new SaleProUblGenerator)->generate($invoice);
        self::assertTrue((new SaleProXmlValidator)->validate($xml));
        self::assertStringContainsString('<cbc:TaxExemptionReasonCode>'.$code.'</cbc:TaxExemptionReasonCode>', $xml);
        self::assertStringContainsString('Synthetic &lt;reason&gt; &amp; explanation / اختبار '.$code, $xml);
        self::assertSame(90.0, $invoice->getTotalWithVat());
        self::assertSame(0.0, $invoice->getTotalVat());
    }

    public static function reasons(): iterable
    {
        foreach (ZatcaTaxCategory::REASONS as $code => $reason) { yield $code => [$reason['category'], $code]; }
    }

    public function test_credit_amount_lines_preserve_original_classification_without_second_discount(): void
    {
        $pricing = new ZatcaCategorizedPricingPlan;
        $original = $pricing->calculate([$this->line('1', 'S'), $this->line('2', 'Z', 'VATEX-SA-34-2')], ['order_discount' => '21.50']);
        $credit = (new ZatcaCategorizedReturnPlan)->calculate($original,
            [['source_line_id' => '1', 'quantity' => '0.4'], ['source_line_id' => '2', 'quantity' => '0.4']]);
        // Only the credit monetary adapter is exercised here; persisted credit
        // identity/reference construction remains the engine integration task.
        $plan = $pricing->calculate($credit['lines'], []);
        $invoice = new ZatcaCategorizedInvoice($this->source($plan['original_lines']), $plan);
        $xml = (new SaleProUblGenerator)->generate($invoice);
        self::assertTrue((new SaleProXmlValidator)->validate($xml));
        self::assertSame(77.4, $invoice->getTotalWithVat());
        self::assertSame(5.4, $invoice->getTotalVat());
        self::assertSame(0, substr_count($xml, '<cac:AllowanceCharge>'));
        self::assertStringContainsString('VATEX-SA-34-2', $xml);
    }

    #[DataProvider('mismatches')]
    public function test_different_or_mutated_source_cannot_use_an_unrelated_plan(string $field): void
    {
        $plan = (new ZatcaCategorizedPricingPlan)->calculate([$this->line('1', 'Z', 'VATEX-SA-34-1')], []);
        $source = $this->source($plan['original_lines']);
        $invoice = new ZatcaCategorizedInvoice($source, $plan);
        $line = $invoice->getLineItems()[0];
        match ($field) {
            'identity' => (new \ReflectionProperty($line, 'id'))->setValue($line, 2),
            'quantity' => (new \ReflectionProperty($line, 'quantity'))->setValue($line, 2),
            'price' => (new \ReflectionProperty($line, 'unitPrice'))->setValue($line, 99),
            'category' => (new \ReflectionProperty($line, 'vatCategory'))->setValue($line, \Corecave\Zatca\Enums\VatCategory::EXEMPT),
            'rate' => (new \ReflectionProperty($line, 'vatRate'))->setValue($line, 15),
            'extra line' => $invoice->addLineItem(clone $line),
        };
        $this->expectException(InvalidArgumentException::class);
        (new SaleProUblGenerator)->generate($invoice);
    }

    public static function mismatches(): iterable
    {
        foreach (['identity', 'quantity', 'price', 'category', 'rate', 'extra line'] as $field) { yield $field => [$field]; }
    }

    public function test_original_source_is_cloned_and_signed_source_cannot_be_repriced(): void
    {
        $plan = (new ZatcaCategorizedPricingPlan)->calculate([$this->line('1', 'S')], ['order_discount' => '11.50']);
        $source = $this->source($plan['original_lines']);
        $invoice = new ZatcaCategorizedInvoice($source, $plan);
        (new \ReflectionProperty($source->getLineItems()[0], 'unitPrice'))->setValue($source->getLineItems()[0], 200);
        self::assertSame(103.5, $invoice->getTotalWithVat());
        $source->setHash('already-signed');
        $this->expectException(InvalidArgumentException::class);
        new ZatcaCategorizedInvoice($source, $plan);
    }

    public function test_multiple_reasons_in_one_category_are_not_silently_merged_in_xml(): void
    {
        $plan = (new ZatcaCategorizedPricingPlan)->calculate([
            $this->line('1', 'Z', 'VATEX-SA-34-1'), $this->line('2', 'Z', 'VATEX-SA-34-2'),
        ], []);
        self::assertCount(2, $plan['totals']['vat_breakdown']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Multiple reasons');
        new ZatcaCategorizedInvoice($this->source($plan['original_lines']), $plan);
    }

    public function test_legacy_adjustments_cannot_acquire_a_new_category_from_unrecognized_metadata(): void
    {
        $plan = (new ZatcaCategorizedPricingPlan)->calculate([$this->line('1', 'S')], []);
        $invoice = new \Modules\ZatcaIntegrationKsa\Services\ZatcaAdjustedInvoice($this->source($plan['original_lines']), [
            ['kind' => 'allowance', 'reason' => 'Legacy discount', 'amount' => '10', 'vat_rate' => '15', 'tax' => ['category' => 'E']],
        ]);
        $xml = (new SaleProUblGenerator)->generate($invoice);
        self::assertTrue((new SaleProXmlValidator)->validate($xml));
        self::assertStringNotContainsString('<cbc:ID>E</cbc:ID>', $xml);
        self::assertSame(103.5, $invoice->getTotalWithVat());
    }

    public function test_mixed_simplified_xml_signature_and_qr_agree_with_categorized_totals(): void
    {
        $plan = (new ZatcaCategorizedPricingPlan)->calculate([
            $this->line('1', 'S'), $this->line('2', 'Z', 'VATEX-SA-34-1'), $this->line('3', 'E', 'VATEX-SA-29'),
        ], ['order_discount' => '31.50', 'coupon_discount' => '28.35']);
        $invoice = new ZatcaCategorizedInvoice($this->source($plan['original_lines'], InvoiceSubType::SIMPLIFIED), $plan);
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
        self::assertSame('255.15', $decoded[4]);
        self::assertSame('12.15', $decoded[5]);
        self::assertSame($hash, $decoded[6]);
        $withQr = $generator->addQrCode($signed, $encoded);
        self::assertSame($hash, $signer->generateInvoiceHash($withQr));
        self::assertTrue($signer->verify($withQr, openssl_pkey_get_details($key)['key']));
        self::assertTrue((new SaleProXmlValidator)->validate($withQr));
    }
}
