<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use App\Models\Sale;
use Illuminate\Container\Container;
use Illuminate\Config\Repository;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\{ArrayLoader, Translator};
use Illuminate\Validation\{Factory, ValidationException};
use Modules\ZatcaIntegrationKsa\Services\{ZatcaModeService, ZatcaReturnPreflight};
use PHPUnit\Framework\Attributes\{PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;

/** Exercises locked ordinary-return preparation with in-memory query doubles. */
class ZatcaOrdinaryReturnPreviewTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_preview_uses_original_amounts_checks_history_and_computes_full_return_status(): void
    {
        $app = new Container;
        Container::setInstance($app);
        Facade::setFacadeApplication($app);
        $app->instance('config', new Repository(['database' => ['default' => 'fixture'],
            'zatcaintegrationksa' => ['production_enabled' => true]]));
        $app->instance('validator', new Factory(new Translator(new ArrayLoader, 'en')));
        $mode = \Mockery::mock(ZatcaModeService::class);
        $mode->shouldReceive('isPhase2')->andReturnTrue();
        $app->instance(ZatcaModeService::class, $mode);
        $connection = \Mockery::mock(\Illuminate\Database\Connection::class);
        $connection->shouldReceive('transactionLevel')->andReturn(1);
        $connection->shouldReceive('getName')->andReturn('fixture');
        $sale = \Mockery::mock(Sale::class)->makePartial();
        $sale->setRawAttributes(['id' => 14, 'warehouse_id' => 3]);
        $sale->shouldReceive('getConnection')->andReturn($connection);
        $snapshot = ['lines' => [['source_line_id' => 14, 'quantity' => 1, 'taxable_amount' => '2.17',
            'vat_amount' => '0.33', 'vat_rate' => 15, 'line_total' => '2.50']]];
        $original = (object) ['environment' => 'production', 'snapshot' => $snapshot];
        $documentQuery = \Mockery::mock();
        $documentQuery->shouldReceive('where', 'whereIn', 'latest')->andReturnSelf();
        $documentQuery->shouldReceive('first')->andReturn($original);
        \Mockery::mock('alias:Modules\\ZatcaIntegrationKsa\\Entities\\ZatcaDocument')->shouldReceive('query')->andReturn($documentQuery);
        $egs = new class {
            public string $environment = 'production';
            public function isOperational(): bool { return true; }
        };
        $egsQuery = \Mockery::mock();
        $egsQuery->shouldReceive('where')->andReturnSelf();
        $egsQuery->shouldReceive('first')->andReturn($egs);
        \Mockery::mock('alias:Modules\\ZatcaIntegrationKsa\\Entities\\ZatcaEgsUnit')->shouldReceive('query')->andReturn($egsQuery);
        $first = (object) ['id' => 14, 'product_id' => 581, 'qty' => '1', 'return_qty' => '0'];
        $other = (object) ['id' => 15, 'product_id' => 582, 'qty' => '1', 'return_qty' => '0'];
        $sourceQuery = \Mockery::mock();
        $sourceQuery->shouldReceive('where', 'orderBy', 'lockForUpdate')->andReturnSelf();
        $sourceQuery->shouldReceive('get')->andReturn(collect([$first, $other]));
        \Mockery::mock('alias:App\\Models\\Product_Sale')->shouldReceive('query')->andReturn($sourceQuery);
        $returnsQuery = \Mockery::mock();
        $returnsQuery->shouldReceive('where', 'orderBy', 'lockForUpdate')->andReturnSelf();
        $returnsQuery->shouldReceive('pluck')->andReturn(collect([99]));
        \Mockery::mock('alias:App\\Models\\Returns')->shouldReceive('query')->andReturn($returnsQuery);
        $history = collect();
        $historyQuery = \Mockery::mock();
        $historyQuery->shouldReceive('whereIn', 'orderBy', 'lockForUpdate')->andReturnSelf();
        $historyQuery->shouldReceive('get')->andReturn($history);
        \Mockery::mock('alias:App\\Models\\ProductReturn')->shouldReceive('query')->andReturn($historyQuery);
        $selection = ['product_sale_id' => [14], 'product_id' => [581], 'qty' => ['1']];
        $preview = (new ZatcaReturnPreflight)->prepare($sale, $selection, true);
        self::assertSame('2.50', $preview['grand_total']);
        self::assertSame('0.33', $preview['total_tax']);
        self::assertSame(0, $preview['change_sale_status'], 'An unselected original line remains.');
        self::assertArrayNotHasKey('_zatca_return_plan', $preview);
        $other->return_qty = '1';
        $preview = (new ZatcaReturnPreflight)->prepare($sale, $selection, true);
        self::assertSame(1, $preview['change_sale_status']);
        unset($preview['_zatca_return_preview']);
        self::assertSame($preview, (new ZatcaReturnPreflight)->prepare($sale, $preview));
        // A concurrent/historical credit must invalidate a new preview.
        $history->push((object) ['product_sale_id' => 14, 'qty' => '1', 'total' => '2.50', 'tax' => '0.33']);
        try {
            (new ZatcaReturnPreflight)->prepare($sale, $selection, true);
            self::fail('Historical full credit was ignored.');
        } catch (ValidationException $exception) { self::assertNotEmpty($exception->errors()); }
        $egs->environment = 'simulation';
        try {
            (new ZatcaReturnPreflight)->prepare($sale, $selection, true);
            self::fail('Mixed environment return was accepted.');
        } catch (ValidationException $exception) { self::assertStringContainsString('same environment', $exception->getMessage()); }
        \Mockery::close();
    }
}
