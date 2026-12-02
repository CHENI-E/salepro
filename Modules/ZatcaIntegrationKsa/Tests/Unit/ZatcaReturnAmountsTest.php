<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use Modules\ZatcaIntegrationKsa\Services\ZatcaReturnAmounts;
use PHPUnit\Framework\TestCase;

class ZatcaReturnAmountsTest extends TestCase
{
    private $previousApp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousApp = Facade::getFacadeApplication();
        $app = new Container;
        $app->instance('validator', new Factory(new Translator(new ArrayLoader, 'en')));
        Facade::clearResolvedInstance('validator');
        Facade::setFacadeApplication($app);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstance('validator');
        Facade::setFacadeApplication($this->previousApp);
        parent::tearDown();
    }

    private function snapshot(): array
    {
        return ['lines' => [['source_line_id' => 7, 'quantity' => 1, 'taxable_amount' => 100,
            'vat_rate' => 15, 'vat_amount' => 15, 'line_total' => 115, 'salepro_discount' => 10]]];
    }

    private function data(): array
    {
        return ['product_sale_id' => [7], 'product_id' => [154], 'qty' => ['0.5'],
            'tax_rate' => ['15'], 'tax' => ['7.50'], 'subtotal' => ['57.50'],
            'net_unit_price' => [999], 'grand_total' => 999, 'total_tax' => 999, 'refund' => 0];
    }

    public function test_partial_return_uses_fiscal_values_and_replaces_client_header_amounts(): void
    {
        $result = (new ZatcaReturnAmounts)->prepare($this->data(), $this->snapshot());
        self::assertSame('57.50', $result['grand_total']);
        self::assertSame('7.50', $result['total_tax']);
        self::assertSame('100.000000', $result['net_unit_price'][0]);
        self::assertSame('5.00', $result['discount'][0]);
        self::assertSame('0.500000', $result['total_qty']);
    }

    public function test_tampered_price_vat_or_rate_is_rejected_before_persistence(): void
    {
        foreach (['subtotal', 'tax', 'tax_rate'] as $field) {
            $data = $this->data();
            $data[$field][0] = 999;
            try {
                (new ZatcaReturnAmounts)->prepare($data, $this->snapshot());
                self::fail('Tampered monetary field accepted');
            } catch (ValidationException $e) {
                self::assertArrayHasKey($field.'.0', $e->errors());
            }
        }
    }

    public function test_excess_refund_is_blocked_but_equal_refund_passes(): void
    {
        $data = $this->data();
        $data['refund'] = 1;
        $data['refund_amount'] = '57.50';
        self::assertSame('57.50', (new ZatcaReturnAmounts)->prepare($data, $this->snapshot())['grand_total']);
        $data['refund_amount'] = '57.51';
        $this->expectException(ValidationException::class);
        (new ZatcaReturnAmounts)->prepare($data, $this->snapshot());
    }

    public function test_unknown_duplicate_extra_and_over_quantity_lines_are_rejected(): void
    {
        foreach ([['product_sale_id' => [99]], ['product_sale_id' => [7, 7]],
            ['product_id' => [154, 155]], ['qty' => [2]], ['qty' => ['NaN']]] as $override) {
            try {
                (new ZatcaReturnAmounts)->prepare(array_replace($this->data(), $override), $this->snapshot());
                self::fail('Invalid line input accepted');
            } catch (ValidationException $e) {
                self::assertNotEmpty($e->errors());
            }
        }
    }

    public function test_document_adjustments_are_not_silently_lost_on_returns(): void
    {
        $snapshot = $this->snapshot();
        $snapshot['document_adjustments'] = [['kind' => 'allowance', 'amount' => '10']];
        $this->expectException(ValidationException::class);
        (new ZatcaReturnAmounts)->prepare($this->data(), $snapshot);
    }

    public function test_second_half_return_reconciles_to_full_original_amount(): void
    {
        $credits = [7 => ['qty' => '0.5', 'total' => '57.50', 'tax' => '7.50']];
        self::assertSame('57.50', (new ZatcaReturnAmounts)->prepare($this->data(), $this->snapshot(), $credits)['grand_total']);
        $credits[7]['total'] = '58.00';
        $this->expectException(ValidationException::class);
        (new ZatcaReturnAmounts)->prepare($this->data(), $this->snapshot(), $credits);
    }

    public function test_fractional_rounding_cannot_over_credit_the_original(): void
    {
        $snapshot = ['lines' => [['source_line_id' => 7, 'quantity' => 3, 'taxable_amount' => 0.02,
            'vat_rate' => 15, 'vat_amount' => 0, 'line_total' => 0.02]]];
        $data = $this->data();
        $data['qty'] = [1]; $data['tax'] = [0]; $data['subtotal'] = ['0.01'];
        $this->expectException(ValidationException::class);
        (new ZatcaReturnAmounts)->prepare($data, $snapshot, [7 => ['qty' => '2', 'total' => '0.02', 'tax' => '0']]);
    }

    public function test_ordinary_inclusive_sale_preview_matches_strict_save_without_creating_a_pricing_plan(): void
    {
        $snapshot = ['lines' => [['source_line_id' => 7, 'quantity' => 1, 'taxable_amount' => '2.17',
            'vat_rate' => 15, 'vat_amount' => '0.33', 'line_total' => '2.50']]];
        $selection = ['product_sale_id' => [7], 'product_id' => [154], 'qty' => ['1']];
        $preview = (new ZatcaReturnAmounts)->prepare($selection, $snapshot, [], true);
        self::assertSame('2.50', $preview['grand_total']);
        self::assertSame('0.33', $preview['total_tax']);
        self::assertSame('2.170000', $preview['_zatca_return_preview']['lines'][0]['unit_price']);
        self::assertSame('7', $preview['_zatca_return_preview']['lines'][0]['source_line_id']);
        self::assertArrayNotHasKey('_zatca_return_plan', $preview);
        unset($preview['_zatca_return_preview']);
        $saved = (new ZatcaReturnAmounts)->prepare($preview, $snapshot);
        self::assertSame($preview, $saved);
        self::assertEmpty($saved['refund'] ?? null);
    }

    public function test_preview_checks_previous_credits_and_never_unlocks_rounding_or_adjustments(): void
    {
        foreach ([['snapshot' => $this->snapshot(), 'history' => [7 => ['qty' => '1', 'total' => '115.00', 'tax' => '15.00']]],
            ['snapshot' => array_merge($this->snapshot(), ['document_adjustments' => [['kind' => 'allowance']]]), 'history' => []]] as $case) {
            try {
                (new ZatcaReturnAmounts)->prepare($this->data(), $case['snapshot'], $case['history'], true);
                self::fail('Unsafe preview was accepted.');
            } catch (ValidationException $exception) { self::assertNotEmpty($exception->errors()); }
        }
    }
}
