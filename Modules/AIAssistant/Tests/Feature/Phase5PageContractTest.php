<?php

namespace Modules\AIAssistant\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;
use Illuminate\Support\Facades\Cache;
use Tests\Support\SeedsAiAssistantAccess;

class Phase5PageContractTest extends TestCase
{
    use DatabaseTransactions;
    use SeedsAiAssistantAccess;

    protected $adminUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableAiAssistantForFixture();
        $permission = Permission::firstOrCreate(['name' => 'ai-assistant-index', 'guard_name' => 'web']);
        
        $adminRole = Role::where('name', 'Admin')->first();
        if (!$adminRole) {
            \Illuminate\Support\Facades\DB::table('roles')->insert(['name' => 'Admin', 'guard_name' => 'web', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $adminRole = Role::where('name', 'Admin')->first();
        }
        $this->grantAiAssistantAccess((int) $adminRole->id);
        
        \Illuminate\Support\Facades\DB::table('role_has_permissions')->insertOrIgnore([
            ['permission_id' => $permission->id, 'role_id' => $adminRole->id],
        ]);

        app()->make(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $this->adminUser = User::create([
            'name' => 'Admin User',
            'email' => 'admin' . uniqid() . '@example.com',
            'phone' => '123456789' . rand(100, 999),
            'password' => bcrypt('password'),
            'role_id' => $adminRole->id,
            'is_active' => true,
            'is_deleted' => false
        ]);
        \Illuminate\Support\Facades\DB::table('general_settings')
            ->where('id', 1)
            ->update(['staff_access' => 'warehouse']);
        Cache::forget('general_setting');
        Cache::forget('currency');
        
        $role_has_permissions_list = \Illuminate\Support\Facades\DB::table('permissions')
                ->join('role_has_permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
                ->where('role_id', $adminRole->id)
                ->get();
        Cache::put("role_has_permissions_list{$adminRole->id}", $role_has_permissions_list);
        \Illuminate\Support\Facades\View::share('role_has_permissions_list', $role_has_permissions_list);
        \Illuminate\Support\Facades\View::share('alert_product', 0);
        \Illuminate\Support\Facades\View::share('dso_alert_product_no', 0);
        \Illuminate\Support\Facades\View::share('expire_alert_products', 0);
        \Illuminate\Support\Facades\View::share('languages', collect());
        \Illuminate\Support\Facades\View::share('theme_font', 'Nunito');
        \Illuminate\Support\Facades\View::share('theme', 'light');
        \Illuminate\Support\Facades\View::share('theme_color', '#5643d2');
        \Illuminate\Support\Facades\View::share('currency', (object)['code' => 'USD']);


        \Illuminate\Support\Facades\Gate::before(function ($user, $ability) {
            $permissions = app(\App\Services\PermissionService::class)->getAuthenticatedUserPermissions();
            return in_array($ability, $permissions, true) ? true : null;
        });
    }

    public function test_page_contract_and_suggestions()
    {
        $response = $this->actingAs($this->adminUser)
                         ->withCookie('theme_font', 'Nunito')
                         ->withCookie('theme', 'light')
                         ->withCookie('theme_color', '#5643d2')
                         ->get(route('ai-assistant.index'));

        $response->assertStatus(200);        
        // Assert compact suggestion bar and authorized serialized suggestion catalog.
        $response->assertSee('id="aiChipsBar"', false);
        $response->assertSee('"id":"daily_snapshot"', false);
        $response->assertSee('"id":"sales_today"', false);
        $response->assertSee('"id":"top_selling_products"', false);
        $response->assertSee('"id":"low_stock_alerts"', false);
        $response->assertSee('"id":"purchase_summary"', false);
        $response->assertSee('"id":"cash_bank_balances"', false);
        $response->assertSee('"id":"customer_dues"', false);

        // Assert Accessibility Regions
        $response->assertSee('aria-live="polite"', false);
        $response->assertSee('aria-label="Conversation History"', false);

    }
}
