<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use Corecave\Zatca\Invoice\InvoiceBuilder;
use Corecave\Zatca\Enums\InvoiceSubType;
use Modules\ZatcaIntegrationKsa\Services\SaleProUblGenerator as UblGenerator;
use Corecave\Zatca\Xml\XmlValidator;
use Corecave\Zatca\Xml\XmlSigner;
use Corecave\Zatca\Certificate\Certificate;
use Corecave\Zatca\Qr\QrGenerator;
use Modules\ZatcaIntegrationKsa\Services\CorecaveZatcaEngine;
use PHPUnit\Framework\TestCase;

class ZatcaPackageCompatibilityTest extends TestCase
{
    public function test_pinned_package_can_generate_valid_standard_ubl_without_its_service_provider(): void
    {
        $invoice = (new InvoiceBuilder([], ['currency' => 'SAR']))
            ->setSubType(InvoiceSubType::STANDARD)
            ->setUuid('9b7dbf07-a7eb-4e90-b135-72c5c8400f31')
            ->setInvoiceNumber('SP-TEST-001')
            ->setIssueDate('2026-08-22 10:00:00')
            ->setSupplyDate('2026-08-22')
            ->setCurrency('SAR')
            ->setIcv(1)
            ->setPreviousInvoiceHash(base64_encode(hash('sha256', '0', true)))
            ->setSeller($this->seller())
            ->setBuyer($this->buyer())
            ->addLineItem([
                'name' => 'Test item',
                'quantity' => 2,
                'unit_price' => 50,
                'unit_code' => 'PCE',
                'vat_rate' => 15,
            ])
            ->build();

        self::assertSame(115.0, $invoice->getTotalWithVat());
        $xml = (new UblGenerator)->generate($invoice);
        self::assertTrue((new XmlValidator)->validate($xml));
        self::assertStringContainsString('SP-TEST-001', $xml);
    }

    public function test_phase2_dependency_is_pinned_and_not_auto_discovered(): void
    {
        $projectRoot = dirname(__DIR__, 4);
        $composer = json_decode(file_get_contents($projectRoot.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $moduleConfig = require $projectRoot.'/Modules/ZatcaIntegrationKsa/Config/config.php';

        self::assertSame('1.2.0', $composer['require']['corecave/laravel-zatca']);
        self::assertContains('corecave/laravel-zatca', $composer['extra']['laravel']['dont-discover']);
        self::assertFalse($moduleConfig['production_enabled']);
    }

    public function test_package_can_sign_xml_and_generate_all_nine_phase2_qr_tags(): void
    {
        [$privateKey, $certificatePem] = $this->testCertificate();
        $invoice = (new InvoiceBuilder([], ['currency' => 'SAR']))
            ->setSubType(InvoiceSubType::SIMPLIFIED)
            ->setUuid('bd4ad096-3334-4b66-a22d-6f27a4ff10fc')
            ->setInvoiceNumber('SP-TEST-QR-001')
            ->setIssueDate('2026-08-22 10:00:00')
            ->setSupplyDate('2026-08-22')
            ->setCurrency('SAR')
            ->setIcv(2)
            ->setPreviousInvoiceHash(base64_encode(hash('sha256', '0', true)))
            ->setSeller($this->seller())
            ->setBuyer($this->buyer())
            ->addLineItem(['name' => 'QR test', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 15])
            ->build();

        $xml = (new UblGenerator)->generate($invoice);
        $signer = new XmlSigner;
        $invoice->setHash($signer->generateInvoiceHash($xml));
        $signed = $signer->sign($xml, $privateKey, $certificatePem);
        $certificate = new Certificate('production', $certificatePem, $privateKey, 'test-secret');
        $qr = new QrGenerator;
        $encoded = $qr->generate(
            $invoice,
            $signer->getSignatureValue($signed),
            $certificate->getPublicKeyRaw(),
            $certificate->getCertificateSignature()
        );

        self::assertNotSame('', $signer->getSignatureValue($signed));
        self::assertSame(range(1, 9), array_keys($qr->decode($encoded)));
        self::assertLessThanOrEqual(1000, strlen($encoded));
    }

    public function test_compliance_buyer_vat_is_different_from_the_sandbox_seller(): void
    {
        $method = new \ReflectionMethod(CorecaveZatcaEngine::class, 'complianceBuyer');
        $buyer = $method->invoke(new CorecaveZatcaEngine);

        self::assertNotSame($this->seller()['vat_number'], $buyer['vat_number']);
        self::assertMatchesRegularExpression('/^\d{15}$/', $buyer['vat_number']);
    }

    public function test_sandbox_can_use_the_fixed_vat_identity_from_its_test_certificate(): void
    {
        $egs = new \Modules\ZatcaIntegrationKsa\Entities\ZatcaEgsUnit;
        $egs->setRawAttributes([
            'environment' => 'sandbox',
            'vat_number' => '310122393500003',
        ]);
        [$privateKey, $certificatePem] = $this->testCertificate([
            'commonName' => 'TST-886431145-399999999900003',
        ]);
        $certificate = new Certificate('production', $certificatePem, $privateKey, 'test-secret');
        $method = new \ReflectionMethod(CorecaveZatcaEngine::class, 'sellerVatForCertificate');

        self::assertSame(
            '399999999900003',
            $method->invoke(new CorecaveZatcaEngine, $egs, $certificate)
        );
    }

    public function test_seller_xml_preserves_registration_number_and_uses_the_matching_scheme(): void
    {
        foreach (['7012345678' => '700', '1010010000' => 'CRN'] as $number => $scheme) {
            $number = (string) $number;
            $egs = new \Modules\ZatcaIntegrationKsa\Entities\ZatcaEgsUnit;
            $egs->setRawAttributes([
                'seller_name' => 'SalePro Test Seller', 'vat_number' => '310122393500003',
                'crn' => $number, 'street' => 'King Fahd Road', 'building_number' => '1234',
                'additional_number' => '5678', 'district' => 'Al Olaya', 'city' => 'Riyadh',
                'postal_code' => '12214', 'country_code' => 'SA',
            ]);
            $method = new \ReflectionMethod(CorecaveZatcaEngine::class, 'seller');
            $seller = $method->invoke(new CorecaveZatcaEngine, $egs);
            $invoice = (new InvoiceBuilder([], ['currency' => 'SAR']))
                ->setSubType(InvoiceSubType::STANDARD)
                ->setInvoiceNumber('SP-ID-TEST')->setIssueDate('2026-09-21 10:00:00')
                ->setSupplyDate('2026-09-21')->setIcv(1)
                ->setPreviousInvoiceHash(base64_encode(hash('sha256', '0', true)))
                ->setSeller($seller)->setBuyer($this->buyer())
                ->addLineItem(['name' => 'Test item', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 15])
                ->build();
            $dom = new \DOMDocument;
            self::assertTrue($dom->loadXML((new UblGenerator)->generate($invoice)));
            $xpath = new \DOMXPath($dom);
            $xpath->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
            $xpath->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
            $id = $xpath->query('//cac:AccountingSupplierParty/cac:Party/cac:PartyIdentification/cbc:ID')->item(0);
            self::assertInstanceOf(\DOMElement::class, $id);
            self::assertSame($number, $id->textContent);
            self::assertSame($scheme, $id->getAttribute('schemeID'));
        }
    }

    public function test_anonymous_simplified_documents_do_not_invent_a_buyer_national_id(): void
    {
        $previousContainer = \Illuminate\Container\Container::getInstance();
        $container = new \Illuminate\Container\Container;
        $container->instance('config', new \Illuminate\Config\Repository([]));
        \Illuminate\Container\Container::setInstance($container);
        try {
            foreach (['invoice', 'credit', 'debit'] as $type) {
                $builder = match ($type) {
                    'credit' => InvoiceBuilder::creditNote(true),
                    'debit' => InvoiceBuilder::debitNote(true),
                    default => InvoiceBuilder::simplified(),
                };
                $builder->setInvoiceNumber('SP-ANON-'.$type)->setIssueDate('2026-09-21 10:00:00')
                    ->setSupplyDate('2026-09-21')->setIcv(1)
                    ->setPreviousInvoiceHash(base64_encode(hash('sha256', '0', true)))
                    ->setSeller($this->seller())
                    ->addLineItem(['name' => 'Test item', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 15]);
                if ($type !== 'invoice') {
                    $builder->setOriginalInvoice('SP-ORIGINAL')->setReason('Test adjustment');
                }
                $invoice = $builder->build();
                $xml = (new UblGenerator)->generate($invoice);
                self::assertTrue((new XmlValidator)->validate($xml));
                self::assertStringNotContainsString('1000000000', $xml);
                self::assertStringContainsString('cac:AccountingCustomerParty', $xml);
                self::assertSame(115.0, $invoice->getTotalWithVat());
            }
        } finally {
            \Illuminate\Container\Container::setInstance($previousContainer);
        }
    }

    public function test_supplied_buyer_identity_and_standard_xml_are_unchanged(): void
    {
        foreach ([InvoiceSubType::STANDARD, InvoiceSubType::SIMPLIFIED] as $subtype) {
            $invoice = (new InvoiceBuilder([], ['currency' => 'SAR']))
                ->setSubType($subtype)->setInvoiceNumber('SP-IDENTIFIED')
                ->setIssueDate('2026-09-21 10:00:00')->setSupplyDate('2026-09-21')
                ->setIcv(1)->setPreviousInvoiceHash(base64_encode(hash('sha256', '0', true)))
                ->setSeller($this->seller())->setBuyer($this->buyer())
                ->addLineItem(['name' => 'Test item', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 15])
                ->build();
            self::assertSame(
                (new \Corecave\Zatca\Xml\UblGenerator)->generate($invoice),
                (new UblGenerator)->generate($invoice)
            );
        }
    }

    public function test_clearance_omits_empty_qr_without_changing_invoice_hash_or_compliance_xml(): void
    {
        $previousContainer = \Illuminate\Container\Container::getInstance();
        $container = new \Illuminate\Container\Container;
        $container->instance('config', new \Illuminate\Config\Repository([]));
        \Illuminate\Container\Container::setInstance($container);
        try {
            foreach (['invoice', 'credit', 'debit'] as $type) {
                $builder = match ($type) {
                    'credit' => InvoiceBuilder::creditNote(),
                    'debit' => InvoiceBuilder::debitNote(),
                    default => InvoiceBuilder::standard(),
                };
                $invoice = $builder
                    ->setInvoiceNumber('SP-CLEARANCE-TEST')->setIssueDate('2026-09-21 10:00:00')
                    ->setSupplyDate('2026-09-21')->setIcv(1)
                    ->setPreviousInvoiceHash(base64_encode(hash('sha256', '0', true)))
                    ->setSeller($this->seller())->setBuyer($this->buyer())
                    ->setOriginalInvoice('SP-ORIGINAL')->setReason('Test adjustment')
                    ->addLineItem(['name' => 'Test item', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 15])
                    ->build();
                $generator = new UblGenerator;
                $original = $generator->generate($invoice);
                $clearance = $generator->generateForClearance($invoice);
                self::assertStringContainsString('<cbc:ID>QR</cbc:ID>', $original);
                self::assertStringNotContainsString('<cbc:ID>QR</cbc:ID>', $clearance);
                self::assertTrue((new XmlValidator)->validate($clearance));
                self::assertSame((new XmlSigner)->generateInvoiceHash($original), (new XmlSigner)->generateInvoiceHash($clearance));
                self::assertSame($original, $generator->generate($invoice));
            }
        } finally {
            \Illuminate\Container\Container::setInstance($previousContainer);
        }
    }

    private function seller(): array
    {
        return [
            'name' => 'SalePro Test Seller',
            'vat_number' => '310122393500003',
            'registration_number' => '1010010000',
            'registration_scheme' => 'CRN',
            'address' => [
                'street' => 'King Fahd Road', 'building' => '1234',
                'additional_number' => '5678', 'district' => 'Al Olaya',
                'city' => 'Riyadh', 'postal_code' => '12214', 'country' => 'SA',
            ],
        ];
    }

    private function buyer(): array
    {
        return [
            'name' => 'SalePro Test Buyer',
            'vat_number' => '300000000000003',
            'registration_number' => '1234567890',
            'registration_scheme' => 'CRN',
            'address' => [
                'street' => 'King Road', 'building' => '4321',
                'additional_number' => '8765', 'district' => 'Al Malaz',
                'city' => 'Riyadh', 'postal_code' => '12629', 'country' => 'SA',
            ],
        ];
    }

    private function testCertificate(array $distinguishedName = ['commonName' => 'SalePro Test']): array
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'secp256k1',
        ]);
        self::assertNotFalse($key);
        $csr = openssl_csr_new($distinguishedName, $key, ['digest_alg' => 'sha256']);
        self::assertNotFalse($csr);
        $certificate = openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => 'sha256']);
        self::assertNotFalse($certificate);
        self::assertTrue(openssl_pkey_export($key, $privateKey));
        self::assertTrue(openssl_x509_export($certificate, $certificatePem));

        return [$privateKey, $certificatePem];
    }
}
