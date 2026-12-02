<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use App\Exceptions\SaleValidationException;
use App\Exceptions\ZatcaPhase2WorkflowUnavailable;
use App\Models\Sale;
use App\Services\ZatcaIntegrationService;
use Modules\ZatcaIntegrationKsa\Services\ZatcaSalePreflight;
use PHPUnit\Framework\TestCase;

class ZatcaSalePreflightTest extends TestCase
{
    public function test_each_unmapped_adjustment_fails_even_when_discounts_and_charges_cancel(): void
    {
        foreach (['order_discount', 'coupon_discount', 'shipping_cost', 'service_charge', 'order_tax_rate', 'order_tax'] as $field) {
            try {
                (new ZatcaSalePreflight)->validate(['sale_status' => 1, $field => 10]);
                self::fail('Unsupported adjustment accepted.');
            } catch (SaleValidationException $exception) {
                self::assertSame($field, $exception->getField());
                self::assertStringContainsString('has not been saved', $exception->getMessage());
            }
        }
        $this->expectException(SaleValidationException::class);
        (new ZatcaSalePreflight)->validate(['order_discount' => 10, 'shipping_cost' => 10]);
    }

    public function test_supported_line_discount_and_drafts_are_not_blocked(): void
    {
        $validator = new ZatcaSalePreflight;
        $validator->validate(['sale_status' => 1, 'total_discount' => 10, 'qty' => [1],
            'total_price' => 103.50, 'grand_total' => 103.50, 'total_tax' => 13.50,
            'reconciled_lines' => [['tax_rate' => 15, 'discount' => 10, 'tax' => 13.50, 'total' => 103.50]]]);
        $validator->validate(['sale_status' => 3, 'order_discount' => 10, 'reconciled_lines' => [['tax_rate' => 0]]]);
        $this->addToAssertionCount(2);
    }

    public function test_zero_tax_cannot_silently_become_standard_vat(): void
    {
        $this->expectException(SaleValidationException::class);
        $this->expectExceptionMessage('do not select 15%');
        (new ZatcaSalePreflight)->validate(['sale_status' => 1, 'reconciled_lines' => [['tax_rate' => 0]]]);
    }

    public function test_absent_module_bridge_does_not_require_module_services_or_settings(): void
    {
        $bridge = new class extends ZatcaIntegrationService {
            public function isPhase2Configured(): bool { return false; }
            public function moduleIsAvailable(): bool { return false; }
        };
        $bridge->validateSaleData(['sale_status' => 1, 'shipping_cost' => 10]);
        self::assertNull($bridge->salePreviewUrl());
        self::assertSame(['sale_status' => 1, 'order_discount' => 10],
            $bridge->prepareSaleData(['sale_status' => 1, 'order_discount' => 10, '_zatca_sale_plan' => ['forged' => true]]));
        $bridge->validateOfflineReplay(['sale_status' => 1, 'zatca_offline_replay' => '1']);
        $this->addToAssertionCount(1);
    }

    public function test_rounding_difference_is_rejected_at_the_presave_boundary(): void
    {
        // Each 0.03 line rounds VAT to zero, but the 0.06 category owes 0.01.
        $this->expectException(SaleValidationException::class);
        $this->expectExceptionMessage('has not been saved');
        (new ZatcaSalePreflight)->validate(['sale_status' => 1, 'qty' => [1, 1],
            'grand_total' => 0.06, 'total_price' => 0.06, 'total_tax' => 0,
            'reconciled_lines' => array_fill(0, 2, ['tax_rate' => 15, 'tax' => 0, 'total' => 0.03])]);
    }

    public function test_no_reconciled_lines_cannot_bypass_completed_sale_validation(): void
    {
        $this->expectException(SaleValidationException::class);
        (new ZatcaSalePreflight)->validate(['sale_status' => 1]);
    }

    public function test_sale_form_explains_the_order_tax_limit_before_checkout(): void
    {
        $source = file_get_contents(dirname(__DIR__, 4).'/resources/views/backend/sale/partials/zatca_preview.blade.php');
        self::assertStringContainsString('The application adds it on top of product VAT', $source);
        self::assertStringContainsString('will be rejected before saving', $source);
    }

    public function test_order_level_tax_is_rejected_with_a_product_vat_explanation(): void
    {
        try {
            (new ZatcaSalePreflight)->validate(['sale_status' => 1, 'order_tax_rate' => 15]);
            self::fail('Extra order VAT was accepted.');
        } catch (SaleValidationException $exception) {
            self::assertSame('order_tax_rate', $exception->getField());
            self::assertStringContainsString('on top of product VAT', $exception->getMessage());
            self::assertStringContainsString('has not been saved', $exception->getMessage());
        }
    }

    public function test_legacy_fulfillment_transition_requires_an_issuable_fiscal_document(): void
    {
        $bridge = new class extends ZatcaIntegrationService {
            public bool $phase2 = true;
            public bool $issuable = false;
            public int $qrCalls = 0;
            public function isPhase2Configured(): bool { return $this->phase2; }
            public function assertConfiguredPhase2ModuleAvailable(): void {}
            public function qrForSale(Sale $sale): string
            {
                $this->qrCalls++;
                if (! $this->issuable) { throw new \RuntimeException('No fiscal document.'); }
                return 'signed-qr';
            }
        };
        $sale = new Sale;

        $bridge->phase2 = false;
        $bridge->assertExistingSaleCanEnterFiscalStatus($sale);
        self::assertSame(0, $bridge->qrCalls);

        $bridge->phase2 = true;
        try {
            $bridge->assertExistingSaleCanEnterFiscalStatus($sale);
            self::fail('Unissued legacy sale was promoted.');
        } catch (ZatcaPhase2WorkflowUnavailable $exception) {
            self::assertStringContainsString('no issuable Phase 2 fiscal invoice', $exception->getMessage());
        }

        $bridge->issuable = true;
        $bridge->assertExistingSaleCanEnterFiscalStatus($sale);
        self::assertSame(2, $bridge->qrCalls);
    }

    public function test_pos_offline_queue_uses_the_phase_two_submit_and_sync_guards(): void
    {
        $source = file_get_contents(dirname(__DIR__, 4).'/resources/views/backend/sale/partials/pos_common.blade.php');
        self::assertStringContainsString('ZatcaSalePreview.canSubmit(this', $source);
        self::assertStringContainsString('ZatcaSalePreview.allowsOfflineSync(sale.formData)', $source);
        self::assertStringContainsString('heldFiscalSales.push(sale)', $source);
        self::assertStringContainsString('setOfflineSales(failed)', $source);
    }
}
