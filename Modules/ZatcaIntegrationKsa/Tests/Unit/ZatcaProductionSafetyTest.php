<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use Carbon\Carbon;
use Modules\ZatcaIntegrationKsa\Entities\ZatcaDocument;
use Modules\ZatcaIntegrationKsa\Entities\ZatcaEgsUnit;
use PHPUnit\Framework\TestCase;

class ZatcaProductionSafetyTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = dirname(__DIR__, 4);
    }

    public function test_official_functionality_map_is_consistent_in_ui_and_engine(): void
    {
        $view = file_get_contents($this->root.'/Modules/ZatcaIntegrationKsa/Resources/views/settings.blade.php');
        $engine = file_get_contents($this->root.'/Modules/ZatcaIntegrationKsa/Services/CorecaveZatcaEngine.php');

        self::assertStringContainsString("'1000' => 'B2B only'", $view);
        self::assertStringContainsString("'0100' => 'B2C only'", $view);
        self::assertStringContainsString("['0100', '1100']", $engine);
        self::assertStringContainsString("['1000', '1100']", $engine);
    }

    public function test_environment_lifecycle_preserves_one_record_per_environment(): void
    {
        $migration = file_get_contents(
            $this->root.'/Modules/ZatcaIntegrationKsa/Database/Migrations/2026_09_01_000006_add_egs_environment_lifecycle.php'
        );
        $service = file_get_contents(
            $this->root.'/Modules/ZatcaIntegrationKsa/Services/ZatcaEgsLifecycleService.php'
        );

        self::assertStringContainsString("['warehouse_id', 'environment']", $migration);
        self::assertStringContainsString("'sandbox' => 'simulation'", $service);
        self::assertStringContainsString("'simulation' => 'production'", $service);
        self::assertStringContainsString('missingSimulationEvidence', $service);
        self::assertStringContainsString("config('zatcaintegrationksa.production_enabled'", $service);
    }

    public function test_egs_is_operational_only_when_active_ready_and_due(): void
    {
        Carbon::setTestNow('2026-09-01 12:00:00');
        $egs = new class extends ZatcaEgsUnit {
            public function isProductionReady(): bool
            {
                return true;
            }

            public function getDateFormat(): string
            {
                return 'Y-m-d H:i:s';
            }
        };
        $egs->setRawAttributes([
            'is_active' => true,
            'activation_at' => '2026-09-01 11:55:00',
        ]);

        self::assertTrue($egs->isOperational());
        $egs->is_active = false;
        self::assertFalse($egs->isOperational());
        Carbon::setTestNow();
    }

    public function test_reported_and_cleared_outcomes_remain_distinguishable_with_warnings(): void
    {
        $reported = new ZatcaDocument;
        $reported->setRawAttributes([
            'status' => 'reported',
            'invoice_subtype' => 'simplified',
            'warnings' => json_encode([['code' => 'WARN']]),
        ]);
        $cleared = new ZatcaDocument;
        $cleared->setRawAttributes([
            'status' => 'cleared',
            'invoice_subtype' => 'standard',
            'warnings' => json_encode([['code' => 'WARN']]),
        ]);

        self::assertTrue($reported->isReported());
        self::assertFalse($reported->isCleared());
        self::assertSame('Reported with warnings', $reported->displayStatus());
        self::assertTrue($cleared->isCleared());
        self::assertFalse($cleared->isReported());
        self::assertSame('Cleared with warnings', $cleared->displayStatus());

        $legacy = new ZatcaDocument;
        $legacy->setRawAttributes([
            'status' => 'accepted_with_warnings',
            'invoice_subtype' => 'simplified',
            'warnings' => json_encode([['code' => 'WARN']]),
        ]);
        self::assertTrue($legacy->isReported());
        self::assertSame('Reported with warnings', $legacy->displayStatus());
    }

    public function test_sales_block_printing_when_standard_clearance_is_missing(): void
    {
        $controller = file_get_contents($this->root.'/app/Http/Controllers/SaleController.php');
        $qrResolver = file_get_contents(
            $this->root.'/Modules/ZatcaIntegrationKsa/Services/ZatcaQrResolver.php'
        );

        self::assertStringContainsString("'zatca_pending' => true", $controller);
        self::assertStringContainsString('$document->isCleared()', $qrResolver);
        self::assertStringContainsString("\$document->status !== 'rejected'", $qrResolver);
    }

    public function test_retry_command_is_registered_and_scheduled(): void
    {
        $provider = file_get_contents(
            $this->root.'/Modules/ZatcaIntegrationKsa/Providers/ZatcaIntegrationKsaServiceProvider.php'
        );
        $command = file_get_contents(
            $this->root.'/Modules/ZatcaIntegrationKsa/Console/RetryZatcaDocuments.php'
        );

        self::assertStringContainsString('RetryZatcaDocuments::class', $provider);
        self::assertStringContainsString("'zatca:retry-pending'", $provider);
        self::assertStringContainsString("'tenants:run zatca:retry-pending'", $provider);
        self::assertStringContainsString("'retryable_failure'", $command);
        self::assertStringContainsString("['pending', 'signing', 'signed', 'submitting']", $command);
        self::assertStringContainsString("orderBy('icv')", $command);
        self::assertStringContainsString('$policy->eligible($document)', $command);
        self::assertStringContainsString('automatic: true', $command);
    }
}
