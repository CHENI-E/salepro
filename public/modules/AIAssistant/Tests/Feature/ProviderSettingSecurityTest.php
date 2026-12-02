<?php

namespace Modules\AIAssistant\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\AIAssistant\Entities\AIProviderSetting;
use Tests\Support\SeedsAiAssistantAccess;
use Tests\TestCase;

class ProviderSettingSecurityTest extends TestCase
{
    use DatabaseTransactions, SeedsAiAssistantAccess;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement("SET SESSION sql_mode=''");
        $this->enableAiAssistantForFixture();
        $this->artisan('migrate', ['--path' => 'Modules/AIAssistant/Database/Migrations', '--force' => true]);

        DB::table('general_settings')->updateOrInsert(['id' => 1], [
            'site_title' => 'SalePro',
            'site_logo' => 'logo.png',
            'currency' => 1,
            'staff_access' => 'all',
        ]);
        Cache::forget('general_setting');
    }

    public function test_provider_api_never_returns_api_key(): void
    {
        $user = $this->makeUser(1, 'admin_provider_'.uniqid().'@example.com');
        $this->grantAiAssistantAccess(1);

        AIProviderSetting::create([
            'tenant_id' => null,
            'provider' => 'openai',
            'api_key' => 'sk-secret-value-that-must-never-leak',
            'model' => 'test-model',
            'is_enabled' => true,
        ]);

        $response = $this->actingAs($user)->getJson(route('ai-assistant.providers.index'));
        $response->assertOk();
        $json = $response->getContent();

        $this->assertStringNotContainsString('sk-secret-value-that-must-never-leak', $json);
        $this->assertArrayNotHasKey('api_key', $response->json('data.0'));
        $this->assertArrayNotHasKey('api_key_encrypted', $response->json('data.0'));
        $this->assertTrue((bool) $response->json('data.0.has_api_key'));
    }

    public function test_non_manager_cannot_update_provider_credentials(): void
    {
        $roleId = 91;
        DB::table('roles')->updateOrInsert(['id' => $roleId], [
            'name' => 'Provider Restricted '.$roleId,
            'guard_name' => 'web',
            'is_active' => true,
        ]);
        $this->grantAiAssistantAccess($roleId);

        $user = $this->makeUser($roleId, 'restricted_provider_'.uniqid().'@example.com');

        $response = $this->actingAs($user)->putJson(route('ai-assistant.providers.update', ['provider' => 'openai']), [
            'api_key' => 'sk-nope',
            'model' => 'test-model',
            'is_enabled' => true,
        ]);

        $response->assertStatus(403);
        $this->assertDatabaseMissing('ai_provider_settings', ['provider' => 'openai']);
    }

    private function makeUser(int $roleId, string $email): User
    {
        DB::table('roles')->updateOrInsert(['id' => $roleId], [
            'name' => $roleId === 1 ? 'Admin' : 'Role '.$roleId,
            'guard_name' => 'web',
            'is_active' => true,
        ]);

        return User::create([
            'name' => 'Provider Test User',
            'email' => $email,
            'phone' => '123456789',
            'password' => bcrypt('password'),
            'role_id' => $roleId,
            'is_active' => true,
            'is_deleted' => false,
        ]);
    }
}
