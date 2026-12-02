<?php

namespace Modules\AIAssistant\Tests\Unit;

use App\Models\GeneralSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\AIAssistant\Security\AssistantAccessContext;
use Modules\AIAssistant\Services\AgentCapabilityRegistry;
use Tests\TestCase;

class AgentCapabilityRegistryTest extends TestCase
{
    protected AgentCapabilityRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = new AgentCapabilityRegistry();
    }

    public function test_all_canonical_capabilities_are_registered(): void
    {
        $defs = $this->registry->definitions();

        $expectedKeys = [
            'business',
            'sales',
            'supply',
            'finance',
            'people',
            'restaurant',
        ];

        foreach ($expectedKeys as $key) {
            $this->assertArrayHasKey($key, $defs, "Capability '{$key}' must be registered.");
            $this->assertNotEmpty($defs[$key]['department']);
            $this->assertNotEmpty($defs[$key]['description']);
            $this->assertIsArray($defs[$key]['permissions']);
        }

        // Aspirational capabilities must not be present
        $this->assertArrayNotHasKey('manufacturing', $defs);
        $this->assertArrayNotHasKey('ecommerce', $defs);
    }

    public function test_core_capabilities_are_always_available_for_business(): void
    {
        $coreKeys = ['business', 'sales', 'supply', 'finance', 'people'];

        foreach ($coreKeys as $key) {
            $this->assertTrue(
                $this->registry->isAvailableForBusiness($key),
                "Core capability '{$key}' should always be available for business."
            );
        }
    }

    public function test_disabled_modules_suppresses_optional_capabilities(): void
    {
        if (!Schema::hasTable('general_settings')) {
            $this->markTestSkipped('general_settings table not available');
        }

        $existing = DB::table('general_settings')->first();
        $originalDisabled = $existing->disabled_modules ?? null;

        DB::table('general_settings')->updateOrInsert(['id' => 1], [
            'site_title' => 'SalePro',
            'currency' => 1,
            'staff_access' => 'all',
            'date_format' => 'd-m-Y',
            'theme' => 'default',
            'currency_position' => 'prefix',
            'disabled_modules' => 'restaurant,hrm',
        ]);

        $this->assertFalse(
            $this->registry->isAvailableForBusiness('restaurant'),
            'Restaurant capability must not be available when restaurant is disabled in settings.'
        );

        $this->assertTrue(
            $this->registry->isAvailableForBusiness('people'),
            'People capability must remain available as core even when hrm is in disabled_modules.'
        );

        // Restore
        DB::table('general_settings')->where('id', 1)->update([
            'disabled_modules' => $originalDisabled,
        ]);
    }

    public function test_user_accessibility_checks_business_and_permissions(): void
    {
        $admin = new User(['id' => 1, 'role_id' => 1]);
        $context = AssistantAccessContext::fromUser($admin);

        $this->assertTrue($this->registry->isAccessibleForUser('business', $context));
        $this->assertTrue($this->registry->isAccessibleForUser('sales', $context));

        // Unknown capability
        $this->assertFalse($this->registry->isAccessibleForUser('non_existent_domain', $context));
    }

    public function test_available_for_user_filters_accessible_only(): void
    {
        $admin = new User(['id' => 1, 'role_id' => 1]);
        $context = AssistantAccessContext::fromUser($admin);

        $userCaps = $this->registry->availableForUser($context);
        $this->assertIsArray($userCaps);
        $this->assertArrayHasKey('business', $userCaps);
        $this->assertArrayHasKey('sales', $userCaps);
    }
}
