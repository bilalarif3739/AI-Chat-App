<?php

namespace Tests\Unit;

use App\Services\OpenRouterService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OpenRouterServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.openrouter.base_url' => 'https://openrouter.test/api/v1']);
    }

    public function test_it_returns_the_available_openrouter_models(): void
    {
        Http::fake([
            'https://openrouter.test/api/v1/models' => Http::response([
                'data' => [
                    ['id' => 'provider/model', 'name' => 'Model', 'context_length' => 4096, 'extra' => 'ignored'],
                ],
            ]),
        ]);

        $models = app(OpenRouterService::class)->models();

        $this->assertSame([
            ['id' => 'provider/model', 'name' => 'Model', 'context_length' => 4096],
        ], $models);
    }

    public function test_it_sends_chat_history_to_openrouter_and_returns_the_assistant_content(): void
    {
        Http::fake([
            'https://openrouter.test/api/v1/chat/completions' => Http::response([
                'choices' => [
                    ['message' => ['content' => 'Hello from the model.']],
                ],
            ]),
        ]);

        $content = app(OpenRouterService::class)->complete(
            'sk-or-test-secret',
            'provider/model',
            [
                ['role' => 'user', 'content' => 'Hello'],
            ],
            0.4,
        );

        $this->assertSame('Hello from the model.', $content);
        Http::assertSent(static fn (Request $request): bool => $request->hasHeader(
            'Authorization',
            'Bearer sk-or-test-secret',
        ) && $request['model'] === 'provider/model'
            && $request['messages'][0]['content'] === 'Hello'
            && $request['temperature'] === 0.4);
    }

    public function test_it_yields_openrouter_stream_deltas(): void
    {
        Http::fake([
            'https://openrouter.test/api/v1/chat/completions' => Http::response(
                "data: {\"choices\":[{\"delta\":{\"content\":\"Hi\"}}]}\n\n".
                "data: {\"choices\":[{\"delta\":{\"content\":\" there\"}}]}\n\n".
                "data: [DONE]\n\n",
                200,
                ['Content-Type' => 'text/event-stream'],
            ),
        ]);

        $deltas = iterator_to_array(app(OpenRouterService::class)->stream(
            'sk-or-test-secret',
            'provider/model',
            [['role' => 'user', 'content' => 'Say hi']],
        ));

        $this->assertSame(['Hi', ' there'], array_values($deltas));
    }
}
