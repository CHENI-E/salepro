<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use Illuminate\Container\Container;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Facade;
use Modules\ZatcaIntegrationKsa\Contracts\ZatcaEngine;
use Modules\ZatcaIntegrationKsa\Entities\ZatcaEgsUnit;
use Modules\ZatcaIntegrationKsa\Http\Controllers\ZatcaController;
use Modules\ZatcaIntegrationKsa\Services\{ZatcaComplianceRequirements as Requirements, ZatcaDocumentService, ZatcaEgsLifecycleService};
use PHPUnit\Framework\TestCase;

/** Controller behavior with a fake engine and in-memory models. No HTTP or DB. */
class ZatcaOnboardingControllerTest extends TestCase
{
    private $previousContainer;
    private $previousFacade;
    private ZatcaEngine $engine;
    private ZatcaController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->previousFacade = Facade::getFacadeApplication();
        $app = new Container;
        Container::setInstance($app);
        Facade::setFacadeApplication($app);
        $auth = \Mockery::mock(\Illuminate\Contracts\Auth\Factory::class);
        $auth->shouldReceive('user')->andReturn(new class {
            public function can($permission): bool { return true; }
        });
        $app->instance(\Illuminate\Contracts\Auth\Factory::class, $auth);
        $app->instance('date', new \Illuminate\Support\DateFactory);
        $app->instance('redirect', new class {
            public function back(...$arguments): RedirectResponse
            {
                return new class('/previous') extends RedirectResponse {
                    public array $flashes = [];
                    public function with($key, $value = null) { $this->flashes[$key] = $value; return $this; }
                };
            }
        });
        $app->instance(\Illuminate\Contracts\Debug\ExceptionHandler::class,
            $this->createStub(\Illuminate\Contracts\Debug\ExceptionHandler::class));
        $this->engine = $this->createMock(ZatcaEngine::class);
        $this->controller = new ZatcaController($this->engine,
            $this->createStub(ZatcaDocumentService::class), $this->createStub(ZatcaEgsLifecycleService::class));
    }

    protected function tearDown(): void
    {
        \Mockery::close();
        Facade::clearResolvedInstance('date');
        Facade::setFacadeApplication($this->previousFacade);
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    private function checks(string $map, bool $duplicate = false): array
    {
        $checks = [];
        foreach (Requirements::samples($map) as [$name]) {
            $document = match ($name) {
                'standard_invoice' => 'STANDARD', 'simplified_invoice' => 'SIMPLIFIED', default => strtoupper($name),
            };
            $checks[$name] = $duplicate
                ? ['passed' => false, 'status' => 'HTTP_406', 'errors' => [['code' => 'Submitted before',
                    'message' => 'Compliance check already completed for '.$document.'.']]]
                : ['passed' => true, 'status' => 'PASS', 'errors' => []];
        }
        return $checks;
    }

    private function egs(string $map = '0100', ?array $checks = null): ZatcaEgsUnit
    {
        $egs = new class extends ZatcaEgsUnit {
            public bool $ready = false;
            public array $writes = [];
            public function isProductionReady(): bool { return $this->ready; }
            public function getDateFormat() { return 'Y-m-d H:i:s'; }
            public function update(array $attributes = [], array $options = []) { $this->writes[] = $attributes; return true; }
        };
        $egs->setRawAttributes(['invoice_types' => $map, 'environment' => 'simulation',
            'compliance_passed_at' => '2026-10-01 00:00:00',
            'compliance_checks' => json_encode($checks ?? $this->checks($map)), 'is_active' => false]);
        return $egs;
    }

    public function test_required_b2c_checks_allow_operational_request_without_activation(): void
    {
        $egs = $this->egs();
        $this->engine->expects(self::once())->method('requestProductionCsid')->with($egs)
            ->willReturn(['binarySecurityToken' => 'FAKE-CERT', 'secret' => 'FAKE-SECRET']);
        $response = $this->controller->production($egs);
        self::assertArrayHasKey('message', $response->flashes);
        self::assertSame('production_ready', $egs->writes[0]['status']);
        self::assertArrayNotHasKey('is_active', $egs->writes[0]);
        self::assertArrayNotHasKey('activation_at', $egs->writes[0]);
        self::assertSame($egs->compliance_checks, $egs->writes[0]['compliance_checks']);
    }

    public function test_a_pass_timestamp_cannot_hide_missing_failed_or_wrong_map_results(): void
    {
        $partial = $this->checks('0100');
        unset($partial['simplified_credit_note']);
        $invalid = $this->checks('0100');
        $invalid['simplified_invoice']['errors'] = [['code' => 'INVALID']];
        $this->engine->expects(self::never())->method('requestProductionCsid');
        foreach ([$this->egs('0100', $partial), $this->egs('0100', $invalid),
            $this->egs('1100', $this->checks('0100'))] as $egs) {
            $response = $this->controller->production($egs);
            self::assertArrayHasKey('not_permitted', $response->flashes);
            self::assertSame([], $egs->writes);
        }
    }

    public function test_duplicate_completion_is_confirmed_only_after_successful_engine_response(): void
    {
        $egs = $this->egs('0100', $this->checks('0100', true));
        $egs->setRawAttributes(array_replace($egs->getAttributes(), ['compliance_passed_at' => null]));
        $this->engine->expects(self::once())->method('requestProductionCsid')->willReturnCallback(function () use ($egs) {
            self::assertFalse(Requirements::passed('0100', $egs->compliance_checks));
            self::assertSame([], $egs->writes);
            return ['binarySecurityToken' => 'FAKE-CERT', 'secret' => 'FAKE-SECRET'];
        });
        $response = $this->controller->production($egs);
        self::assertArrayHasKey('message', $response->flashes);
        self::assertTrue(Requirements::passed('0100', $egs->writes[0]['compliance_checks']));
        self::assertNotNull($egs->writes[0]['compliance_passed_at']);
    }

    public function test_failed_operational_request_never_marks_duplicate_checks_passed(): void
    {
        $egs = $this->egs('0100', $this->checks('0100', true));
        $before = $egs->getAttributes();
        $this->engine->expects(self::once())->method('requestProductionCsid')->willThrowException(new \RuntimeException('Fixture API failure'));
        $response = $this->controller->production($egs);
        self::assertArrayHasKey('not_permitted', $response->flashes);
        self::assertSame([['last_error' => 'Fixture API failure']], $egs->writes);
        self::assertSame($before, $egs->getAttributes());
    }

    public function test_ready_egs_never_requests_credentials_or_overwrites_existing_checks(): void
    {
        $egs = $this->egs();
        $egs->ready = true;
        $this->engine->expects(self::never())->method('requestProductionCsid');
        $this->engine->expects(self::never())->method('runComplianceChecks');
        self::assertArrayHasKey('message', $this->controller->production($egs)->flashes);
        self::assertArrayHasKey('not_permitted', $this->controller->complianceChecks($egs)->flashes);
        self::assertSame([], $egs->writes);
    }
}
