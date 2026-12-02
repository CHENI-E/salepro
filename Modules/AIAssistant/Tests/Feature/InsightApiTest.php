<?php

namespace Modules\AIAssistant\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\SeedsAiAssistantAccess;
use Tests\TestCase;

class InsightApiTest extends TestCase
{
    use DatabaseTransactions, SeedsAiAssistantAccess;

    protected User $adminUser;
    protected User $limitedUser;
    protected User $unauthorizedUser;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement("SET SESSION sql_mode=''");

        $this->enableAiAssistantForFixture();

        // Base permissions
        $aiPerm = Permission::firstOrCreate(['name' => 'ai-assistant-index', 'guard_name' => 'web']);
        $salesPerm = Permission::firstOrCreate(['name' => 'sales-index', 'guard_name' => 'web']);
        $productsPerm = Permission::firstOrCreate(['name' => 'products-index', 'guard_name' => 'web']);

        // Roles
        $adminRole = Role::find(1);
        if (!$adminRole) {
            DB::table('roles')->insert(['id' => 1, 'name' => 'Admin', 'guard_name' => 'web', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $adminRole = Role::find(1);
        }
        $limitedRole = Role::firstOrCreate(['name' => 'Limited_' . uniqid(), 'guard_name' => 'web', 'is_active' => 1]);
        $noAiRole = Role::firstOrCreate(['name' => 'NoAi_' . uniqid(), 'guard_name' => 'web', 'is_active' => 1]);

        // Admin has all permissions
        DB::table('role_has_permissions')->insertOrIgnore([
            ['permission_id' => $aiPerm->id, 'role_id' => $adminRole->id],
            ['permission_id' => $salesPerm->id, 'role_id' => $adminRole->id],
            ['permission_id' => $productsPerm->id, 'role_id' => $adminRole->id],
        ]);
        $this->grantAiAssistantAccess((int) $adminRole->id);

        // Limited user has only AI + products permission (inventory only)
        DB::table('role_has_permissions')->insertOrIgnore([
            ['permission_id' => $aiPerm->id, 'role_id' => $limitedRole->id],
            ['permission_id' => $productsPerm->id, 'role_id' => $limitedRole->id],
        ]);
        $this->grantAiAssistantAccess((int) $limitedRole->id);

        // No AI role lacks ai-assistant-index
        DB::table('role_has_permissions')->insertOrIgnore([
            ['permission_id' => $productsPerm->id, 'role_id' => $noAiRole->id],
        ]);

        app()->make(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        Cache::forget('role_has_permissions_list1');

        $this->adminUser = User::create([
            'name' => 'Admin Tester',
            'email' => 'admin_test_' . uniqid() . '@example.com',
            'phone' => '123456789' . rand(100, 999),
            'password' => bcrypt('secret'),
            'role_id' => $adminRole->id,
            'is_active' => true,
            'is_deleted' => false,
        ]);

        $this->limitedUser = User::create([
            'name' => 'Limited Tester',
            'email' => 'limited_test_' . uniqid() . '@example.com',
            'phone' => '123456789' . rand(100, 999),
            'password' => bcrypt('secret'),
            'role_id' => $limitedRole->id,
            'is_active' => true,
            'is_deleted' => false,
        ]);

        $this->unauthorizedUser = User::create([
            'name' => 'No AI Tester',
            'email' => 'no_ai_' . uniqid() . '@example.com',
            'phone' => '123456789' . rand(100, 999),
            'password' => bcrypt('secret'),
            'role_id' => $noAiRole->id,
            'is_active' => true,
            'is_deleted' => false,
        ]);

        DB::table('general_settings')->where('id', 1)->update(['staff_access' => 'all']);
        Cache::forget('general_setting');
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $response = $this->getJson(route('ai-assistant.insights.index'));
        $response->assertStatus(401);
    }

    public function test_user_without_ai_permission_is_forbidden(): void
    {
        $response = $this->actingAs($this->unauthorizedUser)
            ->getJson(route('ai-assistant.insights.index'));

        $response->assertStatus(403);
    }

    public function test_authenticated_admin_receives_insights_feed(): void
    {
        $response = $this->actingAs($this->adminUser)
            ->getJson(route('ai-assistant.insights.index', ['only_active' => false]));

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'status',
            'data' => [
                '*' => [
                    'key',
                    'title',
                    'summary',
                    'severity',
                    'category',
                    'specialist',
                    'metrics',
                    'evidence',
                ],
            ],
        ]);

        $data = $response->json('data');
        $this->assertIsArray($data);
        $this->assertNotEmpty($data);

        // Verify severity values are valid
        foreach ($data as $item) {
            $this->assertContains($item['severity'], ['critical', 'warning', 'attention', 'info']);
        }
    }

    public function test_specialist_filter_narrows_feed(): void
    {
        $response = $this->actingAs($this->adminUser)
            ->getJson(route('ai-assistant.insights.index', ['specialist' => 'supply', 'only_active' => false]));

        $response->assertStatus(200);
        $data = $response->json('data');

        foreach ($data as $item) {
            $this->assertEquals('supply', $item['specialist']);
        }
    }

    public function test_show_endpoint_returns_single_insight(): void
    {
        $response = $this->actingAs($this->adminUser)
            ->getJson(route('ai-assistant.insights.show', ['key' => 'inventory.stockout_risk']));

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'status',
            'data' => [
                'key',
                'title',
                'summary',
                'severity',
                'metrics',
                'evidence',
            ],
        ]);
        $this->assertEquals('inventory.stockout_risk', $response->json('data.key'));
    }

    public function test_show_endpoint_returns_404_for_unknown_key(): void
    {
        $response = $this->actingAs($this->adminUser)
            ->getJson(route('ai-assistant.insights.show', ['key' => 'nonexistent.insight_key']));

        $response->assertStatus(404);
        $this->assertEquals('error', $response->json('status'));
    }

    public function test_limited_user_cannot_access_unauthorized_insight(): void
    {
        // Limited user has only products-index, lacks expenses-index
        $response = $this->actingAs($this->limitedUser)
            ->getJson(route('ai-assistant.insights.show', ['key' => 'expenses.period_comparison']));

        $response->assertStatus(404);
    }

    public function test_sales_only_user_sees_zero_unauthorized_domain_insights(): void
    {
        $salesRole = Role::firstOrCreate(['name' => 'SalesOnly_' . uniqid(), 'guard_name' => 'web', 'is_active' => 1]);
        $aiPerm = Permission::firstOrCreate(['name' => 'ai-assistant-index', 'guard_name' => 'web']);
        $salesPerm = Permission::firstOrCreate(['name' => 'sales-index', 'guard_name' => 'web']);

        DB::table('role_has_permissions')->insertOrIgnore([
            ['permission_id' => $aiPerm->id, 'role_id' => $salesRole->id],
            ['permission_id' => $salesPerm->id, 'role_id' => $salesRole->id],
        ]);
        $this->grantAiAssistantAccess((int) $salesRole->id);

        $salesUser = User::create([
            'name' => 'Sales Only Tester',
            'email' => 'sales_only_' . uniqid() . '@example.com',
            'phone' => '123456789' . rand(100, 999),
            'password' => bcrypt('secret'),
            'role_id' => $salesRole->id,
            'is_active' => true,
            'is_deleted' => false,
        ]);

        $response = $this->actingAs($salesUser)
            ->getJson(route('ai-assistant.insights.index', ['only_active' => false]));

        $response->assertStatus(200);
        $data = $response->json('data');

        foreach ($data as $item) {
            $key = $item['key'];
            $this->assertStringStartsWith('sales.', $key, "Sales-only user must not receive insight '{$key}'");
            $this->assertStringNotContainsString('expense', $key);
            $this->assertStringNotContainsString('inventory', $key);
            $this->assertStringNotContainsString('receivable', $key);
            $this->assertStringNotContainsString('manufacturing', $key);
            $this->assertStringNotContainsString('restaurant', $key);
            $this->assertStringNotContainsString('people', $key);
        }
    }

    public function test_alias_resolution_for_receivable_concentration(): void
    {
        // Primary key
        $response1 = $this->actingAs($this->adminUser)
            ->getJson(route('ai-assistant.insights.show', ['key' => 'receivables.outstanding_concentration']));
        $response1->assertStatus(200);
        $this->assertEquals('receivables.outstanding_concentration', $response1->json('data.key'));

        // Alias key resolves seamlessly to same evaluator
        $response2 = $this->actingAs($this->adminUser)
            ->getJson(route('ai-assistant.insights.show', ['key' => 'receivables.overdue_concentration']));
        $response2->assertStatus(200);
        $this->assertEquals('receivables.outstanding_concentration', $response2->json('data.key'));
    }
}
