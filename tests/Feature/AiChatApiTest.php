<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\OpenRouterCredential;
use App\Models\User;
use App\Models\UserToken;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiChatApiTest extends TestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');

        Artisan::call('migrate:fresh', ['--database' => 'sqlite', '--force' => true]);
        $this->user = User::create([
            'name' => 'Chat User',
            'email' => 'chat-user@example.test',
            'password' => 'Password123!',
            'role' => 'user',
        ]);

        $token = UserToken::generatePlainTextToken();
        UserToken::create([
            'user_id' => $this->user->getKey(),
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addHour(),
        ]);

        $this->withHeader('AuthorizationKey', $token);
    }

    public function test_it_saves_the_user_key_encrypted_and_only_returns_a_hint(): void
    {
        $apiKey = 'sk-or-v1-test-secret';

        $this->putJson('/api/openrouter/key', ['api_key' => $apiKey])
            ->assertOk()
            ->assertJsonPath('data.configured', true)
            ->assertJsonPath('data.key_hint', '****************cret')
            ->assertJsonMissing(['api_key' => $apiKey]);

        $credential = OpenRouterCredential::firstOrFail();
        $this->assertNotSame($apiKey, $credential->getRawOriginal('api_key'));
        $this->assertSame($apiKey, $credential->api_key);
    }

    public function test_a_user_cannot_read_another_users_conversation(): void
    {
        $ownedConversation = $this->user->conversations()->create(['title' => 'My conversation']);
        $anotherUser = User::create([
            'name' => 'Other User',
            'email' => 'other-user@example.test',
            'password' => 'Password123!',
            'role' => 'user',
        ]);
        $conversation = Conversation::create([
            'user_id' => $anotherUser->getKey(),
            'title' => 'Private conversation',
        ]);

        $this->getJson('/api/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.title', 'My conversation')
            ->assertJsonPath('pagination.total', 1);
        $this->getJson('/api/conversations/'.$conversation->getKey().'/messages')
            ->assertNotFound();
        $this->assertSame($this->user->getKey(), $ownedConversation->fresh()->user_id);
    }

    public function test_it_stores_a_chat_response_and_regenerates_the_latest_assistant_message(): void
    {
        OpenRouterCredential::create([
            'user_id' => $this->user->getKey(),
            'api_key' => 'sk-or-v1-test-secret',
        ]);
        $conversation = $this->user->conversations()->create(['title' => 'Greeting']);
        Http::fake([
            'https://openrouter.ai/api/v1/chat/completions' => Http::sequence()
                ->push(['choices' => [['message' => ['content' => 'First reply']]]])
                ->push(['choices' => [['message' => ['content' => 'Regenerated reply']]]]),
        ]);

        $this->postJson('/api/conversations/'.$conversation->getKey().'/messages', [
            'content' => 'Say hello',
            'model' => 'provider/model',
        ])
            ->assertCreated()
            ->assertJsonPath('data.assistant_message.content', 'First reply');
        $this->getJson('/api/conversations/'.$conversation->getKey().'/messages')
            ->assertOk()
            ->assertJsonPath('data.0.role', 'user')
            ->assertJsonPath('data.1.role', 'assistant')
            ->assertJsonPath('pagination.total', 2);

        $assistantMessage = $conversation->messages()->where('role', 'assistant')->firstOrFail();
        $this->postJson(
            '/api/conversations/'.$conversation->getKey().'/messages/'.$assistantMessage->getKey().'/regenerate',
        )
            ->assertOk()
            ->assertJsonPath('data.assistant_message.content', 'Regenerated reply');

        $this->assertSame(2, $conversation->messages()->count());
        $this->assertSame('Regenerated reply', $assistantMessage->fresh()->content);
        Http::assertSentCount(2);
    }

    public function test_it_streams_assistant_deltas_and_persists_the_completed_response(): void
    {
        OpenRouterCredential::create([
            'user_id' => $this->user->getKey(),
            'api_key' => 'sk-or-v1-test-secret',
        ]);
        $conversation = $this->user->conversations()->create(['title' => 'Streaming']);
        Http::fake([
            'https://openrouter.ai/api/v1/chat/completions' => Http::response(
                "data: {\"choices\":[{\"delta\":{\"content\":\"Hello\"}}]}\n\n".
                "data: [DONE]\n\n",
                200,
                ['Content-Type' => 'text/event-stream'],
            ),
        ]);

        $response = $this->postJson('/api/conversations/'.$conversation->getKey().'/messages/stream', [
            'content' => 'Say hello',
            'model' => 'provider/model',
        ]);
        $response->assertOk()
            ->assertHeader('content-type', 'text/event-stream; charset=utf-8');
        $streamedContent = $response->streamedContent();
        $this->assertStringContainsString("event: delta\ndata: {\"content\":\"Hello\"}\n\n", $streamedContent);
        $this->assertStringContainsString('event: done', $streamedContent);
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->getKey(),
            'role' => 'assistant',
            'content' => 'Hello',
        ]);
    }
}
