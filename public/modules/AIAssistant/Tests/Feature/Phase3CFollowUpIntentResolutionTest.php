<?php

namespace Modules\AIAssistant\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use Modules\AIAssistant\Entities\AIConversation;
use Modules\AIAssistant\Entities\AIMessage;
use Modules\AIAssistant\Services\ProviderIntentResolutionService;
use Tests\Support\SeedsAiAssistantAccess;
use Tests\TestCase;

class Phase3CFollowUpIntentResolutionTest extends TestCase
{
    use DatabaseTransactions, SeedsAiAssistantAccess;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableAiAssistantForFixture();

        DB::table('roles')->updateOrInsert(['id' => 1], [
            'name' => 'Admin',
            'guard_name' => 'web',
            'is_active' => 1,
        ]);
        $this->grantAiAssistantAccess(1);

        foreach (['sales-index', 'products-index'] as $permissionName) {
            $permissionId = DB::table('permissions')->where('name', $permissionName)->value('id');
            if (!$permissionId) {
                $permissionId = DB::table('permissions')->insertGetId([
                    'name' => $permissionName,
                    'guard_name' => 'web',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            DB::table('role_has_permissions')->updateOrInsert([
                'permission_id' => $permissionId,
                'role_id' => 1,
            ]);
        }

        $this->user = User::create([
            'name' => 'Phase 3C User',
            'email' => 'phase3c_'.uniqid().'@example.com',
            'phone' => '123456789'.random_int(100, 999),
            'password' => bcrypt('password'),
            'role_id' => 1,
            'is_active' => true,
            'is_deleted' => false,
        ]);

        DB::table('general_settings')->where('id', 1)->update(['staff_access' => 'all']);
        Cache::forget('general_setting');
        Cache::forget('role_has_permissions_list1');
    }

    public function test_unmatched_follow_up_can_be_resolved_to_authorized_deterministic_skill(): void
    {
        $conversation = AIConversation::create([
            'user_id' => $this->user->id,
            'provider' => 'structured',
            'mode' => 'structured',
            'title' => 'Sales discussion',
        ]);

        AIMessage::create([
            'conversation_id' => $conversation->id,
            'role' => 'user',
            'content' => 'How were sales this month?',
            'response_type' => 'text',
            'metadata' => [],
        ]);
        AIMessage::create([
            'conversation_id' => $conversation->id,
            'role' => 'assistant',
            'content' => 'SalePro returned the current sales summary.',
            'response_type' => 'text',
            'metadata' => [],
        ]);

        $mock = Mockery::mock(ProviderIntentResolutionService::class);
        $mock->shouldReceive('resolve')
            ->once()
            ->withArgs(function ($prompt, $user, $accessContext, $agent, $history) {
                $this->assertSame('compare that with last month', $prompt);
                $this->assertSame($this->user->id, $user->id);
                $this->assertCount(2, $history);
                return true;
            })
            ->andReturn([
                'skill' => 'sales_comparison',
                'parameters' => [
                    'date_range' => [
                        'period' => 'last_month',
                        'start_date' => now()->subMonth()->startOfMonth()->toDateString(),
                        'end_date' => now()->subMonth()->endOfMonth()->toDateString(),
                    ],
                ],
                'provider' => 'openai',
            ]);

        $this->app->instance(ProviderIntentResolutionService::class, $mock);

        $response = $this->actingAs($this->user)
            ->postJson(route('ai-assistant.conversations.prompt', $conversation->id), [
                'prompt' => 'compare that with last month',
            ]);

        $response->assertOk();
        $this->assertSame(
            'sales_comparison',
            $response->json('response.skill') ?? $response->json('response.metadata.skill')
        );
    }

    public function test_direct_supported_prompt_does_not_call_provider_intent_resolver(): void
    {
        $conversation = AIConversation::create([
            'user_id' => $this->user->id,
            'provider' => 'structured',
            'mode' => 'structured',
            'title' => 'Direct sales',
        ]);

        $mock = Mockery::mock(ProviderIntentResolutionService::class);
        $mock->shouldNotReceive('resolve');
        $this->app->instance(ProviderIntentResolutionService::class, $mock);

        $response = $this->actingAs($this->user)
            ->postJson(route('ai-assistant.conversations.prompt', $conversation->id), [
                'prompt' => 'sales summary',
            ]);

        $response->assertOk();
    }
}
