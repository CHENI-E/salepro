<?php

namespace Modules\AIAssistant\Tests\Unit\Insights;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\AIAssistant\DTO\InsightSeverity;
use Modules\AIAssistant\Security\AssistantAccessContext;
use Modules\AIAssistant\Services\Insights\Evaluators\Sales\SalesPeriodComparisonEvaluator;
use Tests\TestCase;

class SalesPeriodComparisonEvaluatorTest extends TestCase
{
    use DatabaseTransactions;

    protected SalesPeriodComparisonEvaluator $evaluator;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement("SET SESSION sql_mode=''");
        $this->evaluator = app(SalesPeriodComparisonEvaluator::class);

        DB::table('warehouses')->updateOrInsert(
            ['id' => 1],
            ['name' => 'Main Warehouse', 'address' => 'Addr 1', 'is_active' => true]
        );
        DB::table('warehouses')->updateOrInsert(
            ['id' => 2],
            ['name' => 'Secondary Warehouse', 'address' => 'Addr 2', 'is_active' => true]
        );
    }

    private function createContext(bool $isRestricted = false, array $warehouseIds = []): AssistantAccessContext
    {
        return new AssistantAccessContext(
            user: null,
            tenantId: null,
            warehouseClassification: $isRestricted ? 'warehouse_restricted' : 'all_warehouses',
            isGlobalWarehouseAccess: !$isRestricted,
            isRestrictedWarehouseAccess: $isRestricted,
            allowedWarehouseIds: $warehouseIds,
            isPortalUser: false,
            portalCustomerId: null,
            ownUserId: null,
            pageContext: []
        );
    }

    private function createSale(float $grandTotal, Carbon $date, int $warehouseId = 1): int
    {
        $customer = DB::table('customers')->first();
        $customerId = $customer ? $customer->id : DB::table('customers')->insertGetId([
            'name' => 'Customer ' . uniqid(),
            'customer_group_id' => 1,
            'phone_number' => '1234567890',
            'is_active' => true,
        ]);

        return DB::table('sales')->insertGetId([
            'reference_no' => 'sr-' . uniqid(),
            'user_id' => 1,
            'customer_id' => $customerId,
            'warehouse_id' => $warehouseId,
            'item' => 1,
            'total_qty' => 1,
            'total_discount' => 0,
            'total_tax' => 0,
            'total_price' => $grandTotal,
            'grand_total' => $grandTotal,
            'order_tax_rate' => 0,
            'order_tax' => 0,
            'order_discount' => 0,
            'coupon_id' => null,
            'coupon_discount' => 0,
            'shipping_cost' => 0,
            'sale_status' => 1,
            'payment_status' => 4,
            'paid_amount' => $grandTotal,
            'created_at' => $date,
            'updated_at' => $date,
        ]);
    }

    public function test_detects_sales_decline_and_flags_warning(): void
    {
        $whId = DB::table('warehouses')->insertGetId([
            'name' => 'Decline Warehouse ' . uniqid(),
            'address' => 'Addr',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 7-day period comparison:
        // Current: last 7 days (days 0 to 6 ago) -> $1,000
        // Previous: preceding 7 days (days 7 to 13 ago) -> $5,000
        // Decline: -80% >= 30% -> WARNING
        $this->createSale(1000, Carbon::now()->subDays(2), warehouseId: $whId);
        $this->createSale(5000, Carbon::now()->subDays(10), warehouseId: $whId);

        $context = $this->createContext(isRestricted: true, warehouseIds: [$whId]);
        $result = $this->evaluator->evaluate($context, ['period_days' => 7, 'decline_threshold_percent' => 15.0]);

        $this->assertNotNull($result);
        $this->assertTrue($result->hasCondition);
        $this->assertEquals(InsightSeverity::WARNING, $result->severity);
        $this->assertLessThan(-50.0, $result->metrics['percentage_change']);
    }

    public function test_detects_growth_above_threshold(): void
    {
        $whId = DB::table('warehouses')->insertGetId([
            'name' => 'Growth Warehouse ' . uniqid(),
            'address' => 'Addr',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Current: $6,000
        // Previous: $2,000
        // Growth: +200% >= 20%
        $this->createSale(6000, Carbon::now()->subDays(1), warehouseId: $whId);
        $this->createSale(2000, Carbon::now()->subDays(9), warehouseId: $whId);

        $context = $this->createContext(isRestricted: true, warehouseIds: [$whId]);
        $result = $this->evaluator->evaluate($context, ['period_days' => 7]);

        $this->assertNotNull($result);
        $this->assertTrue($result->hasCondition);
        $this->assertEquals(InsightSeverity::INFO, $result->severity);
        $this->assertGreaterThan(50.0, $result->metrics['percentage_change']);
    }

    public function test_respects_warehouse_isolation(): void
    {
        $wh1 = DB::table('warehouses')->insertGetId([
            'name' => 'Wh 1 ' . uniqid(),
            'address' => 'Addr 1',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $wh2 = DB::table('warehouses')->insertGetId([
            'name' => 'Wh 2 ' . uniqid(),
            'address' => 'Addr 2',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // In warehouse 1: large sales in previous period
        $this->createSale(10000, Carbon::now()->subDays(10), warehouseId: $wh1);

        // In warehouse 2: small steady sales
        $this->createSale(1000, Carbon::now()->subDays(2), warehouseId: $wh2);
        $this->createSale(1000, Carbon::now()->subDays(10), warehouseId: $wh2);

        // User restricted to warehouse 2 should see steady sales (0% change), NOT the huge drop from warehouse 1
        $context = $this->createContext(isRestricted: true, warehouseIds: [$wh2]);
        $result = $this->evaluator->evaluate($context, ['period_days' => 7]);

        $this->assertNotNull($result);
        $this->assertEquals(1000.0, $result->metrics['current_sales']);
        $this->assertEquals(1000.0, $result->metrics['comparison_sales']);
        $this->assertEquals(0.0, $result->metrics['percentage_change']);
        $this->assertFalse($result->hasCondition);
    }
}
