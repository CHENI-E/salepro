<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use Corecave\Zatca\Invoice\InvoiceBuilder;
use Modules\ZatcaIntegrationKsa\Services\{SaleProUblGenerator, SaleProXmlValidator};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ZatcaXmlTaxCoverageTest extends TestCase
{
    private function document(): \DOMDocument
    {
        $invoice = (new InvoiceBuilder([], ['currency' => 'SAR']))
            ->setUuid('c5ce3b28-8517-4297-9e41-aeae7379eb44')->setInvoiceNumber('SYNTHETIC-TAX-COVERAGE')
            ->setIssueDate('2026-09-24 10:00:00')->setCurrency('SAR')->setIcv(1)
            ->setPreviousInvoiceHash(base64_encode(hash('sha256', '0', true)))
            ->setSeller(['name' => 'Synthetic only', 'vat_number' => '300000000000003', 'registration_number' => '1010010000',
                'address' => ['street' => 'Test', 'building' => '1234', 'district' => 'Test', 'city' => 'Riyadh', 'postal_code' => '12214', 'country' => 'SA']])
            ->setBuyer(['name' => 'Synthetic buyer', 'vat_number' => '300000000000003', 'registration_number' => '1010010000',
                'address' => ['street' => 'Test', 'building' => '1234', 'district' => 'Test', 'city' => 'Riyadh', 'postal_code' => '12214', 'country' => 'SA']])
            ->addLineItem(['name' => 'Synthetic rate A', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 15])
            ->addLineItem(['name' => 'Synthetic rate B', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 5])->build();
        $doc = new \DOMDocument;
        $doc->loadXML((new SaleProUblGenerator)->generate($invoice), LIBXML_NONET);
        return $doc;
    }

    private function xpath(\DOMDocument $doc): \DOMXPath
    {
        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $xpath->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        return $xpath;
    }

    public function test_missing_rate_breakdown_is_rejected_even_if_declared_header_totals_balance(): void
    {
        $doc = $this->document();
        self::assertTrue((new SaleProXmlValidator)->validate($doc->saveXML()));
        $xpath = $this->xpath($doc);
        $group = $xpath->query('/*/cac:TaxTotal/cac:TaxSubtotal[cac:TaxCategory/cbc:Percent="5.00"]')->item(0);
        $group->parentNode->removeChild($group);
        foreach ($xpath->query('/*/cac:TaxTotal/cbc:TaxAmount') as $node) { $node->nodeValue = '15.00'; }
        foreach ($xpath->query('/*/cac:LegalMonetaryTotal/cbc:TaxInclusiveAmount | /*/cac:LegalMonetaryTotal/cbc:PayableAmount') as $node) { $node->nodeValue = '215.00'; }
        self::assertNotEmpty((new SaleProXmlValidator)->getErrors($doc->saveXML()), 'A line VAT group vanished from a superficially balanced header.');
    }

    #[DataProvider('corruptions')]
    public function test_tax_structure_and_line_amount_corruption_is_rejected(string $path, string $action, ?string $value = null): void
    {
        $doc = $this->document();
        $node = $this->xpath($doc)->query($path)->item(0);
        self::assertNotNull($node);
        if ($action === 'duplicate') { $node->parentNode->appendChild($node->cloneNode(true)); }
        elseif ($action === 'remove') { $node->parentNode->removeChild($node); }
        else { $node->nodeValue = $value; }
        self::assertNotEmpty((new SaleProXmlValidator)->getErrors($doc->saveXML()), $path.' '.$action.' was accepted.');
    }

    public static function corruptions(): iterable
    {
        yield 'duplicate line classification' => ['/*/cac:InvoiceLine[1]/cac:Item/cac:ClassifiedTaxCategory', 'duplicate'];
        yield 'duplicate line VAT rate' => ['/*/cac:InvoiceLine[1]/cac:Item/cac:ClassifiedTaxCategory/cbc:Percent', 'duplicate'];
        yield 'missing tax scheme' => ['/*/cac:InvoiceLine[1]/cac:Item/cac:ClassifiedTaxCategory/cac:TaxScheme', 'remove'];
        yield 'unknown breakdown category' => ['/*/cac:TaxTotal/cac:TaxSubtotal[1]/cac:TaxCategory/cbc:ID', 'replace', 'UNKNOWN'];
        yield 'duplicate breakdown category' => ['/*/cac:TaxTotal/cac:TaxSubtotal[1]/cac:TaxCategory', 'duplicate'];
        yield 'duplicate breakdown rate' => ['/*/cac:TaxTotal/cac:TaxSubtotal[1]/cac:TaxCategory/cbc:Percent', 'duplicate'];
        yield 'line VAT corruption' => ['/*/cac:InvoiceLine[1]/cac:TaxTotal/cbc:TaxAmount', 'replace', '14.00'];
        yield 'line gross corruption' => ['/*/cac:InvoiceLine[1]/cac:TaxTotal/cbc:RoundingAmount', 'replace', '114.00'];
    }

    #[DataProvider('nonstandardCategories')]
    public function test_zero_rate_categories_stay_distinct_and_reconcile_with_their_lines(string $category, string $code): void
    {
        $doc = $this->document();
        $xpath = $this->xpath($doc);
        foreach (['/*/cac:InvoiceLine[2]/cac:Item/cac:ClassifiedTaxCategory', '/*/cac:TaxTotal/cac:TaxSubtotal[2]/cac:TaxCategory'] as $path) {
            $node = $xpath->query($path)->item(0);
            $xpath->query('cbc:ID', $node)->item(0)->nodeValue = $category;
            $xpath->query('cbc:Percent', $node)->item(0)->nodeValue = '0.00';
        }
        $node = $xpath->query('/*/cac:TaxTotal/cac:TaxSubtotal[2]/cac:TaxCategory')->item(0);
        $scheme = $xpath->query('cac:TaxScheme', $node)->item(0);
        foreach (['TaxExemptionReasonCode' => $code, 'TaxExemptionReason' => 'Synthetic test explanation'] as $tag => $value) {
            $reason = $doc->createElementNS('urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2', 'cbc:'.$tag, $value);
            $node->insertBefore($reason, $scheme);
        }
        foreach ($xpath->query('/*/cac:TaxTotal/cbc:TaxAmount') as $tax) { $tax->nodeValue = '15.00'; }
        foreach ($xpath->query('/*/cac:TaxTotal/cac:TaxSubtotal[2]/cbc:TaxAmount | /*/cac:InvoiceLine[2]/cac:TaxTotal/cbc:TaxAmount') as $tax) { $tax->nodeValue = '0.00'; }
        $xpath->query('/*/cac:InvoiceLine[2]/cac:TaxTotal/cbc:RoundingAmount')->item(0)->nodeValue = '100.00';
        foreach ($xpath->query('/*/cac:LegalMonetaryTotal/cbc:TaxInclusiveAmount | /*/cac:LegalMonetaryTotal/cbc:PayableAmount') as $total) { $total->nodeValue = '215.00'; }
        self::assertTrue((new SaleProXmlValidator)->validate($doc->saveXML()));
        $base = $xpath->query('/*/cac:TaxTotal/cac:TaxSubtotal[2]/cbc:TaxableAmount')->item(0);
        $base->nodeValue = '99.00';
        self::assertNotEmpty((new SaleProXmlValidator)->getErrors($doc->saveXML()));
        $base->nodeValue = '100.00';
        $xpath->query('cbc:TaxExemptionReasonCode', $node)->item(0)->nodeValue = 'VATEX-SA-FAKE';
        self::assertNotEmpty((new SaleProXmlValidator)->getErrors($doc->saveXML()));
    }

    public static function nonstandardCategories(): iterable
    {
        yield 'zero rated' => ['Z', 'VATEX-SA-32'];
        yield 'exempt' => ['E', 'VATEX-SA-29'];
        yield 'outside scope' => ['O', 'VATEX-SA-OOS'];
    }
}
