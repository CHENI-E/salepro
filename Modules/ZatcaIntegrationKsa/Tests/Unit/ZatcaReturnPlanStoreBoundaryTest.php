<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use App\Models\{Sale, Returns};
use Illuminate\Database\Connection;
use Modules\ZatcaIntegrationKsa\Services\ZatcaReturnPlanStore;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ZatcaReturnPlanStoreBoundaryTest extends TestCase
{
    public function test_prepare_and_save_refuse_calls_without_source_transaction_before_queries(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('transactionLevel')->willReturn(0);
        $connection->expects(self::never())->method('table');
        $sale = new class extends Sale {
            public Connection $testConnection;
            public function getConnection() { return $this->testConnection; }
        };
        $return = new class extends Returns {
            public Connection $testConnection;
            public function getConnection() { return $this->testConnection; }
        };
        $sale->testConnection = $return->testConnection = $connection;
        $store = new ZatcaReturnPlanStore;
        foreach ([fn () => $store->prepare($sale, []), fn () => $store->save($return, [])] as $call) {
            try { $call(); self::fail('Untransactional fiscal plan access passed.'); }
            catch (RuntimeException $exception) { self::assertStringContainsString('sale/return transaction', $exception->getMessage()); }
        }
    }
}
