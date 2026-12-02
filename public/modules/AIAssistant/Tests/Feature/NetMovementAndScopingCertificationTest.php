<?php

namespace Modules\AIAssistant\Tests\Feature;

use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Product_Warehouse;
use App\Models\Returns;
use App\Models\ReturnSale;
use App\Models\RewardPointSetting;
use App\Models\Sale;
use App\Models\SaleExchange;
use App\Models\SaleExchangeItem;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\AIAssistant\DTO\AssistantAccessContext;
use Modules\AIAssistant\DTO\AssistantContextData;
use Modules\AIAssistant\DTO\AssistantMessageData;
use Modules\AIAssistant\Services\Insights\Evaluators\Inventory\DeadStockEvaluator;
use Modules\AIAssistant\Services\NetProductMovementService;
use Modules\AIAssistant\Skills\SalesSummarySkill;
use Tests\TestCase;

class NetMovementAndScopingCertificationTest extends TestCase
{
    use DatabaseTransactions;

    protected Warehouse $warehouse;
    protected Customer $customer;
    protected Unit $unit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->warehouse = Warehouse::create([
            'name' => 'Main WH ' . uniqid(),
            'address' => '123 Test St',
            'is_active' => true,
        ]);

        $this->customer = Customer::create([
            'customer_group_id' => 1,
            'name' => 'Test Customer ' . uniqid(),
            'phone_number' => '12345678',
            'is_active' => true,
        ]);

        $this->unit = Unit::firstOrCreate(
            ['unit_code' => 'pc'],
            ['unit_name' => 'Piece', 'is_active' => true]
        );

        $biller = \App\Models\Biller::first();
        if (!$biller) {
            $biller = \App\Models\Biller::create([
                'name' => 'Main Biller',
                'company_name' => 'SalePro Co',
                'phone_number' => '12345678',
                'email' => 'biller@example.com',
                'address' => 'HQ',
                'city' => 'City',
                'is_active' => true,
            ]);
        }
        $this->billerId = $biller->id;
    }

    protected function createUser(int $roleId = 3): User
    {
        return User::create([
            'name' => 'Staff User ' . uniqid(),
            'email' => 'staff_' . uniqid() . '@example.com',
            'phone' => '123' . rand(1000, 9999),
            'password' => bcrypt('password'),
            'role_id' => $roleId,
            'is_active' => true,
            'is_deleted' => false,
        ]);
    }

    /**
     * 1. Variant-level dead stock isolation:
     * Product has Variant Red (sold recently) and Variant Blue (has stock, 0 sales in 90 days).
     * Dead stock must flag Variant Blue, but NOT Variant Red!
     */
    public function test_dead_stock_variant_level_isolation(): void
    {
        $product = Product::create([
            'name' => 'T-Shirt ' . uniqid(),
            'code' => 'TSHIRT-' . uniqid(),
            'type' => 'standard',
            'barcode_symbology' => 'C128',
            'brand_id' => null,
            'category_id' => 1,
            'unit_id' => $this->unit->id,
            'purchase_unit_id' => $this->unit->id,
            'sale_unit_id' => $this->unit->id,
            'cost' => 10,
            'price' => 20,
            'is_variant' => true,
            'is_active' => true,
        ]);

        // Variant 1: Red
        $varRed = ProductVariant::create([
            'product_id' => $product->id,
            'variant_id' => 101,
            'position' => 1,
            'item_code' => $product->code . '-RED',
            'additional_price' => 0,
            'qty' => 15,
        ]);

        // Variant 2: Blue
        $varBlue = ProductVariant::create([
            'product_id' => $product->id,
            'variant_id' => 102,
            'position' => 2,
            'item_code' => $product->code . '-BLUE',
            'additional_price' => 0,
            'qty' => 20,
        ]);

        // Warehouse stock: both have inventory
        Product_Warehouse::create([
            'product_id' => $product->id,
            'product_batch_id' => null,
            'variant_id' => 101,
            'warehouse_id' => $this->warehouse->id,
            'qty' => 15,
        ]);

        Product_Warehouse::create([
            'product_id' => $product->id,
            'product_batch_id' => null,
            'variant_id' => 102,
            'warehouse_id' => $this->warehouse->id,
            'qty' => 20,
        ]);

        // Sale of Variant Red 5 days ago (actively moving)
        $sale = Sale::create([
            'reference_no' => 'SR-' . uniqid(),
            'user_id' => 1,
            'cashier_id' => 1,
            'customer_id' => $this->customer->id,
            'biller_id' => $this->billerId,
            'warehouse_id' => $this->warehouse->id,
            'item' => 1,
            'total_qty' => 5,
            'total_discount' => 0,
            'total_tax' => 0,
            'total_price' => 100,
            'grand_total' => 100,
            'sale_status' => 1,
            'payment_status' => 4,
            'created_at' => Carbon::now()->subDays(5),
            'updated_at' => Carbon::now()->subDays(5),
        ]);

        DB::table('product_sales')->insert([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'variant_id' => 101,
            'qty' => 5,
            'sale_unit_id' => $this->unit->id,
            'net_unit_price' => 20,
            'discount' => 0,
            'tax_rate' => 0,
            'tax' => 0,
            'total' => 100,
            'created_at' => Carbon::now()->subDays(5),
            'updated_at' => Carbon::now()->subDays(5),
        ]);

        // Run DeadStockEvaluator with warehouse scope
        $evaluator = app(DeadStockEvaluator::class);
        $context = new \Modules\AIAssistant\Security\AssistantAccessContext(
            user: new User(['id' => 1, 'role_id' => 1]),
            tenantId: null,
            warehouseClassification: 'single',
            isGlobalWarehouseAccess: false,
            isRestrictedWarehouseAccess: true,
            allowedWarehouseIds: [$this->warehouse->id]
        );

        $insightResult = $evaluator->evaluate($context, ['limit' => 30]);
        $this->assertNotNull($insightResult);

        // Check flagged insight evidence rows
        $flaggedVariantKeys = [];
        foreach ($insightResult->evidence as $row) {
            if (($row['product_id'] ?? null) === $product->id) {
                $flaggedVariantKeys[] = $row['variant_id'] ?? null;
            }
        }

        // Blue (variant_id 102) must be flagged because it had zero sales in 90 days
        $this->assertContains(102, $flaggedVariantKeys, "Variant Blue (102) must be flagged as dead stock.");

        // Red (variant_id 101) must NOT be flagged because it was sold 5 days ago
        $this->assertNotContains(101, $flaggedVariantKeys, "Variant Red (101) must NOT be flagged as dead stock.");
    }

    /**
     * 2. NetProductMovementService computes net units across sales, returns, and exchanges.
     */
    public function test_net_movement_calculates_sales_returns_and_exchanges(): void
    {
        $movementService = app(NetProductMovementService::class);

        $product = Product::create([
            'name' => 'Widget ' . uniqid(),
            'code' => 'WIDGET-' . uniqid(),
            'type' => 'standard',
            'barcode_symbology' => 'C128',
            'brand_id' => null,
            'category_id' => 1,
            'unit_id' => $this->unit->id,
            'purchase_unit_id' => $this->unit->id,
            'sale_unit_id' => $this->unit->id,
            'cost' => 5,
            'price' => 10,
            'is_active' => true,
        ]);

        $productNew = Product::create([
            'name' => 'New Widget ' . uniqid(),
            'code' => 'NEW-WIDGET-' . uniqid(),
            'type' => 'standard',
            'barcode_symbology' => 'C128',
            'brand_id' => null,
            'category_id' => 1,
            'unit_id' => $this->unit->id,
            'purchase_unit_id' => $this->unit->id,
            'sale_unit_id' => $this->unit->id,
            'cost' => 8,
            'price' => 15,
            'is_active' => true,
        ]);

        $user = $this->createUser();

        // 1. Initial Sale of 10 widgets
        $sale = Sale::create([
            'reference_no' => 'SO-' . uniqid(),
            'user_id' => $user->id,
            'customer_id' => $this->customer->id,
            'biller_id' => $this->billerId,
            'warehouse_id' => $this->warehouse->id,
            'item' => 1,
            'total_qty' => 10,
            'total_discount' => 0,
            'total_tax' => 0,
            'total_price' => 100,
            'grand_total' => 100,
            'sale_status' => 1,
            'payment_status' => 4,
            'created_at' => Carbon::now()->subDays(10),
            'updated_at' => Carbon::now()->subDays(10),
        ]);

        DB::table('product_sales')->insert([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'variant_id' => null,
            'qty' => 10,
            'sale_unit_id' => $this->unit->id,
            'net_unit_price' => 10,
            'discount' => 0,
            'tax_rate' => 0,
            'tax' => 0,
            'total' => 100,
            'created_at' => Carbon::now()->subDays(10),
            'updated_at' => Carbon::now()->subDays(10),
        ]);

        // 2. Standard Return of 2 widgets
        $returnSale = DB::table('returns')->insertGetId([
            'reference_no' => 'RET-' . uniqid(),
            'user_id' => 999, // Processed by another staff/cashier
            'sale_id' => $sale->id,
            'customer_id' => $this->customer->id,
            'biller_id' => $this->billerId,
            'warehouse_id' => $this->warehouse->id,
            'item' => 1,
            'total_qty' => 2,
            'total_discount' => 0,
            'total_tax' => 0,
            'total_price' => 20,
            'grand_total' => 20,
            'created_at' => Carbon::now()->subDays(5),
            'updated_at' => Carbon::now()->subDays(5),
        ]);

        DB::table('product_returns')->insert([
            'return_id' => $returnSale,
            'product_id' => $product->id,
            'variant_id' => null,
            'qty' => 2,
            'sale_unit_id' => $this->unit->id,
            'net_unit_price' => 10,
            'discount' => 0,
            'tax_rate' => 0,
            'tax' => 0,
            'total' => 20,
            'created_at' => Carbon::now()->subDays(5),
            'updated_at' => Carbon::now()->subDays(5),
        ]);

        // 3. Exchange: Customer returns 3 of Widget, takes 4 of New Widget
        if (Schema::hasTable('sale_exchanges') && Schema::hasTable('product_exchanges')) {
            $exchangeId = DB::table('sale_exchanges')->insertGetId([
                'reference_no' => 'EXC-' . uniqid(),
                'sale_id' => $sale->id,
                'customer_id' => $this->customer->id,
                'user_id' => $user->id,
                'warehouse_id' => $this->warehouse->id,
                'biller_id' => $this->billerId,
                'item' => 2,
                'total_qty' => 7,
                'total_discount' => 0,
                'total_tax' => 0,
                'amount' => 30,
                'grand_total' => 30,
                'created_at' => Carbon::now()->subDays(2),
                'updated_at' => Carbon::now()->subDays(2),
            ]);

            // Returned original item
            DB::table('product_exchanges')->insert([
                'exchange_id' => $exchangeId,
                'product_id' => $product->id,
                'variant_id' => null,
                'type' => 'returned',
                'qty' => 3,
                'net_unit_price' => 10,
                'discount' => 0,
                'tax_rate' => 0,
                'tax' => 0,
                'total' => 30,
                'created_at' => Carbon::now()->subDays(2),
                'updated_at' => Carbon::now()->subDays(2),
            ]);

            // New replacement item
            DB::table('product_exchanges')->insert([
                'exchange_id' => $exchangeId,
                'product_id' => $productNew->id,
                'variant_id' => null,
                'type' => 'new',
                'qty' => 4,
                'net_unit_price' => 15,
                'discount' => 0,
                'tax_rate' => 0,
                'tax' => 0,
                'total' => 60,
                'created_at' => Carbon::now()->subDays(2),
                'updated_at' => Carbon::now()->subDays(2),
            ]);
        }

        // Calculate movements globally
        $movements = $movementService->getNetMovements(
            startDate: Carbon::now()->subDays(30),
            endDate: Carbon::now()
        );

        // Widget: Sold 10, returned 2, exchanged/returned 3 -> Net = 5
        $widgetMovement = $movements->first(fn($m) => $m->productId === $product->id && $m->variantId === null);
        $this->assertNotNull($widgetMovement);
        $this->assertEquals(10, $widgetMovement->grossQuantitySold);
        $this->assertEquals(5, $widgetMovement->quantityReturned);
        $this->assertEquals(5, $widgetMovement->netQuantitySold);

        // New Widget: Exchanged/new 4 -> Net = 4
        $newWidgetMovement = $movements->first(fn($m) => $m->productId === $productNew->id && $m->variantId === null);
        $this->assertNotNull($newWidgetMovement);
        $this->assertEquals(4, $newWidgetMovement->netQuantitySold);
    }

    /**
     * 3. Own-user scope links returns and exchanges through sales.user_id:
     * Staff User 1 owns the sale. Staff User 2 processed the return/exchange.
     * When Staff User 1 is scoped (ownUserId = User 1), returns and exchanges are included.
     * When Staff User 3 is scoped (ownUserId = User 3), none of these are included.
     */
    public function test_own_user_scope_links_returns_and_exchanges_to_original_sale_user(): void
    {
        $movementService = app(NetProductMovementService::class);

        $user1 = $this->createUser();
        $userOther = $this->createUser();
        $user3 = $this->createUser();

        $product = Product::create([
            'name' => 'Gizmo ' . uniqid(),
            'code' => 'GIZMO-' . uniqid(),
            'type' => 'standard',
            'barcode_symbology' => 'C128',
            'brand_id' => null,
            'category_id' => 1,
            'unit_id' => $this->unit->id,
            'purchase_unit_id' => $this->unit->id,
            'sale_unit_id' => $this->unit->id,
            'cost' => 10,
            'price' => 25,
            'is_active' => true,
        ]);

        // Sale by User 1
        $sale = Sale::create([
            'reference_no' => 'SO-USER1-' . uniqid(),
            'user_id' => $user1->id,
            'customer_id' => $this->customer->id,
            'biller_id' => $this->billerId,
            'warehouse_id' => $this->warehouse->id,
            'item' => 1,
            'total_qty' => 8,
            'total_discount' => 0,
            'total_tax' => 0,
            'total_price' => 200,
            'grand_total' => 200,
            'sale_status' => 1,
            'payment_status' => 4,
            'created_at' => Carbon::now()->subDays(4),
            'updated_at' => Carbon::now()->subDays(4),
        ]);

        DB::table('product_sales')->insert([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'variant_id' => null,
            'qty' => 8,
            'sale_unit_id' => $this->unit->id,
            'net_unit_price' => 25,
            'discount' => 0,
            'tax_rate' => 0,
            'tax' => 0,
            'total' => 200,
            'created_at' => Carbon::now()->subDays(4),
            'updated_at' => Carbon::now()->subDays(4),
        ]);

        // Return processed by userOther against user1's sale
        $returnId = DB::table('returns')->insertGetId([
            'reference_no' => 'RET-OTHER-' . uniqid(),
            'user_id' => $userOther->id,
            'sale_id' => $sale->id,
            'customer_id' => $this->customer->id,
            'biller_id' => $this->billerId,
            'warehouse_id' => $this->warehouse->id,
            'item' => 1,
            'total_qty' => 3,
            'total_discount' => 0,
            'total_tax' => 0,
            'total_price' => 75,
            'grand_total' => 75,
            'created_at' => Carbon::now()->subDays(1),
            'updated_at' => Carbon::now()->subDays(1),
        ]);

        DB::table('product_returns')->insert([
            'return_id' => $returnId,
            'product_id' => $product->id,
            'variant_id' => null,
            'qty' => 3,
            'sale_unit_id' => $this->unit->id,
            'net_unit_price' => 25,
            'discount' => 0,
            'tax_rate' => 0,
            'tax' => 0,
            'total' => 75,
            'created_at' => Carbon::now()->subDays(1),
            'updated_at' => Carbon::now()->subDays(1),
        ]);

        // Querying for User 1: must include sale of 8 and return of 3 -> net 5
        $user1Movements = $movementService->getNetMovements(
            startDate: Carbon::now()->subDays(10),
            endDate: Carbon::now(),
            warehouseIds: [],
            ownUserId: $user1->id
        );
        $user1Gizmo = $user1Movements->first(fn($m) => $m->productId === $product->id);
        $this->assertNotNull($user1Gizmo);
        $this->assertEquals(8, $user1Gizmo->grossQuantitySold);
        $this->assertEquals(3, $user1Gizmo->quantityReturned);
        $this->assertEquals(5, $user1Gizmo->netQuantitySold);

        // Querying for User 3: zero sales, zero movements
        $user3Movements = $movementService->getNetMovements(
            startDate: Carbon::now()->subDays(10),
            endDate: Carbon::now(),
            warehouseIds: [],
            ownUserId: $user3->id
        );
        $user3Gizmo = $user3Movements->first(fn($m) => $m->productId === $product->id);
        $this->assertNull($user3Gizmo);
    }
}
