<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use Corecave\Zatca\Exceptions\ApiException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Mockery;
use Modules\ZatcaIntegrationKsa\Contracts\ZatcaEngine;
use Modules\ZatcaIntegrationKsa\Entities\ZatcaDocument;
use Modules\ZatcaIntegrationKsa\Entities\ZatcaEgsUnit;
use Modules\ZatcaIntegrationKsa\Services\ZatcaDocumentService;
use Modules\ZatcaIntegrationKsa\Services\ZatcaModeService;
use Modules\ZatcaIntegrationKsa\Services\ZatcaSaleSnapshotFactory;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ZatcaRetryAndTotalsTest extends TestCase
{
    public function test_signing_failure_consumes_an_attempt_without_sending_or_changing_identity(): void
    {
        $previous = Container::getInstance();
        $container = new Container;
        $handler = Mockery::mock(ExceptionHandler::class);
        $handler->shouldReceive('report')->twice();
        $container->instance(ExceptionHandler::class, $handler);
        Container::setInstance($container);
        try {
            $document = new InMemoryFiscalDocument;
            $document->setRawAttributes(['status' => 'pending', 'attempts' => 0, 'uuid' => 'unchanged', 'icv' => 7,
                'previous_hash' => 'unchanged-predecessor', 'signed_xml' => null]);
            $document->setRelation('egsUnit', new InMemoryEgsUnit);
            $engine = Mockery::mock(ZatcaEngine::class);
            $engine->shouldReceive('signDocument')->twice()->andThrow(new RuntimeException('Synthetic signing failure'));
            $engine->shouldNotReceive('submitDocument');
            $service = new ZatcaDocumentService(new ZatcaModeService, new ZatcaSaleSnapshotFactory, $engine);
            $service->submit($document);
            $service->submit($document);
            self::assertSame(2, $document->attempts);
            self::assertSame('retryable_failure', $document->status);
            self::assertSame('unchanged', $document->uuid);
            self::assertSame('unchanged-predecessor', $document->previous_hash);
            self::assertSame(7, $document->icv);
            self::assertNull($document->invoice_hash);
            self::assertNull($document->submitted_at);
        } finally {
            Container::setInstance($previous);
            Mockery::close();
        }
    }

    public function test_timeout_retry_preserves_fiscal_identity_and_accepted_is_not_resubmitted(): void
    {
        $previous = Container::getInstance();
        $container = new Container;
        $handler = Mockery::mock(ExceptionHandler::class);
        $handler->shouldReceive('report')->once();
        $container->instance(ExceptionHandler::class, $handler);
        Container::setInstance($container);
        try {
            $document = new InMemoryFiscalDocument;
            $document->setRawAttributes([
                'status' => 'signed', 'invoice_subtype' => 'standard', 'attempts' => 0,
                'uuid' => 'test-uuid', 'icv' => 7, 'invoice_hash' => 'fixed-hash',
                'signed_xml' => '<Invoice/>', 'qr_code' => null,
            ]);
            $document->setRelation('egsUnit', new InMemoryEgsUnit);
            $engine = Mockery::mock(ZatcaEngine::class);
            $engine->shouldReceive('signDocument')->never();
            $engine->shouldReceive('submitDocument')->once()->ordered()->andThrow(ApiException::timeout());
            $engine->shouldReceive('submitDocument')->once()->ordered()->andReturn([
                'accepted' => true, 'status' => 'cleared', 'response' => ['clearanceStatus' => 'CLEARED'],
                'signed_xml' => '<Invoice/>', 'cleared_xml' => '<Cleared/>', 'qr_code' => 'qr',
                'warnings' => [], 'errors' => [],
            ]);
            $service = new ZatcaDocumentService(new ZatcaModeService, new ZatcaSaleSnapshotFactory, $engine);
            self::assertSame('retryable_failure', $service->submit($document)->status);
            self::assertSame(1, $document->attempts);
            self::assertSame('cleared', $service->submit($document)->status);
            $service->submit($document);
            self::assertSame(2, $document->attempts);
            self::assertSame('test-uuid', $document->uuid);
            self::assertSame(7, $document->icv);
            self::assertSame('fixed-hash', $document->invoice_hash);
            self::assertNull($document->last_error);
        } finally {
            Container::setInstance($previous);
            Mockery::close();
        }
    }

    public function test_validation_rejection_is_not_automatically_retried(): void
    {
        $previous = Container::getInstance();
        $container = new Container;
        $handler = Mockery::mock(ExceptionHandler::class);
        $handler->shouldReceive('report')->once();
        $container->instance(ExceptionHandler::class, $handler);
        Container::setInstance($container);
        try {
            $document = new InMemoryFiscalDocument;
            $document->setRawAttributes(['status' => 'signed', 'attempts' => 0, 'signed_xml' => '<Invoice/>']);
            $document->setRelation('egsUnit', new InMemoryEgsUnit);
            $engine = Mockery::mock(ZatcaEngine::class);
            $engine->shouldReceive('submitDocument')->once()->andThrow(new ApiException('Validation failed', 400));
            $service = new ZatcaDocumentService(new ZatcaModeService, new ZatcaSaleSnapshotFactory, $engine);
            self::assertSame('rejected', $service->submit($document)->status);
            $service->submit($document);
            self::assertSame(1, $document->attempts);
        } finally {
            Container::setInstance($previous);
            Mockery::close();
        }
    }

    public function test_multi_line_and_rounded_totals_pass_but_unmapped_charges_are_blocked(): void
    {
        $method = new \ReflectionMethod(ZatcaSaleSnapshotFactory::class, 'assertTotalsMatch');
        $factory = new ZatcaSaleSnapshotFactory;
        $lines = [
            ['source_line_id' => 1, 'quantity' => 1, 'taxable_amount' => 90, 'vat_amount' => 13.50, 'vat_rate' => 15, 'line_total' => 103.50],
            ['source_line_id' => 2, 'quantity' => 1, 'taxable_amount' => 33.33, 'vat_amount' => 5, 'vat_rate' => 15, 'line_total' => 38.33],
        ];
        $method->invoke($factory, $lines, 141.83, 18.50, 'sale');
        self::assertTrue(true);
        foreach ([151.83, 131.83] as $grandTotal) {
            try {
                $method->invoke($factory, $lines, $grandTotal, 18.50, 'sale');
                self::fail('Unmapped order charge/discount was accepted');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('must exactly match', $exception->getMessage());
            }
        }
    }
}

/** Isolated state machine fixture: no database, network or real credentials. */
class InMemoryFiscalDocument extends ZatcaDocument
{
    protected $guarded = [];
    public function update(array $attributes = [], array $options = []) { $this->fill($attributes); return true; }
    public function refresh() { return $this; }
    public function fresh($with = []) { return $this; }
    public function increment($column, $amount = 1, array $extra = []) { $this->$column += $amount; return 1; }
    public function getDateFormat() { return 'Y-m-d H:i:s'; }
}

class InMemoryEgsUnit extends ZatcaEgsUnit
{
    public function fresh($with = []) { return $this; }
}
