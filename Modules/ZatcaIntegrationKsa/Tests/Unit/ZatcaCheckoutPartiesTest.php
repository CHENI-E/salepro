<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use App\Exceptions\SaleValidationException;
use Illuminate\Container\Container;
use Illuminate\Config\Repository;
use Modules\ZatcaIntegrationKsa\Services\ZatcaSalePreflight;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** Query doubles only: no database, application boot, HTTP or real credentials. */
class ZatcaCheckoutPartiesTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_checkout_rechecks_customer_certificate_and_operational_state_before_save(): void
    {
        $app = new Container;
        Container::setInstance($app);
        $app->instance('config', new Repository(['zatcaintegrationksa' => ['production_enabled' => true]]));
        $buyer = new class {
            public array $attributes = ['name' => 'Fixture Business', 'tax_no' => '310122393500003',
                'zatca_registration_scheme' => 'CRN', 'zatca_registration_number' => '1010010000',
                'address' => 'Test Street', 'zatca_building_number' => '1234', 'zatca_district' => 'Test District',
                'city' => 'Riyadh', 'postal_code' => '12214', 'country' => 'SA'];
            public function getAttributes(): array { return $this->attributes; }
        };
        $egs = new class {
            public string $environment = 'production';
            public string $invoice_types = '0100';
            public bool $operational = true;
            public function isOperational(): bool { return $this->operational; }
        };
        $customerQuery = \Mockery::mock();
        $customerQuery->shouldReceive('whereKey')->with(7)->andReturnSelf();
        $customerQuery->shouldReceive('lockForUpdate')->andReturnSelf();
        $customerQuery->shouldReceive('first')->andReturn($buyer);
        \Mockery::mock('alias:App\\Models\\Customer')->shouldReceive('query')->andReturn($customerQuery);
        $egsQuery = \Mockery::mock();
        $egsQuery->shouldReceive('where')->with('warehouse_id', 3)->andReturnSelf();
        $egsQuery->shouldReceive('where')->with('is_active', true)->andReturnSelf();
        $egsQuery->shouldReceive('lockForUpdate')->andReturnSelf();
        $egsQuery->shouldReceive('first')->andReturn($egs);
        \Mockery::mock('alias:Modules\\ZatcaIntegrationKsa\\Entities\\ZatcaEgsUnit')->shouldReceive('query')->andReturn($egsQuery);
        $input = ['sale_status' => 1, 'customer_id' => 7, 'warehouse_id' => 3];
        $preflight = new ZatcaSalePreflight;
        try {
            $preflight->validateParties($input);
            self::fail('B2C-only certificate accepted a B2B checkout.');
        } catch (SaleValidationException $exception) {
            self::assertSame('warehouse_id', $exception->getField());
            self::assertStringContainsString('standard B2B', $exception->getMessage());
        }
        $egs->invoice_types = '1100';
        $preflight->validateParties($input);
        $this->addToAssertionCount(1);
        $buyer->attributes['tax_no'] = null;
        $egs->invoice_types = '0100';
        $preflight->validateParties($input);
        $this->addToAssertionCount(1);
        $egs->operational = false;
        try {
            $preflight->validateParties($input);
            self::fail('Inactive EGS accepted.');
        } catch (SaleValidationException $exception) { self::assertSame('warehouse_id', $exception->getField()); }
        $egs->operational = true;
        config(['zatcaintegrationksa.production_enabled' => false]);
        try {
            $preflight->validateParties($input);
            self::fail('Disabled Production gate accepted.');
        } catch (SaleValidationException $exception) { self::assertSame('warehouse_id', $exception->getField()); }
        $buyer->attributes['tax_no'] = 'invalid';
        try {
            $preflight->validateParties($input);
            self::fail('Invalid VAT downgraded to B2C.');
        } catch (SaleValidationException $exception) { self::assertSame('customer_id', $exception->getField()); }
        // Drafts do not issue fiscal documents or require operational credentials.
        $preflight->validateParties(['sale_status' => 3]);
        $this->addToAssertionCount(1);
        \Mockery::close();
    }
}
