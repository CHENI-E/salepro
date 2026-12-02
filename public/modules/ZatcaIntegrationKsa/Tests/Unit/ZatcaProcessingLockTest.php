<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Config\Repository as Config;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Mockery;
use Modules\ZatcaIntegrationKsa\Services\ZatcaProcessingLock;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ZatcaProcessingLockTest extends TestCase
{
    public function test_keys_separate_tenants_and_warehouses(): void
    {
        self::assertNotSame(ZatcaProcessingLock::key('tenant-a', 1), ZatcaProcessingLock::key('tenant-b', 1));
        self::assertNotSame(ZatcaProcessingLock::key('tenant-a', 1), ZatcaProcessingLock::key('tenant-a', 2));
        self::assertSame(ZatcaProcessingLock::key('tenant-a', 1), ZatcaProcessingLock::key('tenant-a', 1));
    }

    public function test_array_store_is_rejected_even_when_it_supports_lock_api(): void
    {
        $this->withCacheStore(new ArrayStore, function (): void {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('array/null caches are unsafe');
            (new ZatcaProcessingLock)->forWarehouse('tenant', 1);
        });
    }

    public function test_persistent_store_is_selected_independently_of_default_array_cache(): void
    {
        $lock = Mockery::mock(Lock::class);
        $store = Mockery::mock(Store::class, LockProvider::class);
        $store->shouldReceive('lock')->once()->with(ZatcaProcessingLock::key('tenant', 1), 180)->andReturn($lock);
        $this->withCacheStore($store, function () use ($lock): void {
            self::assertSame($lock, (new ZatcaProcessingLock)->forWarehouse('tenant', 1));
        });
    }

    private function withCacheStore(Store $store, callable $assertion): void
    {
        $previous = Container::getInstance();
        $previousFacadeApp = Facade::getFacadeApplication();
        $container = new Container;
        $container->instance('config', new Config(['cache' => ['default' => 'array'], 'zatcaintegrationksa' => ['processing_lock_store' => 'file']]));
        Container::setInstance($container);
        Facade::setFacadeApplication($container);
        $manager = Mockery::mock();
        $manager->shouldReceive('store')->once()->with('file')->andReturn(new Repository($store));
        Cache::swap($manager);
        try {
            $assertion();
        } finally {
            Facade::clearResolvedInstance('cache');
            Facade::setFacadeApplication($previousFacadeApp);
            Container::setInstance($previous);
            Mockery::close();
        }
    }
}
