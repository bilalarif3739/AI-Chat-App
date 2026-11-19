<?php

namespace App\Http\Controllers;

use App\Models\ChatMessage;
use App\Models\Conversation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ConversationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $conversations = $request->user()
            ->conversations()
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate(20);

        return Response::success('Recent conversations retrieved.', [
            'conversations' => $conversations->getCollection()
                ->map(fn (Conversation $conversation): array => $this->conversationSummary($conversation))
                ->values(),
        ], 200, [
            'current_page' => $conversations->currentPage(),
            'last_page' => $conversations->lastPage(),
            'per_page' => $conversations->perPage(),
            'total' => $conversations->total(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $conversation = $request->user()->conversations()->create([
            'title' => null,
        ]);

        return Response::success('Conversation created.', [
            'conversation' => $this->conversationSummary($conversation),
        ], 201);
    }

    public function show(Request $request, int $conversationId): JsonResponse
    {
        $conversation = $request->user()
            ->conversations()
            ->with(['messages' => fn ($query) => $query->orderBy('created_at')->orderBy('id')])
            ->findOrFail($conversationId);

        return Response::success('Conversation retrieved.', [
            'conversation' => [
                ...$this->conversationSummary($conversation),
                'messages' => $conversation->messages
                    ->map(fn (ChatMessage $message): array => [
                        'id' => $message->id,
                        'role' => $message->role,
                        'content' => $message->content,
                        'model_id' => $message->model_id,
                        'created_at' => $message->created_at,
                    ])
                    ->values(),
            ],
        ]);
    }

    public function destroy(Request $request, int $conversationId): JsonResponse
    {
        $conversation = $request->user()
            ->conversations()
            ->findOrFail($conversationId);

        DB::transaction(function () use ($conversation): void {
            $conversation->messages()->delete();
            $conversation->delete();
        });

        return Response::success('Conversation deleted.');
    }

    public function clearMessages(Request $request, int $conversationId): JsonResponse
    {
        $conversation = $request->user()
            ->conversations()
            ->findOrFail($conversationId);

        $deletedMessageCount = DB::transaction(function () use ($conversation): int {
            $deletedMessageCount = $conversation->messages()->delete();
            $conversation->update(['title' => null]);

            return $deletedMessageCount;
        });

        return Response::success('Conversation history cleared.', [
            'conversation' => $this->conversationSummary($conversation->fresh()),
            'deleted_messages' => $deletedMessageCount,
        ]);
    }

    public function sendMessage(Request $request, int $conversationId): JsonResponse
    {
        $validated = $request->validate([
            'content' => ['required', 'string', 'max:50000'],
            'model_id' => ['required', 'string', Rule::in(config('openrouter.models', []))],
        ]);

        $conversation = $request->user()
            ->conversations()
            ->with(['messages' => fn ($query) => $query->orderBy('created_at')->orderBy('id')])
            ->findOrFail($conversationId);

        $apiKey = config('openrouter.api_key');

        if (! is_string($apiKey) || $apiKey === '') {
            Log::error('OpenRouter API key is not configured.');

            return Response::error('AI service is not configured.', 503);
        }

        $messages = $conversation->messages
            ->map(fn (ChatMessage $message): array => [
                'role' => $message->role,
                'content' => $message->content,
            ])
            ->all();
        $messages[] = [
            'role' => 'user',
            'content' => $validated['content'],
        ];

        try {
            $response = Http::withToken($apiKey)
                ->acceptJson()
                ->timeout(60)
                ->post(rtrim(config('openrouter.base_url'), '/').'/chat/completions', [
                    'model' => $validated['model_id'],
                    'messages' => $messages,
                ]);
        } catch (ConnectionException $exception) {
            report($exception);

            return Response::error('AI service is temporarily unavailable.', 503);
        }

        if (! $response->successful()) {
            Log::warning('OpenRouter chat completion request failed.', [
                'conversation_id' => $conversation->id,
                'status' => $response->status(),
            ]);

            return Response::error('AI service could not generate a response.', 502);
        }

        $assistantContent = $response->json('choices.0.message.content');

        if (! is_string($assistantContent) || trim($assistantContent) === '') {
            Log::warning('OpenRouter returned an invalid chat completion response.', [
                'conversation_id' => $conversation->id,
            ]);

            return Response::error('AI service returned an invalid response.', 502);
        }

        [$userMessage, $assistantMessage] = DB::transaction(function () use (
            $conversation,
            $validated,
            $assistantContent
        ): array {
            if ($conversation->title === null || trim($conversation->title) === '') {
                $conversation->title = Str::of($validated['content'])->squish()->limit(80)->toString();
            }

            $conversation->save();

            $userMessage = $conversation->messages()->create([
                'role' => 'user',
                'content' => $validated['content'],
                'model_id' => $validated['model_id'],
            ]);
            $assistantMessage = $conversation->messages()->create([
                'role' => 'assistant',
                'content' => $assistantContent,
                'model_id' => $validated['model_id'],
            ]);

            return [$userMessage, $assistantMessage];
        });

        return Response::success('Message sent successfully.', [
            'conversation' => $this->conversationSummary($conversation->fresh()),
            'messages' => [
                $this->messageData($userMessage),
                $this->messageData($assistantMessage),
            ],
        ], 201);
    }

    private function conversationSummary(Conversation $conversation): array
    {
        return [
            'id' => $conversation->id,
            'title' => $conversation->title,
            'created_at' => $conversation->created_at,
            'updated_at' => $conversation->updated_at,
        ];
    }

    private function messageData(ChatMessage $message): array
    {
        return [
            'id' => $message->id,
            'role' => $message->role,
            'content' => $message->content,
            'model_id' => $message->model_id,
            'created_at' => $message->created_at,
        ];
    }

    public function update(Request $request, Conversation $conversationId): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:50000'],

        ]);
        $conversationId->update([
            'title' => $validated['title'],
        ]);
        $conversationId->refresh();

        return Response::success('Conversation updated.', [
            'conversation' => $this->conversationSummary($conversationId),
        ], 201);
    }
}
