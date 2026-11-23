<?php

namespace App\Http\Controllers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Response;

class OpenRouterModelController extends Controller
{
    public function index(): JsonResponse
    {
        $configuredModelIds = array_values(array_unique(array_filter(
            config('openrouter.models', []),
            'is_string'
        )));

        if ($configuredModelIds === []) {
            return Response::success('No models are configured.', [
                'models' => [],
            ]);
        }

        $cacheKey = 'openrouter.models.v2.' . hash('sha256', implode('|', $configuredModelIds));
        $models = Cache::get($cacheKey);

        if ($models === null) {
            try {
                $response = Http::acceptJson()
                    ->timeout(60)
                    ->get(rtrim(config('openrouter.base_url'), '/') . '/models');
            } catch (ConnectionException $exception) {
                report($exception);

                return Response::error('OpenRouter model catalog is temporarily unavailable.', 503);
            }

            if (!$response->successful()) {
                Log::warning('OpenRouter model catalog request failed.', [
                    'status' => $response->status(),
                ]);

                return Response::error('OpenRouter model catalog is temporarily unavailable.', 503);
            }

            $catalog = $response->json('data');

            if (!is_array($catalog)) {
                Log::warning('OpenRouter returned an invalid model catalog response.');

                return Response::error('OpenRouter returned an invalid model catalog.', 502);
            }

            $models = collect($catalog)
                ->filter(function (mixed $model) use ($configuredModelIds): bool {
                    if (!is_array($model)) {
                        return false;
                    }

                    $architecture = $model['architecture'] ?? [];
                    $endpoints = $model['endpoints'] ?? [];

                    return isset($model['id'], $model['name'])
                        && in_array($model['id'], $configuredModelIds, true)
                        && is_array($architecture)
                        && is_array($endpoints)
                        && in_array('/api/v1/chat/completions', $endpoints, true)
                        && in_array('text', $architecture['input_modalities'] ?? [], true)
                        && in_array('text', $architecture['output_modalities'] ?? [], true);
                })
                ->map(function (array $model): array {
                    $pricing = is_array($model['pricing'] ?? null) ? $model['pricing'] : [];
                    $promptPrice = is_numeric($pricing['prompt'] ?? null)
                        ? (string) $pricing['prompt']
                        : null;
                    $completionPrice = is_numeric($pricing['completion'] ?? null)
                        ? (string) $pricing['completion']
                        : null;

                    return [
                        'id' => $model['id'],
                        'name' => $model['name'],
                        'context_length' => $model['context_length'] ?? null,
                        'pricing' => [
                            'prompt' => $promptPrice,
                            'completion' => $completionPrice,
                        ],
                        'is_free' => $promptPrice !== null
                            && $completionPrice !== null
                            && (float) $promptPrice === 0.0
                            && (float) $completionPrice === 0.0,
                    ];
                })
                ->values()
                ->all();

            Cache::put($cacheKey, $models, now()->addHour());
        }

        return Response::success('Available configured models retrieved.', [
            'models' => $models,
        ]);
    }
}
