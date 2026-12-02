<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use InvalidArgumentException;
use Modules\ZatcaIntegrationKsa\Entities\ZatcaDocument;
use Modules\ZatcaIntegrationKsa\Entities\ZatcaEgsUnit;
use Modules\ZatcaIntegrationKsa\Services\CorecaveZatcaEngine;
use Modules\ZatcaIntegrationKsa\Services\ZatcaInvoiceArithmetic;
use Modules\ZatcaIntegrationKsa\Services\ZatcaSaleSnapshotFactory;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class ZatcaInvoiceArithmeticTest extends TestCase
{
    private function line(array $overrides = []): array
    {
        return array_replace(['quantity' => '1', 'taxable_amount' => '100.00', 'vat_amount' => '15.00',
            'vat_rate' => '15.00', 'line_total' => '115.00'], $overrides);
    }

    public function test_exact_supported_amounts_and_fractional_prices_pass(): void
    {
        $check = new ZatcaInvoiceArithmetic;
        foreach (['1', '3', '0.000001'] as $qty) {
            $check->assertUnadjusted([$this->line(['quantity' => $qty])], '115.00', '15.00');
            $this->addToAssertionCount(1);
        }
        self::assertSame('15.00', $check->decimal('15.0000'));
    }

    public function test_even_a_one_halala_difference_is_not_ignored(): void
    {
        foreach ([['115.01', '15.00'], ['114.99', '15.00'], ['115.00', '15.01']] as [$total, $vat]) {
            try {
                (new ZatcaInvoiceArithmetic)->assertUnadjusted([$this->line()], $total, $vat);
                self::fail('Mismatched fiscal totals passed.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('exactly match', $exception->getMessage());
            }
        }
    }

    public function test_invalid_line_tax_and_category_rounding_are_separately_rejected(): void
    {
        foreach ([[$this->line(['vat_amount' => '14.99', 'line_total' => '114.99'])],
            array_fill(0, 2, $this->line(['taxable_amount' => '0.03', 'vat_amount' => '0', 'line_total' => '0.03']))] as $lines) {
            try {
                (new ZatcaInvoiceArithmetic)->assertUnadjusted($lines, '0.06', '0');
                self::fail('Inconsistent line/category VAT passed.');
            } catch (InvalidArgumentException $exception) {
                self::assertTrue(str_contains($exception->getMessage(), 'inconsistent') || str_contains($exception->getMessage(), 'category-level'));
            }
        }
    }

    public function test_unrepresentable_reconstructed_price_is_blocked(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('unit-price precision');
        (new ZatcaInvoiceArithmetic)->assertUnadjusted([$this->line(['quantity' => '1000000',
            'taxable_amount' => '0.01', 'vat_amount' => '0', 'line_total' => '0.01'])], '0.01', '0');
    }

    public function test_invalid_and_overprecision_numbers_are_rejected_without_silent_rounding(): void
    {
        foreach ([null, [], true, INF, NAN, -1, '1e2', '0.001', 0.001, 'NaN'] as $value) {
            try {
                (new ZatcaInvoiceArithmetic)->decimal($value);
                self::fail('Invalid money was normalized.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotEmpty($exception->getMessage());
            }
        }
        self::assertSame('0.30', (new ZatcaInvoiceArithmetic)->decimal(0.1 + 0.2));
    }

    public function test_offsetting_or_tiny_adjustments_cannot_disappear_in_the_snapshot(): void
    {
        foreach ([['order_discount' => '10', 'shipping_cost' => '10'], ['coupon_discount' => '0.01'],
            ['service_charge' => '0.000001'], ['order_tax_rate' => '15']] as $amounts) {
            try {
                (new ZatcaInvoiceArithmetic)->assertNoAdjustments($amounts);
                self::fail('Unmapped adjustment passed.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('Unsupported fiscal adjustment', $exception->getMessage());
            }
        }
    }

    public function test_engine_revalidates_frozen_snapshot_before_building_or_signing(): void
    {
        $document = new ZatcaDocument;
        $document->snapshot = ['lines' => [$this->line()], 'totals' => ['grand_total' => '115.01', 'vat_total' => '15.00']];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('exactly match');
        (new ReflectionMethod(CorecaveZatcaEngine::class, 'buildInvoice'))
            ->invoke(new CorecaveZatcaEngine, $document, new ZatcaEgsUnit);
    }

    public function test_snapshot_cannot_hide_offsetting_legacy_adjustments(): void
    {
        $sale = new \App\Models\Sale;
        $sale->setRawAttributes(['order_discount' => 10, 'shipping_cost' => 10]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported fiscal adjustment');
        // Fails before relationships/DB are accessed, even with unchanged grand total.
        (new ZatcaSaleSnapshotFactory)->make($sale);
    }

    public function test_rounding_errors_in_different_categories_cannot_cancel_each_other(): void
    {
        $lines = array_merge(array_fill(0, 2, $this->line(['taxable_amount' => '0.04', 'vat_amount' => '0.01', 'line_total' => '0.05'])),
            array_fill(0, 2, $this->line(['taxable_amount' => '0.09', 'vat_amount' => '0', 'line_total' => '0.09', 'vat_rate' => '5'])));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('category-level');
        (new ZatcaInvoiceArithmetic)->assertUnadjusted($lines, '0.28', '0.02');
    }
}
