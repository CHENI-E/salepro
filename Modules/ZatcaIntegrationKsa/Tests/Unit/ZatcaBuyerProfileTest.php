<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use Modules\ZatcaIntegrationKsa\Services\ZatcaBuyerProfile;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ZatcaBuyerProfileTest extends TestCase
{
    private function buyer(): array
    {
        return ['name' => 'Simulation Buyer', 'company_name' => '', 'tax_no' => '310122393500003',
            'zatca_registration_scheme' => 'CRN', 'zatca_registration_number' => '1010010000',
            'address' => 'Test Street', 'zatca_building_number' => '1234', 'zatca_district' => 'Test District',
            'city' => 'Riyadh', 'postal_code' => '12214', 'country' => 'SA'];
    }

    public function test_walk_in_and_complete_business_have_distinct_subtypes(): void
    {
        $profile = new ZatcaBuyerProfile;
        self::assertSame('simplified', $profile->subtype(['name' => 'Walk-in', 'tax_no' => null]));
        self::assertSame('standard', $profile->subtype($this->buyer()));
    }

    public function test_malformed_or_incomplete_business_never_becomes_b2c(): void
    {
        foreach (['tax_no' => 'bad-vat', 'zatca_registration_scheme' => 'BAD', 'zatca_registration_number' => '',
            'address' => '', 'zatca_building_number' => '123', 'zatca_district' => '', 'city' => '',
            'postal_code' => '1234', 'country' => 'US', 'name' => ''] as $field => $value) {
            try {
                (new ZatcaBuyerProfile)->subtype(array_replace($this->buyer(), [$field => $value]));
                self::fail('Invalid business identity passed: '.$field);
            } catch (RuntimeException $exception) { self::assertNotEmpty($exception->getMessage()); }
        }
    }

    public function test_each_certificate_functionality_map_accepts_only_its_supported_subtypes(): void
    {
        foreach (['0100' => ['simplified'], '1000' => ['standard'], '1100' => ['standard', 'simplified'], '9999' => []] as $map => $allowed) {
            foreach (['standard', 'simplified'] as $subtype) {
                try {
                    (new ZatcaBuyerProfile)->assertSupported($subtype, (string) $map);
                    self::assertContains($subtype, $allowed);
                } catch (RuntimeException $exception) {
                    self::assertNotContains($subtype, $allowed);
                    self::assertStringContainsString('Do not remove a real buyer VAT', $exception->getMessage());
                }
            }
        }
    }
}
