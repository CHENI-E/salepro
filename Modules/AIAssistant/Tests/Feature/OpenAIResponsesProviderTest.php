<?php

namespace Modules\AIAssistant\Tests\Feature;

use Illuminate\Support\Facades\Http;
use Modules\AIAssistant\DTO\ProviderChatRequest;
use Modules\AIAssistant\DTO\ProviderIntentRequest;
use Modules\AIAssistant\Entities\AIProviderSetting;
use Modules\AIAssistant\Services\Providers\OpenAIResponsesProvider;
use Tests\TestCase;

class OpenAIResponsesProviderTest extends TestCase
{
    public function test_openai_provider_uses_responses_api_and_parses_usage(): void
    {
        config()->set('aiassistant.providers.openai.base_url', 'https://api.openai.com/v1');
        config()->set('aiassistant.providers.openai.timeout_seconds', 10);
        config()->set('aiassistant.providers.openai.max_output_tokens', 400);

        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response([
                'id' => 'resp_test_123',
                'status' => 'completed',
                'model' => 'test-model',
                'output' => [[
                    'type' => 'message',
                    'role' => 'assistant',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => 'Sales are up based on the supplied SalePro facts.',
                    ]],
                ]],
                'usage' => [
                    'input_tokens' => 100,
                    'output_tokens' => 20,
                    'total_tokens' => 120,
                ],
            ], 200),
        ]);

        $setting = new AIProviderSetting([
            'provider' => 'openai',
            'api_key' => 'sk-test-not-real',
            'model' => 'test-model',
            'is_enabled' => true,
        ]);

        $result = (new OpenAIResponsesProvider())->chat(
            new ProviderChatRequest(
                userPrompt: 'How are sales?',
                saleProFacts: ['summary' => 'Sales increased 10%.']
            ),
            $setting
        );

        $this->assertSame('openai', $result->provider);
        $this->assertSame('resp_test_123', $result->responseId);
        $this->assertSame(120, $result->totalTokens);
        $this->assertStringContainsString('Sales are up', $result->text);

        Http::assertSent(function ($request) {
            $body = $request->data();

            return $request->url() === 'https://api.openai.com/v1/responses'
                && $request->hasHeader('Authorization', 'Bearer sk-test-not-real')
                && ($body['store'] ?? null) === false
                && ($body['model'] ?? null) === 'test-model'
                && isset($body['instructions'])
                && isset($body['input']);
        });
    }

    public function test_openai_provider_resolves_follow_up_intent_as_constrained_json(): void
    {
        config()->set('aiassistant.providers.openai.base_url', 'https://api.openai.com/v1');
        config()->set('aiassistant.providers.openai.timeout_seconds', 10);
        config()->set('aiassistant.providers.intent_max_output_tokens', 300);

        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response([
                'id' => 'resp_intent_123',
                'status' => 'completed',
                'model' => 'test-model',
                'output' => [[
                    'type' => 'message',
                    'role' => 'assistant',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => '{"resolved":true,"skill":"sales_comparison","period":"last_month","limit":null,"reason":"follow-up comparison"}',
                    ]],
                ]],
                'usage' => [
                    'input_tokens' => 80,
                    'output_tokens' => 18,
                    'total_tokens' => 98,
                ],
            ], 200),
        ]);

        $setting = new AIProviderSetting([
            'provider' => 'openai',
            'api_key' => 'sk-test-not-real',
            'model' => 'test-model',
            'is_enabled' => true,
        ]);

        $result = (new OpenAIResponsesProvider())->resolveIntent(
            new ProviderIntentRequest(
                userPrompt: 'compare that with last month',
                candidateSkills: [
                    ['skill' => 'sales_comparison', 'specialty' => 'sales', 'description' => 'Compare sales periods.'],
                ],
                conversationHistory: [
                    ['role' => 'user', 'content' => 'How were sales this month?'],
                    ['role' => 'assistant', 'content' => 'Sales summary returned from SalePro.'],
                ]
            ),
            $setting
        );

        $this->assertTrue($result->resolved);
        $this->assertSame('sales_comparison', $result->skill);
        $this->assertSame('last_month', $result->period);
        $this->assertSame(98, $result->totalTokens);
    }

}
