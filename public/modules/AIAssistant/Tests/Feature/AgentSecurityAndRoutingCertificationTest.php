<?php

namespace Modules\AIAssistant\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\AIAssistant\Entities\AIAssistantAgent;
use Modules\AIAssistant\Entities\AIConversation;
use Modules\AIAssistant\Security\AssistantAccessContext;
use Modules\AIAssistant\Services\AgentCapabilityRegistry;
use Modules\AIAssistant\Services\AgentService;
use Modules\AIAssistant\Services\AssistantExecutionService;
use Tests\TestCase;

class AgentSecurityAndRoutingCertificationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--path' => 'Modules/AIAssistant/Database/Migrations', '--force' => true]);
        app(AgentService::class)->ensureDefaultAgents();

        DB::table('roles')->updateOrInsert(['id' => 1], ['name' => 'Admin', 'guard_name' => 'web', 'is_active' => true]);
        $permissionId = DB::table('permissions')->where('name', 'ai-assistant-index')->where('guard_name', 'web')->value('id')
            ?? DB::table('permissions')->insertGetId(['name' => 'ai-assistant-index', 'guard_name' => 'web']);
        DB::table('role_has_permissions')->updateOrInsert(['permission_id' => $permissionId, 'role_id' => 1]);
        \Illuminate\Support\Facades\Cache::forget('role_has_permissions_list1');
    }

    protected function createPrivilegedUser(): User
    {
        return User::create([
            'name' => 'Admin Test User',
            'email' => 'admin_test_' . uniqid() . '@example.com',
            'phone' => '123' . rand(1000, 9999),
            'password' => bcrypt('password'),
            'role_id' => 1,
            'is_active' => true,
            'is_deleted' => false,
        ]);
    }

    protected function createRestrictedUser(array $permissions = []): User
    {
        $roleId = DB::table('roles')->insertGetId([
            'name' => 'Limited Staff ' . uniqid(),
            'guard_name' => 'web',
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($permissions as $permName) {
            $permId = DB::table('permissions')->where('name', $permName)->value('id');
            if (!$permId) {
                $permId = DB::table('permissions')->insertGetId([
                    'name' => $permName,
                    'guard_name' => 'web',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            DB::table('role_has_permissions')->insertOrIgnore([
                'permission_id' => $permId,
                'role_id' => $roleId,
            ]);
        }

        return User::create([
            'name' => 'Limited User',
            'email' => 'limited_' . uniqid() . '@example.com',
            'phone' => '456' . rand(1000, 9999),
            'password' => bcrypt('password'),
            'role_id' => $roleId,
            'is_active' => true,
            'is_deleted' => false,
        ]);
    }

    /**
     * 1. Forged or unauthorized agent ID fails closed with 403.
     */
    public function test_forged_or_unauthorized_agent_id_returns_403(): void
    {
        $user = $this->createPrivilegedUser();

        // 1.1 Non-existent agent ID
        $response = $this->actingAs($user)->postJson(route('ai-assistant.conversations.store'), [
            'prompt' => 'hello',
            'agent_id' => 999999,
        ]);
        $response->assertStatus(403);

        // 1.2 Disabled agent ID
        $agent = AIAssistantAgent::where('capability_key', 'sales')->first();
        $this->assertNotNull($agent);
        $agent->update(['is_enabled' => false]);

        $response2 = $this->actingAs($user)->postJson(route('ai-assistant.conversations.store'), [
            'prompt' => 'hello',
            'agent_id' => $agent->id,
        ]);
        $response2->assertStatus(403);
    }

    /**
     * 2. Selected agent capability constrains intent routing without granting authorization.
     * Selecting Sales (Jason) and asking for inventory/stock returns a deterministic redirection response.
     */
    public function test_explicitly_selected_agent_constrains_intent_routing_with_redirection(): void
    {
        $user = $this->createPrivilegedUser();
        $salesAgent = AIAssistantAgent::where('capability_key', 'sales')->where('is_enabled', true)->first();
        $this->assertNotNull($salesAgent);

        /** @var AssistantExecutionService $executionService */
        $executionService = app(AssistantExecutionService::class);

        // Asking low stock under Sales agent
        $result = $executionService->executeAndPersist(
            prompt: 'which products are low in stock',
            user: $user,
            agentId: $salesAgent->id
        );

        $response = $result['response'];
        $this->assertEquals('redirected_capability', $response->metadata['status'] ?? null);
        $this->assertEquals($salesAgent->id, $response->metadata['agent_id'] ?? null);
        $this->assertEquals('sales', $response->metadata['specialist_key'] ?? null);
        $this->assertStringContainsString('Supply & Inventory', $response->textSummary);
        $this->assertStringContainsString($salesAgent->name, $response->textSummary);
    }

    /**
     * 3. Prompt addressing an agent by name prefix constrains execution.
     * Prompting "Abdul, show today sales" routes to redirection.
     */
    public function test_prompt_with_agent_name_prefix_constrains_routing(): void
    {
        $user = $this->createPrivilegedUser();
        $supplyAgent = AIAssistantAgent::where('capability_key', 'supply')->where('is_enabled', true)->first();
        $this->assertNotNull($supplyAgent);

        /** @var AssistantExecutionService $executionService */
        $executionService = app(AssistantExecutionService::class);

        $response = $executionService->execute("{$supplyAgent->name}, show today sales", $user);

        $this->assertEquals('redirected_capability', $response->metadata['status'] ?? null);
        $this->assertEquals($supplyAgent->id, $response->metadata['agent_id'] ?? null);
        $this->assertEquals('supply', $response->metadata['specialist_key'] ?? null);
        $this->assertStringContainsString('Sales & Customers', $response->textSummary);
    }

    /**
     * 4. Unconstrained prompt (no agent selected and no name prefix) routes normally without redirection.
     */
    public function test_unconstrained_prompt_routes_normally(): void
    {
        $user = $this->createPrivilegedUser();

        /** @var AssistantExecutionService $executionService */
        $executionService = app(AssistantExecutionService::class);

        $response = $executionService->execute("show today sales", $user);

        $this->assertNotEquals('redirected_capability', $response->metadata['status'] ?? null);
        $this->assertEquals('sales_summary', $response->metadata['skill'] ?? null);
    }

    /**
     * 5. Agent capability never expands user authorization:
     * A user without sales permissions selecting Sales agent still fails closed.
     */
    public function test_agent_capability_never_expands_user_permissions(): void
    {
        // Limited user with only supply permissions, NO sales permissions
        $user = $this->createRestrictedUser(['purchases-index', 'products-index', 'ai-assistant-index']);
        $salesAgent = AIAssistantAgent::where('capability_key', 'sales')->where('is_enabled', true)->first();
        $this->assertNotNull($salesAgent);

        $context = AssistantAccessContext::fromUser($user);
        $this->assertFalse(AgentCapabilityRegistry::isAccessibleForUser('sales', $context));

        // When requesting via conversation, passing sales agent ID must 403
        $response = $this->actingAs($user)->postJson(route('ai-assistant.conversations.store'), [
            'prompt' => 'sales today',
            'agent_id' => $salesAgent->id,
        ]);
        $response->assertStatus(403);
    }

    /**
     * 6. Disabled modules suppress optional capabilities, while People is core.
     */
    public function test_disabled_modules_suppresses_capability_and_people_remains_core(): void
    {
        $origSetting = DB::table('general_settings')->first();
        $origDisabled = $origSetting->disabled_modules ?? null;

        DB::table('general_settings')->updateOrInsert(['id' => 1], [
            'site_title' => 'SalePro',
            'currency' => 1,
            'staff_access' => 'all',
            'date_format' => 'd-m-Y',
            'theme' => 'default',
            'currency_position' => 'prefix',
            'disabled_modules' => 'restaurant,hrm',
        ]);

        $this->assertFalse(AgentCapabilityRegistry::isAvailableForBusiness('restaurant'));
        $this->assertTrue(AgentCapabilityRegistry::isAvailableForBusiness('people'));
        $this->assertTrue(AgentCapabilityRegistry::isAvailableForBusiness('sales'));

        // Restore
        DB::table('general_settings')->where('id', 1)->update(['disabled_modules' => $origDisabled]);
    }

    /**
     * 7. Aspirational capabilities (manufacturing, ecommerce) are completely absent.
     */
    public function test_aspirational_capabilities_are_completely_absent(): void
    {
        $defs = AgentCapabilityRegistry::all();
        $this->assertArrayNotHasKey('manufacturing', $defs);
        $this->assertArrayNotHasKey('ecommerce', $defs);

        $this->assertEquals(['business', 'sales', 'supply', 'finance', 'people', 'restaurant'], array_keys($defs));
    }

    /**
     * 8. Default agent deletion is preserved without automatic resurrection.
     */
    public function test_deleted_agents_are_not_recreated(): void
    {
        $agentService = app(AgentService::class);
        $agent = AIAssistantAgent::where('capability_key', 'sales')->first();
        $this->assertNotNull($agent);

        $agentService->deleteAgent($agent);

        $this->assertSoftDeleted('ai_assistant_agents', ['id' => $agent->id]);

        // Calling ensureDefaultAgents must NOT resurrect the deleted agent
        $agentService->ensureDefaultAgents();

        $activeSales = AIAssistantAgent::where('capability_key', 'sales')->whereNull('deleted_at')->first();
        $this->assertNull($activeSales);

        // Restore agent to guarantee test isolation for subsequent tests
        $agent->restore();
        $agent->update(['is_enabled' => true]);
        if (Schema::hasTable('ai_assistant_active_agents')) {
            DB::table('ai_assistant_active_agents')->updateOrInsert(
                ['tenant_id' => '', 'capability_key' => 'sales'],
                ['agent_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]
            );
        }
    }

    /**
     * 9. Active agent uniqueness enforced in database table ai_assistant_active_agents.
     */
    public function test_active_agent_uniqueness_enforced_in_database(): void
    {
        if (!Schema::hasTable('ai_assistant_active_agents')) {
            $this->markTestSkipped('ai_assistant_active_agents table missing');
        }

        $agentService = app(AgentService::class);

        // Jason is already active for 'sales'
        $existing = DB::table('ai_assistant_active_agents')->where('capability_key', 'sales')->first();
        $this->assertNotNull($existing);

        // Attempting to create a second active agent for 'sales' must throw
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("already exists");

        $agentService->createAgent([
            'name' => 'Duplicate Sales Agent',
            'capability_key' => 'sales',
            'avatar' => 'dripicons-user',
            'is_enabled' => true,
        ]);
    }

    /**
     * 10. Active table invariant rejects direct unmapped enabled agent insertions.
     */
    public function test_active_table_invariant_rejects_unmapped_enabled_agent(): void
    {
        $admin = $this->createPrivilegedUser();
        $accessContext = AssistantAccessContext::fromUser($admin);
        $agentService = app(AgentService::class);

        // Direct SQL insertion bypassing AgentService: is_enabled=1, but NO entry in ai_assistant_active_agents
        $rogueId = DB::table('ai_assistant_agents')->insertGetId([
            'name' => 'Rogue Supply Agent',
            'capability_key' => 'supply',
            'avatar' => 'dripicons-box',
            'is_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Assert getAgentsForUser returns ONLY the authoritative active agent for supply, NOT the rogue agent
        $agents = $agentService->getAgentsForUser($accessContext, includeDisabled: false);
        $supplyAgents = $agents->where('capability_key', 'supply');
        $this->assertCount(1, $supplyAgents);
        $this->assertNotEquals($rogueId, $supplyAgents->first()->id);

        // Assert resolveAuthorizedAgent fails closed when client explicitly sends the rogue agent ID
        $resolved = $agentService->resolveAuthorizedAgent($admin, $rogueId, $accessContext, 'low stock', requireExplicitSelection: true);
        $this->assertNull($resolved);

        // Assert POST to conversation endpoint with rogue ID returns 403
        $resp = $this->actingAs($admin)->postJson(route('ai-assistant.conversations.store'), [
            'prompt' => 'low stock',
            'agent_id' => $rogueId,
        ]);
        $resp->assertStatus(403);

        // Assert GET /ai-assistant/api/agents/{rogueId} returns 404 (not authoritative active)
        $showResp = $this->actingAs($admin)->getJson(route('ai-assistant.agents.show', $rogueId));
        $showResp->assertStatus(404);
    }

    /**
     * 11. Sales period comparison includes exchanges in net sales computation.
     */
    public function test_sales_period_comparison_includes_exchanges_in_net_sales(): void
    {
        $admin = $this->createPrivilegedUser();
        $context = AssistantAccessContext::fromUser($admin);

        $currDate = \Carbon\Carbon::yesterday()->copy()->subDays(2);
        $prevDate = \Carbon\Carbon::yesterday()->copy()->subDays(10);

        // Previous period sale: 100
        DB::table('sales')->insertGetId([
            'reference_no' => 'sr-prev-' . uniqid(),
            'user_id' => $admin->id,
            'customer_id' => 1,
            'warehouse_id' => 1,
            'biller_id' => 1,
            'item' => 1,
            'total_qty' => 1,
            'total_discount' => 0,
            'total_tax' => 0,
            'total_price' => 100,
            'grand_total' => 100,
            'paid_amount' => 100,
            'sale_status' => 1,
            'payment_status' => 4,
            'created_at' => $prevDate,
            'updated_at' => $prevDate,
        ]);

        // Current period sale: 120
        $currSaleId = DB::table('sales')->insertGetId([
            'reference_no' => 'sr-curr-' . uniqid(),
            'user_id' => $admin->id,
            'customer_id' => 1,
            'warehouse_id' => 1,
            'biller_id' => 1,
            'item' => 1,
            'total_qty' => 1,
            'total_discount' => 0,
            'total_tax' => 0,
            'total_price' => 120,
            'grand_total' => 120,
            'paid_amount' => 120,
            'sale_status' => 1,
            'payment_status' => 4,
            'created_at' => $currDate,
            'updated_at' => $currDate,
        ]);

        // Current period exchange: returned -20, new +45 -> net +25
        $exchangeId = DB::table('sale_exchanges')->insertGetId([
            'sale_id' => $currSaleId,
            'reference_no' => 'ex-' . uniqid(),
            'customer_id' => 1,
            'user_id' => $admin->id,
            'warehouse_id' => 1,
            'biller_id' => 1,
            'item' => 1,
            'total_qty' => 1,
            'total_discount' => 0,
            'total_tax' => 0,
            'amount' => 25,
            'grand_total' => 25,
            'created_at' => $currDate,
            'updated_at' => $currDate,
        ]);

        DB::table('product_exchanges')->insert([
            [
                'exchange_id' => $exchangeId,
                'product_id' => 1,
                'qty' => 1,
                'sale_unit_id' => 1,
                'net_unit_price' => 20.0,
                'discount' => 0.0,
                'tax_rate' => 0.0,
                'tax' => 0.0,
                'total' => 20.0,
                'type' => 'returned',
                'created_at' => $currDate,
                'updated_at' => $currDate,
            ],
            [
                'exchange_id' => $exchangeId,
                'product_id' => 1,
                'qty' => 1,
                'sale_unit_id' => 1,
                'net_unit_price' => 45.0,
                'discount' => 0.0,
                'tax_rate' => 0.0,
                'tax' => 0.0,
                'total' => 45.0,
                'type' => 'new',
                'created_at' => $currDate,
                'updated_at' => $currDate,
            ],
        ]);

        // Evaluate SalesReadService summary directly for current period
        $readService = app(\App\Services\Read\SalesReadService::class);
        $summary = $readService->summary($context, $currDate->toDateString(), $currDate->toDateString());
        $this->assertEquals(120.0, $summary['total_sales']);
        $this->assertEquals(25.0, $summary['exchange_effect']);
        $this->assertEquals(145.0, $summary['net_sales']);

        // Evaluate SalesPeriodComparisonEvaluator
        $evaluator = app(\Modules\AIAssistant\Services\Insights\Evaluators\Sales\SalesPeriodComparisonEvaluator::class);
        $result = $evaluator->evaluate($context, ['period_days' => 7]);

        $this->assertNotNull($result);
        $this->assertEquals(145.0, $result->metrics['current_sales']);
        $this->assertEquals(100.0, $result->metrics['comparison_sales']);
        $this->assertEquals(45.0, $result->metrics['percentage_change']);
        $this->assertTrue($result->hasCondition);
        $this->assertStringContainsString('45%', $result->summary);
        $this->assertStringContainsString('+45.00', $result->summary);
    }

    /**
     * 12. Restricted user capability catalog contains ONLY Business and Supply.
     */
    public function test_restricted_user_capability_catalog_contains_only_business_and_supply(): void
    {
        $user = $this->createRestrictedUser(['module.aiassistant.access', 'ai-assistant-index', 'products-index']);

        $response = $this->actingAs($user)->getJson(route('ai-assistant.agents.index'));
        $response->assertStatus(200);

        $capabilities = $response->json('capabilities');
        $capKeys = array_keys($capabilities);

        $this->assertContains('business', $capKeys);
        $this->assertContains('supply', $capKeys);
        $this->assertNotContains('sales', $capKeys);
        $this->assertNotContains('finance', $capKeys);
        $this->assertNotContains('people', $capKeys);
        $this->assertNotContains('restaurant', $capKeys);

        $capResp = $this->actingAs($user)->getJson(route('ai-assistant.agents.capabilities'));
        $capResp->assertStatus(200);
        $standaloneKeys = array_column($capResp->json('data'), 'key');
        $this->assertContains('business', $standaloneKeys);
        $this->assertContains('supply', $standaloneKeys);
        $this->assertNotContains('sales', $standaloneKeys);
        $this->assertNotContains('finance', $standaloneKeys);
        $this->assertNotContains('people', $standaloneKeys);
        $this->assertNotContains('restaurant', $standaloneKeys);
    }

    /**
     * 13. Business attention summary excludes cross-domain recommendation hints for restricted user.
     */
    public function test_business_attention_cross_domain_isolation_for_restricted_user(): void
    {
        $user = $this->createRestrictedUser(['module.aiassistant.access', 'ai-assistant-index', 'products-index']);
        $context = AssistantAccessContext::fromUser($user);

        $evaluator = app(\Modules\AIAssistant\Services\Insights\Evaluators\Business\BusinessAttentionSummaryEvaluator::class);
        $result = $evaluator->evaluate($context);

        $this->assertNotNull($result);

        foreach ($result->recommendedQuestions as $rq) {
            $lower = strtolower($rq);
            $this->assertStringNotContainsString('sales', $lower);
            $this->assertStringNotContainsString('receivable', $lower);
            $this->assertStringNotContainsString('customer due', $lower);
            $this->assertStringNotContainsString('expense', $lower);
        }

        foreach ($result->recommendedActions as $ra) {
            $lower = strtolower($ra);
            $this->assertStringNotContainsString('customer debt', $lower);
            $this->assertStringNotContainsString('overdue receivables', $lower);
            $this->assertStringNotContainsString('sales decline', $lower);
        }
    }

    /**
     * 14. Renamed specialist routing & prefix isolation.
     */
    public function test_renamed_specialist_routing_and_prefix_isolation(): void
    {
        $admin = $this->createPrivilegedUser();
        $agentService = app(AgentService::class);

        $abdul = AIAssistantAgent::where('capability_key', 'supply')->first();
        $this->assertNotNull($abdul);
        $originalName = $abdul->name;

        $agentService->updateAgent($abdul, ['name' => 'Ahmed']);
        $this->assertEquals('Ahmed', $abdul->fresh()->name);

        /** @var AssistantExecutionService $executionService */
        $executionService = app(AssistantExecutionService::class);

        // 1. "Ahmed, what stock may run out?" routes to Supply stockout risk
        $response1 = $executionService->execute('Ahmed, what stock may run out?', $admin);
        $this->assertEquals('stockout_risk', $response1->resolveSkill());
        $this->assertNotEquals('redirected_capability', $response1->metadata['status'] ?? null);

        // 2. Prefix isolation: Abdul no longer exists as an active agent name
        $specialistPrefixes = \Modules\AIAssistant\Services\LocalizedIntentMatcher::getSpecialistPrefixes();
        $this->assertNotContains('abdul ', $specialistPrefixes);
        $this->assertNotContains('ask abdul ', $specialistPrefixes);
        $this->assertContains('ahmed ', $specialistPrefixes);
        $this->assertContains('ask ahmed ', $specialistPrefixes);

        // 3. "Ahmed, show today's sales" returns capability redirection response
        $response3 = $executionService->execute("Ahmed, show today's sales", $admin);
        $this->assertEquals('redirected_capability', $response3->metadata['status'] ?? null);
        $this->assertEquals($abdul->id, $response3->metadata['agent_id'] ?? null);
        $this->assertEquals('supply', $response3->metadata['specialist_key'] ?? null);
        $this->assertStringContainsString('Ahmed handles Supply & Inventory.', $response3->textSummary);
        $this->assertStringContainsString('Sales & Customers', $response3->textSummary);

        // Clean up
        $agentService->updateAgent($abdul, ['name' => $originalName]);
    }

    /**
     * 15. Negative net sales period preserves signed result without zero clamping.
     * Case: Sales = 640, Returns = 10,420, Exchange effect = +25 -> Net sales = -9,755.
     */
    public function test_negative_net_sales_preserves_signed_result_without_zero_clamping(): void
    {
        $admin = $this->createPrivilegedUser();
        $context = AssistantAccessContext::fromUser($admin);

        $currDate = \Carbon\Carbon::yesterday()->copy()->subDays(2);
        $prevDate = \Carbon\Carbon::yesterday()->copy()->subDays(10);

        // Previous period baseline sale: 100
        DB::table('sales')->insertGetId([
            'reference_no' => 'sr-prev-neg-' . uniqid(),
            'user_id' => $admin->id,
            'customer_id' => 1,
            'warehouse_id' => 1,
            'biller_id' => 1,
            'item' => 1,
            'total_qty' => 1,
            'total_discount' => 0,
            'total_tax' => 0,
            'total_price' => 100,
            'grand_total' => 100,
            'paid_amount' => 100,
            'sale_status' => 1,
            'payment_status' => 4,
            'created_at' => $prevDate,
            'updated_at' => $prevDate,
        ]);

        // Current period positive sale: 640
        $saleId = DB::table('sales')->insertGetId([
            'reference_no' => 'sr-curr-neg-' . uniqid(),
            'user_id' => $admin->id,
            'customer_id' => 1,
            'warehouse_id' => 1,
            'biller_id' => 1,
            'item' => 1,
            'total_qty' => 1,
            'total_discount' => 0,
            'total_tax' => 0,
            'total_price' => 640,
            'grand_total' => 640,
            'paid_amount' => 640,
            'sale_status' => 1,
            'payment_status' => 4,
            'created_at' => $currDate,
            'updated_at' => $currDate,
        ]);

        // Current period return: 10,420
        DB::table('returns')->insertGetId([
            'reference_no' => 'ret-curr-neg-' . uniqid(),
            'user_id' => $admin->id,
            'customer_id' => 1,
            'warehouse_id' => 1,
            'biller_id' => 1,
            'item' => 1,
            'total_qty' => 10,
            'total_discount' => 0,
            'total_tax' => 0,
            'total_price' => 10420,
            'grand_total' => 10420,
            'created_at' => $currDate,
            'updated_at' => $currDate,
        ]);

        // Current period exchange: returned -20, new +45 -> net +25
        $exchangeId = DB::table('sale_exchanges')->insertGetId([
            'sale_id' => $saleId,
            'reference_no' => 'ex-neg-' . uniqid(),
            'customer_id' => 1,
            'user_id' => $admin->id,
            'warehouse_id' => 1,
            'biller_id' => 1,
            'item' => 1,
            'total_qty' => 1,
            'total_discount' => 0,
            'total_tax' => 0,
            'amount' => 25,
            'grand_total' => 25,
            'created_at' => $currDate,
            'updated_at' => $currDate,
        ]);

        DB::table('product_exchanges')->insert([
            [
                'exchange_id' => $exchangeId,
                'product_id' => 1,
                'qty' => 1,
                'sale_unit_id' => 1,
                'net_unit_price' => 20.0,
                'discount' => 0.0,
                'tax_rate' => 0.0,
                'tax' => 0.0,
                'total' => 20.0,
                'type' => 'returned',
                'created_at' => $currDate,
                'updated_at' => $currDate,
            ],
            [
                'exchange_id' => $exchangeId,
                'product_id' => 1,
                'qty' => 1,
                'sale_unit_id' => 1,
                'net_unit_price' => 45.0,
                'discount' => 0.0,
                'tax_rate' => 0.0,
                'tax' => 0.0,
                'total' => 45.0,
                'type' => 'new',
                'created_at' => $currDate,
                'updated_at' => $currDate,
            ],
        ]);

        // Evaluate SalesReadService summary directly for current period
        $readService = app(\App\Services\Read\SalesReadService::class);
        $summary = $readService->summary($context, $currDate->toDateString(), $currDate->toDateString());

        $this->assertEquals(640.0, $summary['total_sales']);
        $this->assertEquals(10420.0, $summary['returned_amount']);
        $this->assertEquals(25.0, $summary['exchange_effect']);
        // 640 - 10420 + 25 = -9755 (must NOT be clamped to 0)
        $this->assertEquals(-9755.0, $summary['net_sales']);

        // Evaluate SalesPeriodComparisonEvaluator
        $evaluator = app(\Modules\AIAssistant\Services\Insights\Evaluators\Sales\SalesPeriodComparisonEvaluator::class);
        $result = $evaluator->evaluate($context, ['period_days' => 7]);

        $this->assertNotNull($result);
        $this->assertEquals(-9755.0, $result->metrics['current_sales']);
        $this->assertEquals(100.0, $result->metrics['comparison_sales']);
        $this->assertEquals(-9855.0, $result->metrics['absolute_difference']);
        $this->assertEquals(-9855.0, $result->metrics['percentage_change']);
        $this->assertTrue($result->hasCondition);
        $this->assertStringContainsString('9855% below', $result->summary);
        $this->assertStringContainsString('-9,855.00', $result->summary);

        // Check evidence formatting preserves negative values
        $netSalesEvidence = collect($result->evidence)->firstWhere('metric', 'Net Sales');
        $this->assertNotNull($netSalesEvidence);
        $this->assertEquals('-9,755.00', $netSalesEvidence['current_period']);
        $this->assertEquals('100.00', $netSalesEvidence['previous_period']);
        $this->assertEquals('-9,855.00', $netSalesEvidence['difference']);
    }

    /**
     * 16. Financial Adversarial Matrix covering signed cases A through F.
     */
    public function test_financial_adversarial_matrix_signed_cases(): void
    {
        $admin = $this->createPrivilegedUser();
        $context = AssistantAccessContext::fromUser($admin);
        $readService = app(\App\Services\Read\SalesReadService::class);

        $baseDate = \Carbon\Carbon::parse('2026-05-01');

        // Case A — ordinary positive: Sales 100, Returns 20, Exchange 0 -> Expected 80
        $dateA = $baseDate->copy()->addDays(1)->toDateString();
        DB::table('sales')->insert([
            'reference_no' => 'sr-case-a-' . uniqid(),
            'user_id' => $admin->id, 'customer_id' => 1, 'warehouse_id' => 1, 'biller_id' => 1,
            'item' => 1, 'total_qty' => 1, 'total_discount' => 0, 'total_tax' => 0, 'total_price' => 100,
            'grand_total' => 100, 'paid_amount' => 100, 'sale_status' => 1, 'payment_status' => 4,
            'created_at' => $dateA, 'updated_at' => $dateA,
        ]);
        DB::table('returns')->insert([
            'reference_no' => 'ret-case-a-' . uniqid(),
            'user_id' => $admin->id, 'customer_id' => 1, 'warehouse_id' => 1, 'biller_id' => 1,
            'item' => 1, 'total_qty' => 1, 'total_discount' => 0, 'total_tax' => 0, 'total_price' => 20,
            'grand_total' => 20, 'created_at' => $dateA, 'updated_at' => $dateA,
        ]);
        $resA = $readService->summary($context, $dateA, $dateA);
        $this->assertEquals(80.0, $resA['net_sales'], 'Case A failed: 100 - 20 = 80');

        // Case B — exchange addition: Sales 120, Exchange returned -20, Exchange replacement +45 -> Expected 145
        $dateB = $baseDate->copy()->addDays(2)->toDateString();
        $saleBId = DB::table('sales')->insertGetId([
            'reference_no' => 'sr-case-b-' . uniqid(),
            'user_id' => $admin->id, 'customer_id' => 1, 'warehouse_id' => 1, 'biller_id' => 1,
            'item' => 1, 'total_qty' => 1, 'total_discount' => 0, 'total_tax' => 0, 'total_price' => 120,
            'grand_total' => 120, 'paid_amount' => 120, 'sale_status' => 1, 'payment_status' => 4,
            'created_at' => $dateB, 'updated_at' => $dateB,
        ]);
        $exBId = DB::table('sale_exchanges')->insertGetId([
            'sale_id' => $saleBId, 'reference_no' => 'ex-b-' . uniqid(),
            'customer_id' => 1, 'user_id' => $admin->id, 'warehouse_id' => 1, 'biller_id' => 1,
            'item' => 1, 'total_qty' => 1, 'total_discount' => 0, 'total_tax' => 0, 'amount' => 25,
            'grand_total' => 25, 'created_at' => $dateB, 'updated_at' => $dateB,
        ]);
        DB::table('product_exchanges')->insert([
            ['exchange_id' => $exBId, 'product_id' => 1, 'qty' => 1, 'sale_unit_id' => 1, 'net_unit_price' => 20.0, 'discount' => 0.0, 'tax_rate' => 0.0, 'tax' => 0.0, 'total' => 20.0, 'type' => 'returned', 'created_at' => $dateB, 'updated_at' => $dateB],
            ['exchange_id' => $exBId, 'product_id' => 1, 'qty' => 1, 'sale_unit_id' => 1, 'net_unit_price' => 45.0, 'discount' => 0.0, 'tax_rate' => 0.0, 'tax' => 0.0, 'total' => 45.0, 'type' => 'new', 'created_at' => $dateB, 'updated_at' => $dateB],
        ]);
        $resB = $readService->summary($context, $dateB, $dateB);
        $this->assertEquals(145.0, $resB['net_sales'], 'Case B failed: 120 + 25 = 145');

        // Case C — negative period: Sales 640, Returns 10,420, Exchange +25 -> Expected -9,755
        $dateC = $baseDate->copy()->addDays(3)->toDateString();
        $saleCId = DB::table('sales')->insertGetId([
            'reference_no' => 'sr-case-c-' . uniqid(),
            'user_id' => $admin->id, 'customer_id' => 1, 'warehouse_id' => 1, 'biller_id' => 1,
            'item' => 1, 'total_qty' => 1, 'total_discount' => 0, 'total_tax' => 0, 'total_price' => 640,
            'grand_total' => 640, 'paid_amount' => 640, 'sale_status' => 1, 'payment_status' => 4,
            'created_at' => $dateC, 'updated_at' => $dateC,
        ]);
        DB::table('returns')->insert([
            'reference_no' => 'ret-case-c-' . uniqid(),
            'user_id' => $admin->id, 'customer_id' => 1, 'warehouse_id' => 1, 'biller_id' => 1,
            'item' => 1, 'total_qty' => 10, 'total_discount' => 0, 'total_tax' => 0, 'total_price' => 10420,
            'grand_total' => 10420, 'created_at' => $dateC, 'updated_at' => $dateC,
        ]);
        $exCId = DB::table('sale_exchanges')->insertGetId([
            'sale_id' => $saleCId, 'reference_no' => 'ex-c-' . uniqid(),
            'customer_id' => 1, 'user_id' => $admin->id, 'warehouse_id' => 1, 'biller_id' => 1,
            'item' => 1, 'total_qty' => 1, 'total_discount' => 0, 'total_tax' => 0, 'amount' => 25,
            'grand_total' => 25, 'created_at' => $dateC, 'updated_at' => $dateC,
        ]);
        DB::table('product_exchanges')->insert([
            ['exchange_id' => $exCId, 'product_id' => 1, 'qty' => 1, 'sale_unit_id' => 1, 'net_unit_price' => 20.0, 'discount' => 0.0, 'tax_rate' => 0.0, 'tax' => 0.0, 'total' => 20.0, 'type' => 'returned', 'created_at' => $dateC, 'updated_at' => $dateC],
            ['exchange_id' => $exCId, 'product_id' => 1, 'qty' => 1, 'sale_unit_id' => 1, 'net_unit_price' => 45.0, 'discount' => 0.0, 'tax_rate' => 0.0, 'tax' => 0.0, 'total' => 45.0, 'type' => 'new', 'created_at' => $dateC, 'updated_at' => $dateC],
        ]);
        $resC = $readService->summary($context, $dateC, $dateC);
        $this->assertEquals(-9755.0, $resC['net_sales'], 'Case C failed: 640 - 10420 + 25 = -9755');

        // Case D — exact zero: Sales 100, Returns 100, Exchange 0 -> Expected 0
        $dateD = $baseDate->copy()->addDays(4)->toDateString();
        DB::table('sales')->insert([
            'reference_no' => 'sr-case-d-' . uniqid(),
            'user_id' => $admin->id, 'customer_id' => 1, 'warehouse_id' => 1, 'biller_id' => 1,
            'item' => 1, 'total_qty' => 1, 'total_discount' => 0, 'total_tax' => 0, 'total_price' => 100,
            'grand_total' => 100, 'paid_amount' => 100, 'sale_status' => 1, 'payment_status' => 4,
            'created_at' => $dateD, 'updated_at' => $dateD,
        ]);
        DB::table('returns')->insert([
            'reference_no' => 'ret-case-d-' . uniqid(),
            'user_id' => $admin->id, 'customer_id' => 1, 'warehouse_id' => 1, 'biller_id' => 1,
            'item' => 1, 'total_qty' => 1, 'total_discount' => 0, 'total_tax' => 0, 'total_price' => 100,
            'grand_total' => 100, 'created_at' => $dateD, 'updated_at' => $dateD,
        ]);
        $resD = $readService->summary($context, $dateD, $dateD);
        $this->assertEquals(0.0, $resD['net_sales'], 'Case D failed: 100 - 100 = 0');

        // Case E — return-only period: Sales 0, Returns 100, Exchange 0 -> Expected -100
        $dateE = $baseDate->copy()->addDays(5)->toDateString();
        DB::table('returns')->insert([
            'reference_no' => 'ret-case-e-' . uniqid(),
            'user_id' => $admin->id, 'customer_id' => 1, 'warehouse_id' => 1, 'biller_id' => 1,
            'item' => 1, 'total_qty' => 1, 'total_discount' => 0, 'total_tax' => 0, 'total_price' => 100,
            'grand_total' => 100, 'created_at' => $dateE, 'updated_at' => $dateE,
        ]);
        $resE = $readService->summary($context, $dateE, $dateE);
        $this->assertEquals(-100.0, $resE['net_sales'], 'Case E failed: 0 - 100 = -100');

        // Case F — negative exchange effect: Sales 100, Exchange returned -80, Exchange replacement +30 -> Expected 50
        $dateF = $baseDate->copy()->addDays(6)->toDateString();
        $saleFId = DB::table('sales')->insertGetId([
            'reference_no' => 'sr-case-f-' . uniqid(),
            'user_id' => $admin->id, 'customer_id' => 1, 'warehouse_id' => 1, 'biller_id' => 1,
            'item' => 1, 'total_qty' => 1, 'total_discount' => 0, 'total_tax' => 0, 'total_price' => 100,
            'grand_total' => 100, 'paid_amount' => 100, 'sale_status' => 1, 'payment_status' => 4,
            'created_at' => $dateF, 'updated_at' => $dateF,
        ]);
        $exFId = DB::table('sale_exchanges')->insertGetId([
            'sale_id' => $saleFId, 'reference_no' => 'ex-f-' . uniqid(),
            'customer_id' => 1, 'user_id' => $admin->id, 'warehouse_id' => 1, 'biller_id' => 1,
            'item' => 1, 'total_qty' => 1, 'total_discount' => 0, 'total_tax' => 0, 'amount' => -50,
            'grand_total' => -50, 'created_at' => $dateF, 'updated_at' => $dateF,
        ]);
        DB::table('product_exchanges')->insert([
            ['exchange_id' => $exFId, 'product_id' => 1, 'qty' => 1, 'sale_unit_id' => 1, 'net_unit_price' => 80.0, 'discount' => 0.0, 'tax_rate' => 0.0, 'tax' => 0.0, 'total' => 80.0, 'type' => 'returned', 'created_at' => $dateF, 'updated_at' => $dateF],
            ['exchange_id' => $exFId, 'product_id' => 1, 'qty' => 1, 'sale_unit_id' => 1, 'net_unit_price' => 30.0, 'discount' => 0.0, 'tax_rate' => 0.0, 'tax' => 0.0, 'total' => 30.0, 'type' => 'new', 'created_at' => $dateF, 'updated_at' => $dateF],
        ]);
        $resF = $readService->summary($context, $dateF, $dateF);
        $this->assertEquals(-50.0, $resF['exchange_effect'], 'Exchange effect should be 30 - 80 = -50');
        $this->assertEquals(50.0, $resF['net_sales'], 'Case F failed: 100 + (-50) = 50');
    }

    /**
     * 17. Deterministic legacy-agent reconciliation order invariance.
     * Tests that multiple eligible legacy agents for the same capability select the same winner
     * regardless of insertion order (lowest sort_order, then oldest id).
     */
    public function test_deterministic_legacy_agent_reconciliation_order_invariance(): void
    {
        $agentService = app(AgentService::class);

        // Clear active entries for 'finance'
        DB::table('ai_assistant_active_agents')->where('capability_key', 'finance')->delete();
        AIAssistantAgent::where('capability_key', 'finance')->forceDelete();

        // Scenario 1: Insert 3 agents in arbitrary/non-sorted order
        // Agent 1: sort 3, id will be lowest of these 3
        $agent1 = AIAssistantAgent::create([
            'name' => 'Finance C',
            'capability_key' => 'finance',
            'sort_order' => 3,
            'is_enabled' => true,
        ]);
        // Agent 2: sort 1 (winner by sort_order!)
        $agent2 = AIAssistantAgent::create([
            'name' => 'Finance A',
            'capability_key' => 'finance',
            'sort_order' => 1,
            'is_enabled' => true,
        ]);
        // Agent 3: sort 1, but created after Agent 2 (higher id)
        $agent3 = AIAssistantAgent::create([
            'name' => 'Finance B',
            'capability_key' => 'finance',
            'sort_order' => 1,
            'is_enabled' => true,
        ]);

        $agentService->reconcileActiveAgents();

        // Agent 2 must be the deterministic winner (sort_order = 1, lowest id among sort_order = 1)
        $activeFinance = DB::table('ai_assistant_active_agents')->where('capability_key', 'finance')->first();
        $this->assertNotNull($activeFinance);
        $this->assertEquals($agent2->id, $activeFinance->agent_id);

        // Duplicates must be disabled
        $this->assertTrue((bool) $agent2->fresh()->is_enabled);
        $this->assertFalse((bool) $agent1->fresh()->is_enabled);
        $this->assertFalse((bool) $agent3->fresh()->is_enabled);

        // Scenario 2: Existing valid authoritative assignment is preserved
        // Even if we re-enable Agent 3, if active table points to Agent 2, Agent 2 is preserved
        $agent3->update(['is_enabled' => true]);
        $agentService->reconcileActiveAgents();
        $this->assertEquals($agent2->id, DB::table('ai_assistant_active_agents')->where('capability_key', 'finance')->value('agent_id'));
    }
}
