<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthToken;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OpenRouterModelApiTest extends TestCase
{
    public function test_it_returns_configured_free_and_paid_text_chat_models(): void
    {
        Cache::flush();

        Config::set('openrouter.models', [
            'provider/free-model:free',
            'provider/paid-model',
            'provider/image-model',
        ]);

        $catalog = [
            [
                'id' => 'provider/free-model:free',
                'name' => 'Free model',
                'context_length' => 32000,
                'pricing' => ['prompt' => '0', 'completion' => '0'],
                'architecture' => [
                    'input_modalities' => ['text'],
                    'output_modalities' => ['text'],
                ],
                'endpoints' => ['/api/v1/chat/completions'],
            ],
            [
                'id' => 'provider/paid-model',
                'name' => 'Paid model',
                'context_length' => 64000,
                'pricing' => ['prompt' => '0.000001', 'completion' => '0.000002'],
                'architecture' => [
                    'input_modalities' => ['text'],
                    'output_modalities' => ['text'],
                ],
                'endpoints' => ['/api/v1/chat/completions'],
            ],
            [
                'id' => 'provider/image-model',
                'name' => 'Image model',
                'pricing' => ['prompt' => '0.000001', 'completion' => '0.000002'],
                'architecture' => [
                    'input_modalities' => ['image'],
                    'output_modalities' => ['text'],
                ],
                'endpoints' => ['/api/v1/chat/completions'],
            ],
            [
                'id' => 'provider/unconfigured-model',
                'name' => 'Unconfigured model',
                'pricing' => ['prompt' => '0.000001', 'completion' => '0.000002'],
                'architecture' => [
                    'input_modalities' => ['text'],
                    'output_modalities' => ['text'],
                ],
                'endpoints' => ['/api/v1/chat/completions'],
            ],
        ];

        Http::fake([
            'https://openrouter.ai/api/v1/models' => Http::response(['data' => $catalog], 200),
        ]);

        $this->withoutMiddleware(AuthToken::class)
            ->getJson('/api/models')
            ->assertOk()
            ->assertJsonCount(2, 'data.models')
            ->assertJsonPath('data.models.0.id', 'provider/free-model:free')
            ->assertJsonPath('data.models.0.is_free', true)
            ->assertJsonPath('data.models.1.id', 'provider/paid-model')
            ->assertJsonPath('data.models.1.pricing.prompt', '0.000001')
            ->assertJsonPath('data.models.1.is_free', false);

        Http::assertSent(
            fn(Request $request): bool => $request->url() === 'https://openrouter.ai/api/v1/models'
        );
    }

    public function test_it_returns_service_unavailable_when_openrouter_is_unavailable(): void
    {
        Cache::flush();
        Config::set('openrouter.models', ['provider/model-1:free']);

        Http::fake([
            'https://openrouter.ai/api/v1/models' => Http::response([], 503),
        ]);

        $this->withoutMiddleware(AuthToken::class)
            ->getJson('/api/models')
            ->assertStatus(503)
            ->assertJsonPath('success', false);
    }
}
