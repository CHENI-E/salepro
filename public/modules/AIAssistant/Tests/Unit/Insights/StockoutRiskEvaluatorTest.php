<?php

namespace Modules\AIAssistant\Tests\Unit\Insights;

use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\AIAssistant\DTO\InsightSeverity;
use Modules\AIAssistant\DTO\WarehouseScope;
use Modules\AIAssistant\Security\AssistantAccessContext;
use Modules\AIAssistant\Services\Insights\Evaluators\Inventory\StockoutRiskEvaluator;
use Tests\TestCase;

class StockoutRiskEvaluatorTest extends TestCase
{
    use DatabaseTransactions;

    protected StockoutRiskEvaluator $evaluator;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement("SET SESSION sql_mode=''");
        $this->evaluator = app(StockoutRiskEvaluator::class);

        DB::table('warehouses')->updateOrInsert(
            ['id' => 1],
            ['name' => 'Main Warehouse', 'address' => 'Addr 1', 'is_active' => true]
        );
        DB::table('warehouses')->updateOrInsert(
            ['id' => 2],
            ['name' => 'Branch Warehouse', 'address' => 'Addr 2', 'is_active' => true]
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

    public function test_returns_null_when_restricted_with_empty_warehouses(): void
    {
        $context = $this->createContext(isRestricted: true, warehouseIds: []);
        $result = $this->evaluator->evaluate($context);
        $this->assertNull($result);
    }

    public function test_returns_info_when_no_sales_in_lookback_period(): void
    {
        $emptyWh = DB::table('warehouses')->insertGetId([
            'name' => 'Empty Wh ' . uniqid(),
            'address' => 'Addr',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $context = $this->createContext(isRestricted: true, warehouseIds: [$emptyWh]);
        $result = $this->evaluator->evaluate($context);

        $this->assertNotNull($result);
        $this->assertEquals(InsightSeverity::INFO, $result->severity);
        $this->assertFalse($result->hasCondition);
        $this->assertEquals(0, $result->metrics['stockout_count']);
    }

    public function test_detects_stockout_risk_and_computes_cover_days(): void
    {
        $product = Product::create([
            'name' => 'Fast Moving Widget ' . uniqid(),
            'code' => 'FMW_' . uniqid(),
            'type' => 'standard',
            'barcode_symbology' => 'code128',
            'unit_id' => 1,
            'purchase_unit_id' => 1,
            'sale_unit_id' => 1,
            'cost' => 10,
            'price' => 20,
            'qty' => 10,
            'alert_quantity' => 5,
            'is_active' => true,
        ]);

        DB::table('product_warehouse')->updateOrInsert(
            ['product_id' => $product->id, 'warehouse_id' => 1],
            ['qty' => 10]
        );

        $customer = DB::table('customers')->first();
        $customerId = $customer ? $customer->id : DB::table('customers')->insertGetId([
            'name' => 'Test Customer',
            'customer_group_id' => 1,
            'phone_number' => '1234567890',
            'is_active' => true,
        ]);

        $saleId = DB::table('sales')->insertGetId([
            'reference_no' => 'sr-' . uniqid(),
            'user_id' => 1,
            'customer_id' => $customerId,
            'warehouse_id' => 1,
            'item' => 1,
            'total_qty' => 60,
            'total_discount' => 0,
            'total_tax' => 0,
            'total_price' => 1200,
            'grand_total' => 1200,
            'order_tax_rate' => 0,
            'order_tax' => 0,
            'order_discount' => 0,
            'coupon_id' => null,
            'coupon_discount' => 0,
            'shipping_cost' => 0,
            'sale_status' => 1, // completed
            'payment_status' => 4, // paid
            'paid_amount' => 1200,
            'created_at' => Carbon::now()->subDays(5),
            'updated_at' => Carbon::now()->subDays(5),
        ]);

        DB::table('product_sales')->insert([
            'sale_id' => $saleId,
            'product_id' => $product->id,
            'qty' => 60,
            'sale_unit_id' => 1,
            'net_unit_price' => 20,
            'discount' => 0,
            'tax_rate' => 0,
            'tax' => 0,
            'total' => 1200,
            'created_at' => Carbon::now()->subDays(5),
            'updated_at' => Carbon::now()->subDays(5),
        ]);

        $context = $this->createContext(isRestricted: false);
        $result = $this->evaluator->evaluate($context, ['lookback_days' => 30, 'cover_warning_days' => 14]);

        $this->assertNotNull($result);
        $this->assertTrue($result->hasCondition);
        $this->assertGreaterThanOrEqual(1, $result->metrics['stockout_count']);

        $item = collect($result->evidence)->firstWhere('product_id', $product->id);
        $this->assertNotNull($item);
        $this->assertEquals(10, $item['current_stock']);
        $this->assertEquals(2.0, $item['daily_velocity']);
        $this->assertLessThanOrEqual(5.0, $item['cover_days']);
    }

    public function test_net_sales_velocity_accounts_for_returns_proving_healthy_cover(): void
    {
        // Fixture: Sale: 60, Return: 50, Stock: 10 over 30d
        // Net velocity = (60 - 50) / 30 = 0.3333/day.
        // Stock cover = 10 / 0.3333 = 30.0 days.
        // Threshold is 14 days, so this product is healthy and NOT flagged.
        $product = Product::create([
            'name' => 'High Return Widget ' . uniqid(),
            'code' => 'HRW_' . uniqid(),
            'type' => 'standard',
            'barcode_symbology' => 'code128',
            'unit_id' => 1,
            'purchase_unit_id' => 1,
            'sale_unit_id' => 1,
            'cost' => 10,
            'price' => 20,
            'qty' => 10,
            'alert_quantity' => 2,
            'is_active' => true,
        ]);

        DB::table('product_warehouse')->updateOrInsert(
            ['product_id' => $product->id, 'warehouse_id' => 1],
            ['qty' => 10]
        );

        $customer = DB::table('customers')->first();
        $customerId = $customer ? $customer->id : 1;

        // Sale: 60 units 5 days ago
        $saleId = DB::table('sales')->insertGetId([
            'reference_no' => 'sr-ret-sale-' . uniqid(),
            'user_id' => 1,
            'customer_id' => $customerId,
            'warehouse_id' => 1,
            'item' => 1,
            'total_qty' => 60,
            'total_price' => 1200,
            'grand_total' => 1200,
            'sale_status' => 1,
            'payment_status' => 4,
            'paid_amount' => 1200,
            'created_at' => Carbon::now()->subDays(5),
            'updated_at' => Carbon::now()->subDays(5),
        ]);

        DB::table('product_sales')->insert([
            'sale_id' => $saleId,
            'product_id' => $product->id,
            'qty' => 60,
            'sale_unit_id' => 1,
            'net_unit_price' => 20,
            'total' => 1200,
            'created_at' => Carbon::now()->subDays(5),
            'updated_at' => Carbon::now()->subDays(5),
        ]);

        // Return: 50 units 3 days ago
        $returnId = DB::table('returns')->insertGetId([
            'reference_no' => 'ret-' . uniqid(),
            'user_id' => 1,
            'customer_id' => $customerId,
            'warehouse_id' => 1,
            'item' => 1,
            'total_qty' => 50,
            'total_discount' => 0,
            'total_tax' => 0,
            'total_price' => 1000,
            'order_tax_rate' => 0,
            'order_tax' => 0,
            'grand_total' => 1000,
            'created_at' => Carbon::now()->subDays(3),
            'updated_at' => Carbon::now()->subDays(3),
        ]);

        DB::table('product_returns')->insert([
            'return_id' => $returnId,
            'product_id' => $product->id,
            'qty' => 50,
            'sale_unit_id' => 1,
            'net_unit_price' => 20,
            'discount' => 0,
            'tax_rate' => 0,
            'tax' => 0,
            'total' => 1000,
            'created_at' => Carbon::now()->subDays(3),
            'updated_at' => Carbon::now()->subDays(3),
        ]);

        $context = $this->createContext(isRestricted: false);
        $result = $this->evaluator->evaluate($context, ['lookback_days' => 30, 'cover_warning_days' => 14]);

        $this->assertNotNull($result);
        $item = collect($result->evidence)->firstWhere('product_id', $product->id);
        // Cover days should be 30.0 days, which exceeds 14 days warning threshold, so NOT in evidence
        $this->assertNull($item, 'Product with 30 days net cover should not be flagged as stockout risk');
    }

    public function test_variant_aware_stockout_risk(): void
    {
        $product = Product::create([
            'name' => 'Variant Shirt ' . uniqid(),
            'code' => 'VSHIRT_' . uniqid(),
            'type' => 'standard',
            'barcode_symbology' => 'code128',
            'unit_id' => 1,
            'purchase_unit_id' => 1,
            'sale_unit_id' => 1,
            'cost' => 10,
            'price' => 25,
            'qty' => 55,
            'is_variant' => true,
            'is_active' => true,
        ]);

        $variantIdRed = DB::table('variants')->insertGetId(['name' => 'Red']);
        $variantIdBlue = DB::table('variants')->insertGetId(['name' => 'Blue']);

        DB::table('product_variants')->insert([
            ['product_id' => $product->id, 'variant_id' => $variantIdRed, 'item_code' => 'VSHIRT-RED', 'additional_cost' => 0, 'qty' => 5],
            ['product_id' => $product->id, 'variant_id' => $variantIdBlue, 'item_code' => 'VSHIRT-BLUE', 'additional_cost' => 0, 'qty' => 50],
        ]);

        // Stock: Red has 5, Blue has 50
        DB::table('product_warehouse')->insert([
            ['product_id' => $product->id, 'variant_id' => $variantIdRed, 'warehouse_id' => 1, 'qty' => 5],
            ['product_id' => $product->id, 'variant_id' => $variantIdBlue, 'warehouse_id' => 1, 'qty' => 50],
        ]);

        $customer = DB::table('customers')->first();
        $customerId = $customer ? $customer->id : 1;

        // Sale: Red sold 60 units in 30 days
        $saleId = DB::table('sales')->insertGetId([
            'reference_no' => 'sr-var-' . uniqid(),
            'user_id' => 1,
            'customer_id' => $customerId,
            'warehouse_id' => 1,
            'item' => 1,
            'total_qty' => 60,
            'total_price' => 1500,
            'grand_total' => 1500,
            'sale_status' => 1,
            'payment_status' => 4,
            'paid_amount' => 1500,
            'created_at' => Carbon::now()->subDays(4),
            'updated_at' => Carbon::now()->subDays(4),
        ]);

        DB::table('product_sales')->insert([
            'sale_id' => $saleId,
            'product_id' => $product->id,
            'variant_id' => $variantIdRed,
            'qty' => 60,
            'sale_unit_id' => 1,
            'net_unit_price' => 25,
            'total' => 1500,
            'created_at' => Carbon::now()->subDays(4),
            'updated_at' => Carbon::now()->subDays(4),
        ]);

        $context = $this->createContext(isRestricted: false);
        $result = $this->evaluator->evaluate($context, ['lookback_days' => 30, 'cover_warning_days' => 14]);

        $this->assertNotNull($result);
        $redItem = collect($result->evidence)->first(fn($i) => $i['product_id'] === $product->id && $i['variant_id'] === $variantIdRed);
        $this->assertNotNull($redItem, 'Red variant must be flagged');
        $this->assertEquals(5, $redItem['current_stock']);
        $this->assertEquals(2.0, $redItem['daily_velocity']);
        $this->assertLessThanOrEqual(3.0, $redItem['cover_days']); // 5 / 2 = 2.5 days

        // Blue variant should NOT be in evidence
        $blueItem = collect($result->evidence)->first(fn($i) => $i['product_id'] === $product->id && $i['variant_id'] === $variantIdBlue);
        $this->assertNull($blueItem, 'Blue variant should not be flagged');
    }

    public function test_respects_warehouse_scoping(): void
    {
        $product = Product::create([
            'name' => 'Warehouse Isolated Widget ' . uniqid(),
            'code' => 'WIW_' . uniqid(),
            'type' => 'standard',
            'barcode_symbology' => 'code128',
            'unit_id' => 1,
            'purchase_unit_id' => 1,
            'sale_unit_id' => 1,
            'cost' => 10,
            'price' => 20,
            'qty' => 5,
            'alert_quantity' => 2,
            'is_active' => true,
        ]);

        // Stock in warehouse 1 only
        DB::table('product_warehouse')->updateOrInsert(
            ['product_id' => $product->id, 'warehouse_id' => 1],
            ['qty' => 5]
        );

        $customer = DB::table('customers')->first();
        $customerId = $customer ? $customer->id : 1;

        // Sale in warehouse 1 only
        $saleId = DB::table('sales')->insertGetId([
            'reference_no' => 'sr-wh1-' . uniqid(),
            'user_id' => 1,
            'customer_id' => $customerId,
            'warehouse_id' => 1,
            'item' => 1,
            'total_qty' => 30,
            'total_price' => 600,
            'grand_total' => 600,
            'sale_status' => 1,
            'payment_status' => 4,
            'paid_amount' => 600,
            'created_at' => Carbon::now()->subDays(3),
            'updated_at' => Carbon::now()->subDays(3),
        ]);

        DB::table('product_sales')->insert([
            'sale_id' => $saleId,
            'product_id' => $product->id,
            'qty' => 30,
            'sale_unit_id' => 1,
            'net_unit_price' => 20,
            'total' => 600,
            'created_at' => Carbon::now()->subDays(3),
            'updated_at' => Carbon::now()->subDays(3),
        ]);

        // User restricted to warehouse 2 should NOT see this product at stockout risk
        $contextWh2 = $this->createContext(isRestricted: true, warehouseIds: [2]);
        $resultWh2 = $this->evaluator->evaluate($contextWh2);

        $this->assertNotNull($resultWh2);
        $found = collect($resultWh2->evidence)->firstWhere('product_id', $product->id);
        $this->assertNull($found);
    }
}
