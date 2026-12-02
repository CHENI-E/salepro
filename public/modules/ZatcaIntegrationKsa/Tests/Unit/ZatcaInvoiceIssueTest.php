<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use App\Services\ZatcaInvoicePresentation;
use Modules\ZatcaIntegrationKsa\Entities\ZatcaDocument;
use Modules\ZatcaIntegrationKsa\Services\ZatcaModeService;
use Modules\ZatcaIntegrationKsa\Services\ZatcaQrResolver;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ZatcaInvoiceIssueTest extends TestCase
{
    public function test_standard_requires_clearance_xml_and_qr(): void
    {
        $resolver = new ZatcaQrResolver(new ZatcaModeService);
        foreach (['pending', 'signed', 'submitting', 'retryable_failure', 'rejected', 'reported'] as $status) {
            try {
                $resolver->qrForDocument($this->document('standard', $status));
                self::fail('Uncleared standard invoice was printable: '.$status);
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('not ready', $exception->getMessage());
            }
        }
        self::assertSame('qr', $resolver->qrForDocument($this->document('standard', 'cleared')));
        self::assertSame('qr', $resolver->qrForDocument($this->document('standard', 'accepted_with_warnings')));
        foreach (['cleared_xml', 'qr_code'] as $field) {
            $document = $this->document('standard', 'cleared');
            $document->$field = null;
            try {
                $resolver->qrForDocument($document);
                self::fail('Missing '.$field.' was printable');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('not ready', $exception->getMessage());
            }
        }
    }

    public function test_signed_simplified_can_print_during_retry_but_rejected_cannot(): void
    {
        $resolver = new ZatcaQrResolver(new ZatcaModeService);
        self::assertSame('qr', $resolver->qrForDocument($this->document('simplified', 'retryable_failure')));
        $this->expectException(RuntimeException::class);
        $resolver->qrForDocument($this->document('simplified', 'rejected'));
    }

    public function test_stored_qr_must_match_the_signed_or_cleared_xml(): void
    {
        $resolver = new ZatcaQrResolver(new ZatcaModeService);
        foreach (['simplified' => 'signed_xml', 'standard' => 'cleared_xml'] as $subtype => $field) {
            $document = $this->document($subtype, $subtype === 'standard' ? 'cleared' : 'reported');
            $document->qr_code = 'different-qr';
            try {
                $resolver->qrForDocument($document);
                self::fail('A QR unrelated to the fiscal XML was printable.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('not ready', $exception->getMessage());
            }
            $document = $this->document($subtype, $subtype === 'standard' ? 'cleared' : 'reported');
            $document->$field = '<Invoice/>';
            try {
                $resolver->qrForDocument($document);
                self::fail('XML without the stored QR was printable.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('not ready', $exception->getMessage());
            }
        }
    }

    public function test_header_uses_frozen_xml_identity_and_marks_test_environments(): void
    {
        $xml = '<Invoice xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2" xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2"><cac:AccountingSupplierParty><cac:Party><cac:PartyIdentification><cbc:ID>7012345678</cbc:ID></cac:PartyIdentification><cac:PostalAddress><cbc:StreetName>Test Street</cbc:StreetName><cbc:BuildingNumber>1234</cbc:BuildingNumber><cbc:PlotIdentification>5678</cbc:PlotIdentification><cbc:CitySubdivisionName>District</cbc:CitySubdivisionName><cbc:CityName>Riyadh</cbc:CityName><cbc:PostalZone>12214</cbc:PostalZone><cac:Country><cbc:IdentificationCode>SA</cbc:IdentificationCode></cac:Country></cac:PostalAddress><cac:PartyTaxScheme><cbc:CompanyID>300000000000003</cbc:CompanyID></cac:PartyTaxScheme><cac:PartyLegalEntity><cbc:RegistrationName>Frozen &amp; Seller</cbc:RegistrationName></cac:PartyLegalEntity></cac:Party></cac:AccountingSupplierParty></Invoice>';
        $parser = new ZatcaInvoicePresentation;
        $result = $parser->fromXml($xml, 'simulation');
        self::assertSame('Frozen & Seller', $result['seller_name']);
        self::assertSame('300000000000003', $result['seller_vat']);
        self::assertSame('Test Street, 1234, 5678, District, Riyadh, 12214, SA', $result['seller_address']);
        self::assertTrue($result['is_test']);
        self::assertFalse($parser->fromXml($xml, 'production')['is_test']);
        self::assertNull($result['buyer']);
        $withBuyer = str_replace('</Invoice>', '<cac:AccountingCustomerParty><cac:Party><cac:PartyIdentification><cbc:ID>1010010000</cbc:ID></cac:PartyIdentification><cac:PostalAddress><cbc:StreetName>Frozen Buyer Street</cbc:StreetName><cbc:BuildingNumber>9876</cbc:BuildingNumber><cbc:PostalZone>12214</cbc:PostalZone></cac:PostalAddress><cac:PartyTaxScheme><cbc:CompanyID>300000000000003</cbc:CompanyID></cac:PartyTaxScheme><cac:PartyLegalEntity><cbc:RegistrationName>Frozen Buyer</cbc:RegistrationName></cac:PartyLegalEntity></cac:Party></cac:AccountingCustomerParty></Invoice>', $xml);
        self::assertSame([
            'name' => 'Frozen Buyer', 'vat' => '300000000000003',
            'registration' => '1010010000', 'address' => 'Frozen Buyer Street, 9876, 12214',
        ], $parser->fromXml($withBuyer, 'simulation')['buyer']);
    }

    public function test_all_invoice_layouts_use_the_fiscal_buyer_partial(): void
    {
        foreach (['a4', 'a4_bilingual', '58mm', '80mm', '80mm_bilingual'] as $layout) {
            $view = file_get_contents(dirname(__DIR__, 4).'/resources/views/backend/setting/invoice_setting/'.$layout.'.blade.php');
            self::assertStringContainsString("@include('backend.setting.invoice_setting.zatca_buyer')", $view);
        }
    }

    public function test_untrusted_xml_cannot_expand_external_entities(): void
    {
        $this->expectException(RuntimeException::class);
        (new ZatcaInvoicePresentation)->fromXml('<!DOCTYPE Invoice [<!ENTITY x SYSTEM "file:///secret">]><Invoice>&x;</Invoice>', 'simulation');
    }

    private function document(string $subtype, string $status): ZatcaDocument
    {
        $document = new ZatcaDocument;
        $xml = '<Invoice xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2" xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2"><cac:AdditionalDocumentReference><cbc:ID>QR</cbc:ID><cac:Attachment><cbc:EmbeddedDocumentBinaryObject>qr</cbc:EmbeddedDocumentBinaryObject></cac:Attachment></cac:AdditionalDocumentReference></Invoice>';
        $document->setRawAttributes(['invoice_subtype' => $subtype, 'status' => $status,
            'signed_xml' => $xml, 'cleared_xml' => $xml, 'qr_code' => 'qr']);

        return $document;
    }
}
