<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use PHPUnit\Framework\TestCase;

class ZatcaFiscalPrintTest extends TestCase
{
    public function test_credit_notes_have_an_accepted_only_browser_print_route(): void
    {
        $root = dirname(__DIR__, 4);
        $routes = file_get_contents($root.'/Modules/ZatcaIntegrationKsa/Routes/web.php');
        $controller = file_get_contents($root.'/Modules/ZatcaIntegrationKsa/Http/Controllers/ZatcaController.php');
        $log = file_get_contents($root.'/Modules/ZatcaIntegrationKsa/Resources/views/documents.blade.php');
        $print = file_get_contents($root.'/Modules/ZatcaIntegrationKsa/Resources/views/fiscal_document.blade.php');

        self::assertStringContainsString("Route::get('/documents/{document}/print'", $routes);
        self::assertStringContainsString('abort_unless($document->isAccepted()', $controller);
        self::assertStringContainsString("route('zatca.ksa.documents.print'", $log);
        self::assertStringContainsString("\$document->document_type === 'credit_note'", $print);
        self::assertStringContainsString('original_invoice_number', $print);
        self::assertStringContainsString('DNS2D::getBarcodePNG($document->qr_code', $print);
        self::assertStringContainsString('window.print()', $print);
    }
}
