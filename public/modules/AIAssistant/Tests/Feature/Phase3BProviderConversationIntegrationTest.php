<?php

namespace Modules\AIAssistant\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use Modules\AIAssistant\DTO\AssistantResponseData;
use Modules\AIAssistant\Entities\AIConversation;
use Modules\AIAssistant\Entities\AIMessage;
use Modules\AIAssistant\Services\ExternalReasoningService;
use Tests\Support\SeedsAiAssistantAccess;
use Tests\TestCase;

class Phase3BProviderConversationIntegrationTest extends TestCase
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
            'name' => 'Phase 3B User',
            'email' => 'phase3b_'.uniqid().'@example.com',
            'phone' => '123456789'.random_int(100, 999),
            'password' => bcrypt('password'),
            'role_id' => 1,
            'is_active' => true,
            'is_deleted' => false,
        ]);

        DB::table('general_settings')->where('id', 1)->update([
            'staff_access' => 'all',
        ]);
        Cache::forget('general_setting');
        Cache::forget('role_has_permissions_list1');
    }

    public function test_external_reasoning_receives_recent_same_conversation_history_outside_inner_persistence_transaction(): void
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
            'content' => 'How were sales yesterday?',
            'response_type' => 'text',
            'metadata' => [],
        ]);
        AIMessage::create([
            'conversation_id' => $conversation->id,
            'role' => 'assistant',
            'content' => 'Yesterday sales were summarized from SalePro.',
            'response_type' => 'text',
            'metadata' => [],
        ]);

        $baselineTransactionLevel = DB::transactionLevel();

        $mock = Mockery::mock(ExternalReasoningService::class);
        $mock->shouldReceive('enhance')
            ->once()
            ->withArgs(function ($prompt, $structuredResponse, $user, $agent, $history) use ($baselineTransactionLevel) {
                $this->assertSame($baselineTransactionLevel, DB::transactionLevel(), 'Provider reasoning must run outside the inner persistence transaction.');
                $this->assertSame('show todays sales', $prompt);
                $this->assertSame($this->user->id, $user->id);
                $this->assertCount(2, $history);
                $this->assertSame('How were sales yesterday?', $history[0]['content']);
                $this->assertSame('Yesterday sales were summarized from SalePro.', $history[1]['content']);

                return $structuredResponse instanceof AssistantResponseData;
            })
            ->andReturnUsing(function ($prompt, AssistantResponseData $structuredResponse) {
                return new AssistantResponseData(
                    textSummary: 'Provider-enhanced explanation based only on the SalePro result.',
                    responseType: $structuredResponse->responseType,
                    cards: $structuredResponse->cards,
                    table: $structuredResponse->table,
                    links: $structuredResponse->links,
                    warnings: $structuredResponse->warnings,
                    errors: $structuredResponse->errors,
                    metadata: array_merge($structuredResponse->metadata, [
                        'provider_enhanced' => true,
                        'provider' => 'openai',
                        'provider_model' => 'test-model',
                        'provider_response_id' => 'resp_phase3b',
                    ]),
                    status: $structuredResponse->status,
                    skill: $structuredResponse->skill,
                    specialist: $structuredResponse->specialist,
                    suggestedFollowups: $structuredResponse->suggestedFollowups
                );
            });

        $this->app->instance(ExternalReasoningService::class, $mock);

        $response = $this->actingAs($this->user)
            ->postJson(route('ai-assistant.conversations.prompt', $conversation->id), [
                'prompt' => 'show todays sales',
            ]);

        $response->assertOk();
        $response->assertJsonPath('response.metadata.provider_enhanced', true);
        $response->assertJsonPath('response.metadata.provider', 'openai');

        $conversation->refresh();
        $this->assertSame('openai', $conversation->provider);
        $this->assertSame('provider_enhanced', $conversation->mode);

        $latestAssistant = $conversation->messages()->where('role', 'assistant')->orderByDesc('id')->firstOrFail();
        $this->assertSame('Provider-enhanced explanation based only on the SalePro result.', $latestAssistant->content);
        $this->assertTrue((bool) data_get($latestAssistant->metadata, 'provider_enhanced'));
        $this->assertSame('openai', data_get($latestAssistant->metadata, 'provider'));
        $this->assertSame('test-model', data_get($latestAssistant->metadata, 'provider_model'));
    }
}
