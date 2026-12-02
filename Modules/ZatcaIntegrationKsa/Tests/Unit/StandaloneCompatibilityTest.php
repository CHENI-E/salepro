<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use Modules\ZatcaIntegrationKsa\Entities\ZatcaDocument;
use PHPUnit\Framework\TestCase;

class StandaloneCompatibilityTest extends TestCase
{
    public function test_storefront_guard_does_not_resolve_a_missing_optional_module(): void
    {
        $bridge = new class extends \App\Services\ZatcaIntegrationService {
            public function isPhase2Configured(): bool
            {
                return false;
            }

            public function moduleIsAvailable(): bool
            {
                return false;
            }
        };

        $bridge->assertStorefrontCheckoutAvailable();
        self::assertTrue(true);
    }

    public function test_general_settings_exposes_zatca_without_a_saas_condition(): void
    {
        $projectRoot = dirname(__DIR__, 4);
        $view = file_get_contents($projectRoot.'/resources/views/backend/setting/general_setting.blade.php');
        $buttonPosition = strpos($view, 'Manage Phase 1 / Phase 2');

        self::assertNotFalse($buttonPosition);

        $blockStart = strrpos(substr($view, 0, $buttonPosition), '<div class="col-md-4 mt-4">');
        self::assertNotFalse($blockStart);

        $zatcaBlock = substr($view, $blockStart, $buttonPosition - $blockStart);
        self::assertStringContainsString("Route::has('zatca.ksa.settings')", $zatcaBlock);
        self::assertStringNotContainsString('saleprosaas_landlord', $zatcaBlock);
    }

    public function test_phase2_documents_use_a_table_isolated_from_legacy_salepro(): void
    {
        $projectRoot = dirname(__DIR__, 4);
        $migration = file_get_contents(
            $projectRoot.'/Modules/ZatcaIntegrationKsa/Database/Migrations/2026_08_22_000003_create_zatca_documents_table.php'
        );

        self::assertSame('zatca_ksa_documents', (new ZatcaDocument)->getTable());
        self::assertStringContainsString("Schema::create('zatca_ksa_documents'", $migration);
        self::assertStringNotContainsString("Schema::create('zatca_documents'", $migration);
    }
}
