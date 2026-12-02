<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MySqlConnection;
use Mockery;
use Modules\ZatcaIntegrationKsa\Services\ZatcaModeService;
use PHPUnit\Framework\TestCase;

class ZatcaTenantModeTest extends TestCase
{
    public function test_same_service_reads_current_tenant_and_updated_mode_without_shared_cache(): void
    {
        $previous = Model::getConnectionResolver();
        $tenant = 'a';
        $rows = ['a' => [(object) ['zatca_mode' => 'phase2', 'is_zatca' => 1]],
            'b' => [(object) ['zatca_mode' => 'disabled', 'is_zatca' => 0]]];
        $connections = [];
        foreach (['a', 'b'] as $name) {
            $connection = new class(
                static fn () => throw new \LogicException('Test must never connect to a real database.'),
                'isolated_fixture_'.$name, '', [],
            ) extends MySqlConnection {
                public \Closure $fixture;
                public function select($query, $bindings = [], $useReadPdo = true)
                {
                    if (! str_contains($query, 'general_settings')) {
                        throw new \LogicException('Unexpected fixture query.');
                    }
                    return ($this->fixture)();
                }
            };
            $connection->fixture = function () use (&$rows, $name) { return $rows[$name]; };
            $connections[$name] = $connection;
        }
        $resolver = Mockery::mock(ConnectionResolverInterface::class);
        $resolver->shouldReceive('connection')->andReturnUsing(function () use (&$tenant, $connections) { return $connections[$tenant]; });
        Model::setConnectionResolver($resolver);
        try {
            $service = new ZatcaModeService;
            self::assertTrue($service->isPhase2());
            $tenant = 'b';
            self::assertSame('disabled', $service->current());
            $rows['b'] = [(object) ['zatca_mode' => 'phase1', 'is_zatca' => 1]];
            self::assertSame('phase1', $service->current());
            $tenant = 'a';
            self::assertTrue($service->isPhase2());
            $rows['a'] = [];
            self::assertSame('disabled', $service->current());
        } finally {
            if ($previous) { Model::setConnectionResolver($previous); } else { Model::unsetConnectionResolver(); }
            Mockery::close();
        }
    }
}
