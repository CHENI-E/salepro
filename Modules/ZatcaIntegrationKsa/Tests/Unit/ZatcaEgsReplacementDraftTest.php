<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use Modules\ZatcaIntegrationKsa\Services\ZatcaEgsReplacementDraft;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ZatcaEgsReplacementDraftTest extends TestCase
{
    public function test_expansion_preserves_identity_but_never_reuses_credentials_activation_or_chain(): void
    {
        foreach (['0100', '1000'] as $map) {
            $source = ['id' => 3, 'warehouse_id' => 1, 'environment' => 'production', 'invoice_types' => $map,
                'organization_name' => 'Fixture Company', 'solution_version' => '1.0', 'vat_number' => '300000000000003',
                'crn' => '1010010000', 'street' => 'Fixture Street', 'status' => 'production_ready',
                'is_active' => true, 'activation_at' => '2026-10-01 00:00:00', 'current_icv' => 45,
                'previous_invoice_hash' => 'ORIGINAL HASH', 'egs_uuid' => 'OLD-UUID',
                'egs_serial_number' => 'OLD SERIAL', 'private_key' => 'PRIVATE-SECRET', 'public_key' => 'OLD PUBLIC',
                'csr' => 'OLD CSR', 'compliance_certificate' => 'OLD CERT', 'compliance_secret' => 'OLD SECRET',
                'compliance_request_id' => 'OLD REQUEST', 'compliance_checks' => [['passed' => true]],
                'compliance_passed_at' => '2026-10-01', 'production_certificate' => 'OLD PROD CERT',
                'production_secret' => 'OLD PROD SECRET', 'certificate_expires_at' => '2031-10-01', 'last_error' => 'OLD ERROR'];
            $before = $source;
            $draft = (new ZatcaEgsReplacementDraft)->forBothInvoiceTypes($source);
            self::assertSame($before, $source);
            self::assertSame('1100', $draft['invoice_types']);
            self::assertSame(3, $draft['replaces_egs_unit_id']);
            self::assertSame('production', $draft['environment']);
            self::assertSame($source['vat_number'], $draft['vat_number']);
            self::assertSame('configured', $draft['status']);
            self::assertFalse($draft['is_active']);
            self::assertNull($draft['activation_at']);
            self::assertSame(0, $draft['current_icv']);
            self::assertNull($draft['previous_invoice_hash']);
            self::assertTrue(\Illuminate\Support\Str::isUuid($draft['egs_uuid']));
            self::assertStringEndsWith($draft['egs_uuid'], $draft['egs_serial_number']);
            foreach (['id', 'private_key', 'public_key', 'csr', 'compliance_certificate', 'compliance_secret',
                'compliance_request_id', 'compliance_checks', 'compliance_passed_at', 'production_certificate',
                'production_secret', 'certificate_expires_at', 'last_error'] as $field) {
                self::assertArrayNotHasKey($field, $draft);
            }
            self::assertNotSame($draft['egs_uuid'], (new ZatcaEgsReplacementDraft)->forBothInvoiceTypes($source)['egs_uuid']);
        }
    }

    public function test_invalid_or_already_combined_source_cannot_create_a_replacement(): void
    {
        foreach ([['id' => 1, 'warehouse_id' => 1, 'environment' => 'production', 'invoice_types' => '1100'],
            ['warehouse_id' => 1, 'environment' => 'production', 'invoice_types' => '0100'],
            ['id' => 1, 'warehouse_id' => 1, 'environment' => 'invalid', 'invoice_types' => '0100']] as $source) {
            try {
                (new ZatcaEgsReplacementDraft)->forBothInvoiceTypes($source);
                self::fail('Unsafe replacement source accepted.');
            } catch (RuntimeException $exception) { self::assertNotEmpty($exception->getMessage()); }
        }
    }
}
