<?php

namespace Modules\AIAssistant\Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\AIAssistant\Entities\AIAssistantAgent;
use Modules\AIAssistant\Entities\AIConversation;
use Modules\AIAssistant\Entities\AIMessage;
use Modules\AIAssistant\Services\AgentService;
use Modules\AIAssistant\Services\LocalizedIntentMatcher;
use Spatie\Permission\Models\Permission;
use Tests\Support\SeedsAiAssistantAccess;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class ConfigurableAgentTest extends TestCase
{
    use DatabaseTransactions;
    use SeedsAiAssistantAccess;

    protected User $adminUser;
    protected User $standardUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableAiAssistantForFixture();

        // Ensure roles exist
        DB::table('roles')->updateOrInsert(['id' => 1], ['name' => 'Admin', 'guard_name' => 'web', 'is_active' => true]);
        DB::table('roles')->updateOrInsert(['id' => 4], ['name' => 'Staff', 'guard_name' => 'web', 'is_active' => true]);

        // Grant AI access to roles
        $this->grantAiAssistantAccess(1);
        $this->grantAiAssistantAccess(4);

        // Ensure migrations and tables exist
        require_once base_path('Modules/AIAssistant/Database/Migrations/2026_07_02_000000_create_ai_conversations_table.php');
        require_once base_path('Modules/AIAssistant/Database/Migrations/2026_07_02_181649_create_ai_messages_table.php');
        require_once base_path('Modules/AIAssistant/Database/Migrations/2026_10_03_000000_create_ai_assistant_agents_table.php');

        if (!Schema::hasTable('ai_conversations')) {
            (new \CreateAiConversationsTable())->up();
        }
        if (!Schema::hasTable('ai_messages')) {
            (new \CreateAiMessagesTable())->up();
        }
        (new \CreateAiAssistantAgentsTable())->up();

        // Ensure default general setting exists
        DB::table('general_settings')->updateOrInsert(['id' => 1], [
            'site_title' => 'SalePro Test',
            'currency' => 1,
            'staff_access' => 'all',
            'date_format' => 'd-m-Y',
            'theme' => 'default',
            'currency_position' => 'prefix',
            'disabled_modules' => null,
        ]);

        // Users
        $this->adminUser = User::create([
            'name'       => 'Admin Tester',
            'email'      => 'admin_' . uniqid() . '@example.com',
            'phone'      => '123456789',
            'password'   => bcrypt('secret'),
            'role_id'    => 1, // Admin
            'is_active'  => true,
            'is_deleted' => false,
        ]);

        $this->standardUser = User::create([
            'name'       => 'Standard Staff',
            'email'      => 'staff_' . uniqid() . '@example.com',
            'phone'      => '987654321',
            'password'   => bcrypt('secret'),
            'role_id'    => 4, // Non-admin staff
            'is_active'  => true,
            'is_deleted' => false,
        ]);

        // Reset agent state cleanly for test isolation
        AIAssistantAgent::withTrashed()->forceDelete();
        if (Schema::hasTable('ai_assistant_active_agents')) {
            DB::table('ai_assistant_active_agents')->delete();
        }

        // Ensure default seeded agents exist
        app(AgentService::class)->ensureDefaultAgents();
    }

    protected function tearDown(): void
    {
        AIAssistantAgent::withTrashed()->forceDelete();
        if (Schema::hasTable('ai_assistant_active_agents')) {
            DB::table('ai_assistant_active_agents')->delete();
        }
        app(AgentService::class)->ensureDefaultAgents();

        parent::tearDown();
    }

    public function test_default_agents_are_seeded_with_expected_capabilities(): void
    {
        $agents = AIAssistantAgent::all()->keyBy('capability_key');

        $this->assertArrayHasKey('business', $agents);
        $this->assertEquals('Salama', $agents['business']->name);
        $this->assertTrue((bool) $agents['business']->is_enabled);

        $this->assertArrayHasKey('sales', $agents);
        $this->assertEquals('Jason', $agents['sales']->name);
        $this->assertTrue((bool) $agents['sales']->is_enabled);

        $this->assertArrayHasKey('supply', $agents);
        $this->assertEquals('Abdul', $agents['supply']->name);
        $this->assertTrue((bool) $agents['supply']->is_enabled);

        $this->assertArrayHasKey('finance', $agents);
        $this->assertEquals('Nora', $agents['finance']->name);
        $this->assertTrue((bool) $agents['finance']->is_enabled);
    }

    public function test_admin_can_list_agents_via_api(): void
    {
        $response = $this->actingAs($this->adminUser)
            ->getJson(route('ai-assistant.agents.index'));

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'data' => [
                '*' => ['id', 'name', 'capability_key', 'department', 'initials', 'is_enabled'],
            ],
            'capabilities',
            'can_manage',
        ]);
        $this->assertTrue($response->json('can_manage'));
    }

    public function test_non_admin_without_permission_cannot_manage_agents(): void
    {
        // Try creating an agent as standard user without permission
        $createRes = $this->actingAs($this->standardUser)
            ->postJson(route('ai-assistant.agents.store'), [
                'name' => 'Intruder Agent',
                'capability_key' => 'sales',
                'is_enabled' => false,
            ]);

        $createRes->assertStatus(403);

        $agent = AIAssistantAgent::where('capability_key', 'sales')->first();

        // Try updating
        $updateRes = $this->actingAs($this->standardUser)
            ->putJson(route('ai-assistant.agents.update', $agent->id), [
                'name' => 'Hacked Name',
                'capability_key' => 'sales',
            ]);

        $updateRes->assertStatus(403);

        // Try toggling status
        $toggleRes = $this->actingAs($this->standardUser)
            ->patchJson(route('ai-assistant.agents.toggle-status', $agent->id));

        $toggleRes->assertStatus(403);

        // Try deleting
        $deleteRes = $this->actingAs($this->standardUser)
            ->deleteJson(route('ai-assistant.agents.destroy', $agent->id));

        $deleteRes->assertStatus(403);
    }

    public function test_admin_can_create_new_agent_and_enforces_single_active_per_capability(): void
    {
        // An active sales agent (Jason) already exists
        $duplicateActiveRes = $this->actingAs($this->adminUser)
            ->postJson(route('ai-assistant.agents.store'), [
                'name' => 'Alex',
                'capability_key' => 'sales',
                'is_enabled' => true,
            ]);

        $duplicateActiveRes->assertStatus(422);
        $duplicateActiveRes->assertJsonValidationErrors(['capability_key']);

        // Creating an inactive agent for sales is allowed
        $inactiveRes = $this->actingAs($this->adminUser)
            ->postJson(route('ai-assistant.agents.store'), [
                'name' => 'Alex Inactive',
                'capability_key' => 'sales',
                'is_enabled' => false,
                'description' => 'Backup sales specialist',
            ]);

        $inactiveRes->assertStatus(201);
        $this->assertEquals('Alex Inactive', $inactiveRes->json('data.name'));
        $this->assertFalse((bool) $inactiveRes->json('data.is_enabled'));
    }

    public function test_cannot_create_agent_for_disabled_module_capability(): void
    {
        // Disable restaurant in general_settings
        DB::table('general_settings')->where('id', 1)->update([
            'disabled_modules' => 'restaurant',
        ]);

        $res = $this->actingAs($this->adminUser)
            ->postJson(route('ai-assistant.agents.store'), [
                'name' => 'Chef Pierre',
                'capability_key' => 'restaurant',
                'is_enabled' => false,
            ]);

        $res->assertStatus(422);
        $res->assertJsonValidationErrors(['capability_key']);

        // Restore
        DB::table('general_settings')->where('id', 1)->update([
            'disabled_modules' => null,
        ]);
    }

    public function test_admin_can_update_and_rename_agent_without_breaking_routing(): void
    {
        $salesAgent = AIAssistantAgent::where('capability_key', 'sales')->first();
        $this->assertNotNull($salesAgent);

        $updateRes = $this->actingAs($this->adminUser)
            ->putJson(route('ai-assistant.agents.update', $salesAgent->id), [
                'name' => 'Alexandra',
                'capability_key' => 'sales',
                'description' => 'Senior Sales & Revenue Director',
                'is_enabled' => true,
            ]);

        $updateRes->assertStatus(200);
        $this->assertEquals('Alexandra', $updateRes->json('data.name'));

        // Renamed agent routes properly
        $intent = LocalizedIntentMatcher::resolve('ask alexandra today sales');
        $this->assertEquals('sales_summary', $intent);

        // Stable key routing also remains intact
        $stableIntent = LocalizedIntentMatcher::resolve('ask sales today sales');
        $this->assertEquals('sales_summary', $stableIntent);
    }

    public function test_admin_can_toggle_agent_status(): void
    {
        $financeAgent = AIAssistantAgent::where('capability_key', 'finance')->first();
        $this->assertTrue((bool) $financeAgent->is_enabled);

        // Disable
        $toggleRes = $this->actingAs($this->adminUser)
            ->patchJson(route('ai-assistant.agents.toggle-status', $financeAgent->id));

        $toggleRes->assertStatus(200);
        $this->assertFalse((bool) $toggleRes->json('data.is_enabled'));

        // Enable back
        $enableRes = $this->actingAs($this->adminUser)
            ->patchJson(route('ai-assistant.agents.toggle-status', $financeAgent->id));

        $enableRes->assertStatus(200);
        $this->assertTrue((bool) $enableRes->json('data.is_enabled'));
    }

    public function test_admin_can_soft_delete_agent(): void
    {
        $agent = AIAssistantAgent::create([
            'name' => 'Temporary Agent',
            'capability_key' => 'supply',
            'is_enabled' => false,
        ]);

        $deleteRes = $this->actingAs($this->adminUser)
            ->deleteJson(route('ai-assistant.agents.destroy', $agent->id));

        $deleteRes->assertStatus(200);
        $this->assertTrue($deleteRes->json('success'));

        $this->assertSoftDeleted('ai_assistant_agents', ['id' => $agent->id]);
    }

    public function test_conversation_preserves_agent_snapshot_on_creation_and_append(): void
    {
        $salesAgent = AIAssistantAgent::where('capability_key', 'sales')->first();

        // 1. Create conversation with selected agent
        $createRes = $this->actingAs($this->adminUser)
            ->postJson(route('ai-assistant.conversations.store'), [
                'prompt' => 'intent:sales_today',
                'agent_id' => $salesAgent->id,
                'specialist' => 'sales',
            ]);

        $createRes->assertStatus(200);
        $conversationId = $createRes->json('conversation.id');
        $this->assertNotNull($conversationId);
        $this->assertEquals($salesAgent->id, $createRes->json('conversation.agent_id'));
        $this->assertEquals('sales', $createRes->json('conversation.specialist_key'));

        // Check message snapshot
        $messages = AIMessage::where('conversation_id', $conversationId)->get();
        $assistantMsg = $messages->firstWhere('role', 'assistant');
        $this->assertNotNull($assistantMsg);
        $this->assertEquals($salesAgent->name, $assistantMsg->metadata['agent_name'] ?? null);
        $this->assertEquals('sales', $assistantMsg->metadata['specialist_key'] ?? null);

        // 2. Rename the agent in database
        $salesAgent->update(['name' => 'Renamed Salesperson']);

        // 3. Historical conversation and messages still preserve their recorded snapshot
        $fetchedConv = AIConversation::findOrFail($conversationId);
        $this->assertEquals($salesAgent->id, $fetchedConv->agent_id);

        $existingMsg = AIMessage::find($assistantMsg->id);
        $this->assertNotEquals('Renamed Salesperson', $existingMsg->metadata['agent_name'] ?? null);
    }
}
