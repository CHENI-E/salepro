<?php

namespace Modules\AIAssistant\Tests\Unit;

use InvalidArgumentException;
use Modules\AIAssistant\DTO\ProviderChatRequest;
use Modules\AIAssistant\DTO\ProviderChatResponse;
use Modules\AIAssistant\DTO\ProviderIntentRequest;
use Modules\AIAssistant\DTO\ProviderIntentResponse;
use Modules\AIAssistant\Entities\AIProviderSetting;
use Modules\AIAssistant\Contracts\AIProvider;
use Modules\AIAssistant\Services\AIProviderRegistry;
use PHPUnit\Framework\TestCase;

class AIProviderRegistryTest extends TestCase
{
    public function test_registry_registers_and_resolves_provider(): void
    {
        $provider = new class implements AIProvider {
            public function key(): string { return 'fake'; }
            public function chat(ProviderChatRequest $request, AIProviderSetting $setting): ProviderChatResponse
            {
                return new ProviderChatResponse('ok', 'fake');
            }

            public function resolveIntent(ProviderIntentRequest $request, AIProviderSetting $setting): ProviderIntentResponse
            {
                return new ProviderIntentResponse('sales_summary', resolved: true, provider: 'fake');
            }
        };

        $registry = new AIProviderRegistry();
        $registry->register($provider);

        $this->assertTrue($registry->has('fake'));
        $this->assertSame($provider, $registry->get('fake'));
        $this->assertSame(['fake'], $registry->keys());
    }

    public function test_registry_rejects_unknown_provider(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new AIProviderRegistry())->get('missing');
    }
}
