<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use Modules\ZatcaIntegrationKsa\Services\ZatcaHostingReadiness;
use PHPUnit\Framework\TestCase;

class ZatcaHostingReadinessTest extends TestCase
{
    public function test_credential_labels_do_not_claim_software_is_production_ready(): void
    {
        foreach (['sandbox', 'simulation', 'production'] as $environment) {
            $unit = new \Modules\ZatcaIntegrationKsa\Entities\ZatcaEgsUnit;
            $unit->setRawAttributes(['status' => 'production_ready', 'environment' => $environment]);
            self::assertSame(ucfirst($environment).' credentials ready', $unit->displayStatus());
        }
    }

    public function test_retry_heartbeat_is_tenant_scoped(): void
    {
        self::assertNotSame(ZatcaHostingReadiness::retryKey('tenant-a'), ZatcaHostingReadiness::retryKey('tenant-b'));
        self::assertSame(ZatcaHostingReadiness::retryKey('tenant-a'), ZatcaHostingReadiness::retryKey('tenant-a'));
    }

    public function test_missing_stale_and_future_heartbeats_require_attention(): void
    {
        foreach ([null, 699, 1001] as $timestamp) {
            self::assertSame('warning', ZatcaHostingReadiness::retryCheck($timestamp, 1000)['status']);
        }
    }

    public function test_recent_manual_run_does_not_claim_scheduler_is_verified(): void
    {
        foreach ([700, 1000] as $timestamp) {
            $check = ZatcaHostingReadiness::retryCheck($timestamp, 1000);
            self::assertSame('info', $check['status']);
            self::assertStringContainsString('does not prove automatic scheduling', $check['detail']);
        }
    }
}
