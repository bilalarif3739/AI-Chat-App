<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveOpenRouterKeyRequest;
use App\Services\OpenRouterService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Response;
use UnexpectedValueException;

class OpenRouterController extends Controller
{
    public function __construct(private OpenRouterService $openRouter) {}

    public function models(Request $request): JsonResponse
    {
        try {
            $models = $this->openRouter->models($request->user()->openRouterCredential?->api_key);
        } catch (ConnectionException|RequestException|UnexpectedValueException $exception) {
            Log::warning('OpenRouter model listing failed.', [
                'user_id' => $request->user()->getKey(),
                'exception' => $exception::class,
            ]);

            return Response::error('Unable to fetch models from OpenRouter.', 502);
        }

        return Response::success('Models retrieved successfully.', ['models' => $models]);
    }

    public function showKey(Request $request): JsonResponse
    {
        $apiKey = $request->user()->openRouterCredential?->api_key;

        return Response::success('OpenRouter API key status retrieved.', [
            'configured' => $apiKey !== null,
            'key_hint' => $apiKey === null ? null : str_repeat('*', max(strlen($apiKey) - 4, 0)).substr($apiKey, -4),
        ]);
    }

    public function saveKey(SaveOpenRouterKeyRequest $request): JsonResponse
    {
        $user = $request->user();
        $credential = $user->openRouterCredential()->updateOrCreate(
            ['user_id' => $user->getKey()],
            ['api_key' => $request->validated('api_key')],
        );
        $apiKey = $credential->api_key;

        return Response::success('OpenRouter API key saved.', [
            'configured' => true,
            'key_hint' => str_repeat('*', max(strlen($apiKey) - 4, 0)).substr($apiKey, -4),
        ]);
    }

    public function deleteKey(Request $request): JsonResponse
    {
        $request->user()->openRouterCredential()->delete();

        return Response::success('OpenRouter API key removed.', ['configured' => false]);
    }
}
