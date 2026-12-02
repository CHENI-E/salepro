<?php

namespace Modules\Ecommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;

class CurrencyConfirmationViewContractTest extends TestCase
{
    public function test_currency_switch_uses_yes_and_no_instead_of_destructive_defaults(): void
    {
        $view = file_get_contents(__DIR__ . '/../../Resources/views/frontend/layout/main.blade.php');

        $this->assertStringContainsString("type: 'primary'", $view);
        $this->assertStringContainsString("confirmText: @json(__('db.Yes'))", $view);
        $this->assertStringContainsString("cancelText: @json(__('db.No'))", $view);
    }

    public function test_visible_currency_changes_only_after_the_request_succeeds(): void
    {
        $view = file_get_contents(__DIR__ . '/../../Resources/views/frontend/layout/main.blade.php');
        $promptPosition = strpos($view, 'SaleProConfirm.open');
        $successPosition = strpos($view, 'success: function(response)', $promptPosition);
        $visibleUpdatePosition = strpos($view, "$('#current-currency').text(response.code);", $promptPosition);

        $this->assertNotFalse($promptPosition);
        $this->assertNotFalse($successPosition);
        $this->assertNotFalse($visibleUpdatePosition);
        $this->assertGreaterThan($successPosition, $visibleUpdatePosition);
    }
}
