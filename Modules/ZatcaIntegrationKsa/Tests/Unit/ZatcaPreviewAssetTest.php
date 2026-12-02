<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use PHPUnit\Framework\TestCase;

class ZatcaPreviewAssetTest extends TestCase
{
    public function test_shared_checkout_script_does_not_use_tenant_storage_asset_url(): void
    {
        $root = dirname(__DIR__, 4);
        $view = file_get_contents($root.'/resources/views/backend/sale/partials/zatca_preview.blade.php');
        self::assertStringContainsString("function_exists('global_asset') && app()->bound('globalUrl')", $view);
        self::assertStringContainsString("? global_asset('js/zatca-sale-preview.js')", $view);
        self::assertStringContainsString(": global_asset('js/zatca-sale-preview.js')", $view);
        self::assertStringNotContainsString("<script src=\"{{ global_asset('js/zatca-sale-preview.js') }}", $view);
        self::assertFileExists($root.'/public/js/zatca-sale-preview.js');
        self::assertStringContainsString('v=20261017-shared', $view);
    }
}
