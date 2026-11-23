<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthToken;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ConversationApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');

        Schema::connection('sqlite')->create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role');
            $table->string('remembertoken')->nullable();
            $table->unsignedBigInteger('last_activity')->nullable();
            $table->timestamps();
        });

        Schema::connection('sqlite')->create('conversations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id');
            $table->string('title')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::connection('sqlite')->create('chat_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('conversation_id');
            $table->string('role', 20);
            $table->longText('content');
            $table->string('model_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function test_user_can_create_list_retrieve_and_delete_a_conversation(): void
    {
        $user = $this->createUser('owner@example.com');
        $this->withoutMiddleware(AuthToken::class);
        $this->actingAs($user);

        $createResponse = $this->postJson('/api/conversations')
            ->assertCreated()
            ->assertJsonPath('data.conversation.title', null);

        $conversationId = $createResponse->json('data.conversation.id');
        $conversation = Conversation::query()->findOrFail($conversationId);
        $conversation->messages()->create([
            'role' => 'user',
            'content' => 'Hello',
            'model_id' => 'provider/model:free',
        ]);

        $this->getJson('/api/conversations')
            ->assertOk()
            ->assertJsonPath('data.conversations.0.id', $conversationId)
            ->assertJsonPath('pagination.total', 1);

        $this->getJson("/api/conversations/{$conversationId}")
            ->assertOk()
            ->assertJsonPath('data.conversation.messages.0.content', 'Hello')
            ->assertJsonPath('data.conversation.messages.0.model_id', 'provider/model:free');

        $this->deleteJson("/api/conversations/{$conversationId}")
            ->assertOk();

        $this->assertDatabaseHas('conversations', ['id' => $conversationId]);
        $this->assertNotNull(Conversation::withTrashed()->findOrFail($conversationId)->deleted_at);
        $this->assertDatabaseCount('chat_messages', 1);
        $this->assertNotNull(ChatMessage::withTrashed()->firstOrFail()->deleted_at);
        $this->assertSame(0, ChatMessage::query()->count());
        $this->getJson('/api/conversations')
            ->assertJsonCount(0, 'data.conversations');
        $this->getJson("/api/conversations/{$conversationId}")->assertNotFound();
    }

    public function test_user_cannot_retrieve_or_delete_another_users_conversation(): void
    {
        $owner = $this->createUser('owner@example.com');
        $otherUser = $this->createUser('other@example.com');
        $conversation = $owner->conversations()->create(['title' => 'Private chat']);

        $this->withoutMiddleware(AuthToken::class);
        $this->actingAs($otherUser);

        $this->getJson("/api/conversations/{$conversation->id}")->assertNotFound();
        $this->deleteJson("/api/conversations/{$conversation->id}")->assertNotFound();
        $this->deleteJson("/api/conversations/{$conversation->id}/messages")->assertNotFound();
    }

    public function test_user_can_clear_messages_and_keep_the_conversation(): void
    {
        $user = $this->createUser('owner@example.com');
        $conversation = $user->conversations()->create(['title' => 'Old chat']);
        $conversation->messages()->create([
            'role' => 'user',
            'content' => 'Old question',
            'model_id' => 'provider/model:free',
        ]);
        $conversation->messages()->create([
            'role' => 'assistant',
            'content' => 'Old answer',
            'model_id' => 'provider/model:free',
        ]);

        $this->withoutMiddleware(AuthToken::class);
        $this->actingAs($user);

        $this->deleteJson("/api/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonPath('data.deleted_messages', 2)
            ->assertJsonPath('data.conversation.id', $conversation->id)
            ->assertJsonPath('data.conversation.title', null);

        $this->assertDatabaseHas('conversations', ['id' => $conversation->id]);
        $this->assertDatabaseCount('chat_messages', 2);
        $this->assertSame(0, ChatMessage::query()->count());
        $this->assertSame(2, ChatMessage::withTrashed()->whereNotNull('deleted_at')->count());

        $this->getJson("/api/conversations/{$conversation->id}")
            ->assertOk()
            ->assertJsonCount(0, 'data.conversation.messages');
    }

    public function test_user_can_send_a_message_and_receive_a_saved_ai_response(): void
    {
        Config::set('openrouter.api_key', 'test-openrouter-key');
        Config::set('openrouter.models', ['provider/model:free']);
        Http::fake([
            'https://openrouter.ai/api/v1/chat/completions' => Http::response([
                'choices' => [
                    ['message' => ['content' => 'Hello from the assistant.']],
                ],
            ], 200),
        ]);

        $user = $this->createUser('owner@example.com');
        $conversation = $user->conversations()->create(['title' => null]);
        $this->withoutMiddleware(AuthToken::class);
        $this->actingAs($user);

        $this->postJson("/api/conversations/{$conversation->id}/messages", [
            'content' => 'Hello there',
            'model_id' => 'provider/model:free',
        ])
            ->assertCreated()
            ->assertJsonPath('data.conversation.title', 'Hello there')
            ->assertJsonPath('data.messages.0.role', 'user')
            ->assertJsonPath('data.messages.1.role', 'assistant')
            ->assertJsonPath('data.messages.1.content', 'Hello from the assistant.')
            ->assertJsonPath('data.messages.1.model_id', 'provider/model:free');

        $this->assertDatabaseCount('chat_messages', 2);
        Http::assertSent(
            fn(HttpRequest $request): bool => $request->hasHeader('Authorization', 'Bearer test-openrouter-key')
                && $request['model'] === 'provider/model:free'
                && $request['messages'] === [
                    ['role' => 'user', 'content' => 'Hello there'],
                ]
        );
    }

    public function test_message_send_rejects_models_that_are_not_configured(): void
    {
        Config::set('openrouter.models', ['provider/model:free']);

        $user = $this->createUser('owner@example.com');
        $conversation = $user->conversations()->create(['title' => null]);
        $this->withoutMiddleware(AuthToken::class);
        $this->actingAs($user);

        $this->postJson("/api/conversations/{$conversation->id}/messages", [
            'content' => 'Hello there',
            'model_id' => 'provider/unconfigured-model',
        ])->assertUnprocessable();

        $this->assertDatabaseCount('chat_messages', 0);
        Http::assertNothingSent();
    }

    public function test_message_send_does_not_save_messages_when_openrouter_fails(): void
    {
        Config::set('openrouter.api_key', 'test-openrouter-key');
        Config::set('openrouter.models', ['provider/model:free']);
        Http::fake([
            'https://openrouter.ai/api/v1/chat/completions' => Http::response([], 429),
        ]);

        $user = $this->createUser('owner@example.com');
        $conversation = $user->conversations()->create(['title' => null]);
        $this->withoutMiddleware(AuthToken::class);
        $this->actingAs($user);

        $this->postJson("/api/conversations/{$conversation->id}/messages", [
            'content' => 'Hello there',
            'model_id' => 'provider/model:free',
        ])->assertStatus(502);

        $this->assertDatabaseCount('chat_messages', 0);
        $this->assertNull($conversation->fresh()->title);
    }

    private function createUser(string $email): User
    {
        return User::query()->create([
            'name' => 'Test User',
            'email' => $email,
            'password' => 'password',
            'role' => 'user',
        ]);
    }
}
