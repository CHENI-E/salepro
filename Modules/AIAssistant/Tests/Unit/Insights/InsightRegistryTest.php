<?php

namespace Modules\AIAssistant\Tests\Unit\Insights;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Modules\AIAssistant\DTO\InsightDefinition;
use Modules\AIAssistant\Security\AssistantAccessContext;
use Modules\AIAssistant\Services\Insights\InsightRegistry;
use Spatie\Permission\Models\Permission;
use Tests\Support\SeedsAiAssistantAccess;
use Tests\TestCase;

class InsightRegistryTest extends TestCase
{
    use DatabaseTransactions, SeedsAiAssistantAccess;

    protected InsightRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement("SET SESSION sql_mode=''");
        $this->enableAiAssistantForFixture();
        $this->registry = app(InsightRegistry::class);
    }

    protected function createUser(int $roleId): User
    {
        return User::create([
            'name' => 'Tester ' . uniqid(),
            'email' => 'test_' . uniqid() . '@example.com',
            'phone' => '123456789' . rand(100, 999),
            'password' => bcrypt('secret'),
            'role_id' => $roleId,
            'is_active' => true,
            'is_deleted' => false,
        ]);
    }

    public function test_default_definitions_are_registered(): void
    {
        $all = $this->registry->all();
        $this->assertGreaterThanOrEqual(15, count($all));

        $this->assertNotNull($this->registry->get('inventory.stockout_risk'));
        $this->assertNotNull($this->registry->get('inventory.slow_moving'));
        $this->assertNotNull($this->registry->get('inventory.dead_stock'));
        $this->assertNotNull($this->registry->get('inventory.reorder_attention'));
        $this->assertNotNull($this->registry->get('inventory.batch_expiry'));
        $this->assertNotNull($this->registry->get('sales.period_comparison'));
        $this->assertNotNull($this->registry->get('sales.product_trend'));
        $this->assertNotNull($this->registry->get('sales.inactive_customers'));
        $this->assertNotNull($this->registry->get('receivables.overdue_concentration'));
        $this->assertNotNull($this->registry->get('payables.supplier_due_attention'));
        $this->assertNotNull($this->registry->get('expenses.period_comparison'));
        $this->assertNotNull($this->registry->get('business.attention_summary'));
        $this->assertNotNull($this->registry->get('manufacturing.production_attention'));
        $this->assertNotNull($this->registry->get('restaurant.table_occupancy'));
        $this->assertNotNull($this->registry->get('people.attendance_summary'));
    }

    public function test_custom_definition_can_be_registered(): void
    {
        $def = new InsightDefinition(
            key: 'custom_test_insight',
            specialist: 'business',
            category: 'business',
            title: 'Custom Test',
            description: 'Description',
            requiredPermissions: ['custom-perm'],
            evaluator: 'App\\SomeEvaluator'
        );

        $this->registry->register($def);
        $this->assertSame($def, $this->registry->get('custom_test_insight'));
    }

    public function test_evaluator_is_unavailable_when_module_is_disabled(): void
    {
        Config::set('aiassistant.modules.restaurant', false);

        $def = $this->registry->get('restaurant.table_occupancy');
        $this->assertNotNull($def);

        $roleId = DB::table('roles')->insertGetId([
            'name' => 'Admin_' . uniqid(),
            'guard_name' => 'web',
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $user = $this->createUser($roleId);
        $accessContext = AssistantAccessContext::fromUser($user);

        $this->assertFalse($this->registry->isAvailable('restaurant.table_occupancy', $accessContext));
    }

    public function test_evaluator_is_unavailable_when_user_lacks_permission(): void
    {
        $roleId = DB::table('roles')->insertGetId([
            'name' => 'NoPerm_' . uniqid(),
            'guard_name' => 'web',
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $user = $this->createUser($roleId);

        $accessContext = AssistantAccessContext::fromUser($user);

        // receivables.overdue_concentration requires 'customers-index' and 'sales-index'
        $this->assertFalse($this->registry->isAvailable('receivables.overdue_concentration', $accessContext));
    }

    public function test_available_evaluators_filters_by_context_permissions(): void
    {
        $productsPerm = Permission::firstOrCreate(['name' => 'products-index', 'guard_name' => 'web']);
        $salesPerm = Permission::firstOrCreate(['name' => 'sales-index', 'guard_name' => 'web']);
        $roleId = DB::table('roles')->insertGetId([
            'name' => 'InventoryOnly_' . uniqid(),
            'guard_name' => 'web',
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('role_has_permissions')->insertOrIgnore([
            ['permission_id' => $productsPerm->id, 'role_id' => $roleId],
            ['permission_id' => $salesPerm->id, 'role_id' => $roleId],
        ]);

        app()->make(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $user = $this->createUser($roleId);
        $accessContext = AssistantAccessContext::fromUser($user);

        $available = $this->registry->available($accessContext);
        $keys = array_keys($available);

        // products-index + sales-index allows inventory insights
        $this->assertContains('inventory.stockout_risk', $keys);
        $this->assertContains('inventory.dead_stock', $keys);

        // Should NOT contain finance insights (requires expenses-index)
        $this->assertNotContains('expenses.period_comparison', $keys);
    }
}
