<?php

namespace Modules\AIAssistant\Tests\Unit\Insights;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\AIAssistant\DTO\InsightResult;
use Modules\AIAssistant\DTO\InsightSeverity;
use Modules\AIAssistant\Security\AssistantAccessContext;
use Modules\AIAssistant\Services\Insights\Evaluators\Business\BusinessAttentionSummaryEvaluator;
use Modules\AIAssistant\Services\Insights\InsightEvaluationService;
use Modules\AIAssistant\Services\Insights\InsightRegistry;
use Spatie\Permission\Models\Permission;
use Tests\Support\SeedsAiAssistantAccess;
use Tests\TestCase;

class BusinessAttentionSummaryEvaluatorTest extends TestCase
{
    use DatabaseTransactions, SeedsAiAssistantAccess;

    protected BusinessAttentionSummaryEvaluator $evaluator;
    protected InsightRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement("SET SESSION sql_mode=''");
        $this->enableAiAssistantForFixture();
        $this->registry = app(InsightRegistry::class);
        $this->evaluator = app(BusinessAttentionSummaryEvaluator::class);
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

    public function test_omits_unauthorized_domains_without_hints(): void
    {
        // User with ONLY inventory permissions (products-index)
        $productsPerm = Permission::firstOrCreate(['name' => 'products-index', 'guard_name' => 'web']);
        $roleId = DB::table('roles')->insertGetId([
            'name' => 'InventoryOnly_' . uniqid(),
            'guard_name' => 'web',
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('role_has_permissions')->insertOrIgnore([
            ['permission_id' => $productsPerm->id, 'role_id' => $roleId],
        ]);
        app()->make(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $user = $this->createUser($roleId);
        $accessContext = AssistantAccessContext::fromUser($user);

        $result = $this->evaluator->evaluate($accessContext);

        $this->assertNotNull($result);

        // Ensure evidence contains NO items from 'finance', 'receivables', 'payables', or 'expenses'
        foreach ($result->evidence as $item) {
            $this->assertNotEquals('finance', $item['specialist'] ?? '');
            $this->assertNotEquals('receivables', $item['category'] ?? '');
            $this->assertNotEquals('payables', $item['category'] ?? '');
            $this->assertNotEquals('expenses', $item['category'] ?? '');
        }

        // Summary text must not leak finance/sales hints
        $this->assertStringNotContainsString('Receivable', $result->summary);
        $this->assertStringNotContainsString('Supplier', $result->summary);
        $this->assertStringNotContainsString('Expense', $result->summary);
    }

    public function test_empty_attention_returns_info_with_has_condition_false(): void
    {
        // Mock evaluation service that returns no component insights
        $mockEvalService = $this->createMock(InsightEvaluationService::class);
        $mockEvalService->method('evaluateAll')->willReturn([]);

        $evaluator = new BusinessAttentionSummaryEvaluator($mockEvalService);
        $roleId = DB::table('roles')->insertGetId([
            'name' => 'Admin_' . uniqid(),
            'guard_name' => 'web',
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $user = $this->createUser($roleId);
        $accessContext = AssistantAccessContext::fromUser($user);

        $result = $evaluator->evaluate($accessContext);

        $this->assertNotNull($result);
        $this->assertEquals(InsightSeverity::INFO, $result->severity);
        $this->assertFalse($result->hasCondition);
        $this->assertEquals(0, $result->metrics['total_attention_items']);
    }
}
