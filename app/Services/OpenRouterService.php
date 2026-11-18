<?php

namespace App\Services;

use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use UnexpectedValueException;

class OpenRouterService
{
    /**
     * @return list<array<string, mixed>>
     */
    public function models(?string $apiKey = null): array
    {
        $request = $this->request($apiKey)->timeout(20);
        $models = $request->get('/models')->throw()->json('data');

        if (! is_array($models)) {
            throw new UnexpectedValueException('OpenRouter returned an invalid model list.');
        }

        return array_values(array_map(
            static fn (array $model): array => array_intersect_key($model, array_flip([
                'id',
                'name',
                'description',
                'context_length',
                'pricing',
            ])),
            array_filter($models, 'is_array'),
        ));
    }

    /**
     * @param  list<array{role: string, content: string}>  $messages
     */
    public function complete(
        string $apiKey,
        string $model,
        array $messages,
        ?float $temperature = null,
    ): string {
        $response = $this->request($apiKey)
            ->timeout(120)
            ->post('/chat/completions', $this->completionPayload($model, $messages, $temperature));

        return $this->completionContent($response);
    }

    /**
     * @param  list<array{role: string, content: string}>  $messages
     * @return Generator<int, string>
     */
    public function stream(
        string $apiKey,
        string $model,
        array $messages,
        ?float $temperature = null,
    ): Generator {
        $response = $this->request($apiKey)
            ->timeout(0)
            ->withOptions(['stream' => true])
            ->post('/chat/completions', [
                ...$this->completionPayload($model, $messages, $temperature),
                'stream' => true,
            ]);
        $response->throw();

        $body = $response->toPsrResponse()->getBody();
        $buffer = '';
        $finished = false;

        while (! $body->eof() && ! $finished) {
            $buffer .= $body->read(1024);

            while (($newline = strpos($buffer, "\n")) !== false) {
                $line = rtrim(substr($buffer, 0, $newline), "\r");
                $buffer = substr($buffer, $newline + 1);
                $delta = $this->streamDelta($line, $finished);

                if ($delta !== null) {
                    yield $delta;
                }

                if ($finished) {
                    break;
                }
            }
        }

        if (! $finished && $buffer !== '') {
            $delta = $this->streamDelta(rtrim($buffer, "\r"), $finished);

            if ($delta !== null) {
                yield $delta;
            }
        }

        if (! $finished) {
            throw new UnexpectedValueException('OpenRouter stream ended unexpectedly.');
        }
    }

    private function request(?string $apiKey = null): PendingRequest
    {
        $request = Http::acceptJson()
            ->baseUrl(rtrim((string) config('services.openrouter.base_url'), '/'));

        return $apiKey ? $request->withToken($apiKey) : $request;
    }

    /**
     * @param  list<array{role: string, content: string}>  $messages
     * @return array<string, mixed>
     */
    private function completionPayload(string $model, array $messages, ?float $temperature): array
    {
        $payload = [
            'model' => $model,
            'messages' => $messages,
        ];

        if ($temperature !== null) {
            $payload['temperature'] = $temperature;
        }

        return $payload;
    }

    private function completionContent(Response $response): string
    {
        $response->throw();
        $content = $response->json('choices.0.message.content');

        if (! is_string($content)) {
            throw new UnexpectedValueException('OpenRouter returned an invalid completion.');
        }

        return $content;
    }

    private function streamDelta(string $line, bool &$finished): ?string
    {
        if (! str_starts_with($line, 'data:')) {
            return null;
        }

        $data = trim(substr($line, 5));

        if ($data === '[DONE]') {
            $finished = true;

            return null;
        }

        $payload = json_decode($data, true);

        if (! is_array($payload)) {
            throw new UnexpectedValueException('OpenRouter returned an invalid stream event.');
        }

        $content = $payload['choices'][0]['delta']['content'] ?? null;

        return is_string($content) ? $content : null;
    }
}
