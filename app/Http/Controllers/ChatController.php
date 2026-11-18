<?php

namespace App\Http\Controllers;

use App\Http\Requests\CreateConversationRequest;
use App\Http\Requests\RegenerateMessageRequest;
use App\Http\Requests\SendMessageRequest;
use App\Http\Resources\ConversationResource;
use App\Http\Resources\MessageResource;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\OpenRouterService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnexpectedValueException;

class ChatController extends Controller
{
    public function __construct(private OpenRouterService $openRouter) {}

    public function index(Request $request): JsonResponse
    {
        $conversations = $request->user()->conversations()
            ->latest('updated_at')
            ->paginate(20);

        return Response::success(
            'Conversations retrieved successfully.',
            $conversations->getCollection()
                ->map(static fn (Conversation $conversation): array => (new ConversationResource($conversation))->resolve())
                ->all(),
            200,
            [
                'current_page' => $conversations->currentPage(),
                'last_page' => $conversations->lastPage(),
                'per_page' => $conversations->perPage(),
                'total' => $conversations->total(),
            ],
        );
    }

    public function store(CreateConversationRequest $request): JsonResponse
    {
        $conversation = $request->user()->conversations()->create($request->validated());

        return Response::success(
            'Conversation created successfully.',
            new ConversationResource($conversation),
            201,
        );
    }

    public function messages(Request $request, int $conversation): JsonResponse
    {
        $ownedConversation = $this->ownedConversation($request->user(), $conversation);
        $messages = $ownedConversation->messages()->orderByDesc('id')->paginate(50);
        $messages->setCollection($messages->getCollection()->reverse()->values());

        return Response::success(
            'Messages retrieved successfully.',
            $messages->getCollection()
                ->map(static fn (Message $message): array => (new MessageResource($message))->resolve())
                ->all(),
            200,
            [
                'current_page' => $messages->currentPage(),
                'last_page' => $messages->lastPage(),
                'per_page' => $messages->perPage(),
                'total' => $messages->total(),
            ],
        );
    }

    public function send(SendMessageRequest $request, int $conversation): JsonResponse
    {
        $ownedConversation = $this->ownedConversation($request->user(), $conversation);
        $apiKey = $request->user()->openRouterCredential?->api_key;

        if ($apiKey === null) {
            return Response::error('Configure your OpenRouter API key before chatting.', 422);
        }

        $input = $request->validated();
        $userMessage = $ownedConversation->messages()->create([
            'role' => 'user',
            'content' => $input['content'],
        ]);
        $this->setConversationTitle($ownedConversation, $input['content']);

        try {
            $content = $this->openRouter->complete(
                $apiKey,
                $input['model'],
                $this->history($ownedConversation->messages()->orderBy('id')->get()),
                $input['temperature'] ?? null,
            );
        } catch (ConnectionException|RequestException|UnexpectedValueException $exception) {
            $this->logProviderFailure($request->user(), $exception);

            return Response::error('OpenRouter could not complete the request.', 502);
        }

        $assistantMessage = $ownedConversation->messages()->create([
            'role' => 'assistant',
            'content' => $content,
            'model' => $input['model'],
        ]);
        $ownedConversation->touch();

        return Response::success('Message sent successfully.', [
            'user_message' => new MessageResource($userMessage),
            'assistant_message' => new MessageResource($assistantMessage),
        ], 201);
    }

    public function stream(SendMessageRequest $request, int $conversation): JsonResponse|StreamedResponse
    {
        $ownedConversation = $this->ownedConversation($request->user(), $conversation);
        $apiKey = $request->user()->openRouterCredential?->api_key;

        if ($apiKey === null) {
            return Response::error('Configure your OpenRouter API key before chatting.', 422);
        }

        $input = $request->validated();
        $ownedConversation->messages()->create([
            'role' => 'user',
            'content' => $input['content'],
        ]);
        $this->setConversationTitle($ownedConversation, $input['content']);
        $history = $this->history($ownedConversation->messages()->orderBy('id')->get());
        $user = $request->user();

        return Response::stream(function () use ($apiKey, $history, $input, $ownedConversation, $user): void {
            $content = '';

            try {
                foreach ($this->openRouter->stream(
                    $apiKey,
                    $input['model'],
                    $history,
                    $input['temperature'] ?? null,
                ) as $delta) {
                    $content .= $delta;
                    $this->emitEvent('delta', ['content' => $delta]);
                }
            } catch (ConnectionException|RequestException|UnexpectedValueException $exception) {
                $this->logProviderFailure($user, $exception);
                $this->emitEvent('error', ['message' => 'OpenRouter could not complete the request.']);

                return;
            }

            $assistantMessage = $ownedConversation->messages()->create([
                'role' => 'assistant',
                'content' => $content,
                'model' => $input['model'],
            ]);
            $ownedConversation->touch();
            $this->emitEvent('done', [
                'assistant_message' => (new MessageResource($assistantMessage))->resolve(),
            ]);
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public function regenerate(
        RegenerateMessageRequest $request,
        int $conversation,
        int $message,
    ): JsonResponse {
        $ownedConversation = $this->ownedConversation($request->user(), $conversation);
        $target = $ownedConversation->messages()->findOrFail($message);
        $messages = $ownedConversation->messages()->orderBy('id')->get();

        if ($target->role !== 'assistant' || ! $messages->last()?->is($target)) {
            return Response::error('Only the latest assistant response can be regenerated.', 422);
        }

        $history = $this->history($messages->reject(
            static fn (Message $item): bool => $item->is($target),
        ));
        if (! collect($history)->contains(static fn (array $item): bool => $item['role'] === 'user')) {
            return Response::error('The assistant response has no user prompt to regenerate.', 422);
        }

        $apiKey = $request->user()->openRouterCredential?->api_key;
        if ($apiKey === null) {
            return Response::error('Configure your OpenRouter API key before chatting.', 422);
        }

        $input = $request->validated();
        $model = $input['model'] ?? $target->model;

        if (! is_string($model) || $model === '') {
            return Response::error('A model is required to regenerate this response.', 422);
        }

        try {
            $content = $this->openRouter->complete(
                $apiKey,
                $model,
                $history,
                $input['temperature'] ?? null,
            );
        } catch (ConnectionException|RequestException|UnexpectedValueException $exception) {
            $this->logProviderFailure($request->user(), $exception);

            return Response::error('OpenRouter could not complete the request.', 502);
        }

        $target->update([
            'content' => $content,
            'model' => $model,
        ]);
        $ownedConversation->touch();

        return Response::success('Assistant response regenerated.', [
            'assistant_message' => new MessageResource($target->refresh()),
        ]);
    }

    private function ownedConversation(User $user, int $conversation): Conversation
    {
        return $user->conversations()->findOrFail($conversation);
    }

    /**
     * @param  Collection<int, Message>  $messages
     * @return list<array{role: string, content: string}>
     */
    private function history(Collection $messages): array
    {
        return $messages->map(static fn (Message $message): array => [
            'role' => $message->role,
            'content' => $message->content,
        ])->all();
    }

    private function setConversationTitle(Conversation $conversation, string $content): void
    {
        if ($conversation->title === null || $conversation->title === '') {
            $conversation->title = mb_substr($content, 0, 80);
            $conversation->save();
        }
    }

    private function logProviderFailure(User $user, \Throwable $exception): void
    {
        Log::warning('OpenRouter completion failed.', [
            'user_id' => $user->getKey(),
            'exception' => $exception::class,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function emitEvent(string $event, array $data): void
    {
        echo 'event: '.$event."\n";
        echo 'data: '.json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n\n";

        if (ob_get_level() > 0) {
            ob_flush();
        }
        flush();
    }
}
