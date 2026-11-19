<?php

namespace Modules\Assistant\Support;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * OpenAI-compatible chat client — one implementation serves Groq,
 * OpenRouter, Mistral, OpenAI and any other /chat/completions endpoint.
 * Select the provider entirely through config (base_url + model + key).
 */
class OpenAiClient implements ChatClient
{
    public function __construct(
        private readonly string $apiKey,
        private readonly string $model,
        private readonly string $baseUrl,
        private readonly int $timeout,
    ) {}

    public static function fromConfig(): self
    {
        $cfg = config('assistant.openai');
        return new self(
            (string) ($cfg['api_key'] ?? ''),
            (string) ($cfg['model'] ?? 'openai/gpt-oss-120b'),
            rtrim((string) ($cfg['base_url'] ?? 'https://api.groq.com/openai/v1'), '/'),
            (int) ($cfg['timeout'] ?? 30),
        );
    }

    public function configured(): bool
    {
        return $this->apiKey !== '';
    }

    public function chat(array $messages, array $tools): array
    {
        $payload = [
            'model' => $this->model,
            'messages' => $this->wireMessages($messages),
            'temperature' => 0.2,
            'max_tokens' => (int) config('assistant.max_tokens', 1500),
        ];
        if ($tools !== []) {
            $payload['tools'] = array_map(fn ($t) => [
                'type' => 'function',
                'function' => [
                    'name' => $t['name'],
                    'description' => $t['description'],
                    'parameters' => $t['parameters'],
                ],
            ], $tools);
            $payload['tool_choice'] = 'auto';
        }

        // Transient failures get a few retries: rate limits (429 / TPM bursts)
        // honoring the provider's Retry-After hint, and connection-level
        // refusals (DNS/IPv6 blip, firewall drop) which throw before any HTTP
        // status exists at all.
        $attempts = 0;
        do {
            try {
                $response = Http::timeout($this->timeout)
                    ->withToken($this->apiKey)
                    ->post("{$this->baseUrl}/chat/completions", $payload);
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                if (++$attempts >= 3) throw $e;
                usleep(min($attempts * 2, 4) * 1_000_000);
                continue;
            }

            if ($response->successful()) {
                break;
            }
            $msg = $response->json('error.message') ?? 'Assistant provider request failed ('.$response->status().')';
            $retryable = $response->status() === 429
                || str_contains(strtolower($msg), 'rate limit');
            if (! $retryable || ++$attempts >= 4) {
                throw new RuntimeException($msg);
            }
            $wait = (int) $response->header('Retry-After');
            if ($wait <= 0 && preg_match('/try again in ([\d.]+)s/i', $msg, $m)) {
                $wait = (int) ceil((float) $m[1]);
            }
            usleep(min(max($wait, 1), 30) * 1_000_000);
        } while (true);

        $message = $response->json('choices.0.message') ?? [];
        $calls = [];
        foreach ((array) ($message['tool_calls'] ?? []) as $i => $call) {
            $args = json_decode((string) ($call['function']['arguments'] ?? '{}'), true);
            $calls[] = [
                'id' => (string) ($call['id'] ?? 'call_'.$i),
                'name' => (string) ($call['function']['name'] ?? ''),
                'arguments' => is_array($args) ? $args : [],
            ];
        }

        return ['text' => (string) ($message['content'] ?? ''), 'tool_calls' => $calls];
    }

    /** Normalized messages → OpenAI wire shape. */
    private function wireMessages(array $messages): array
    {
        $out = [];
        foreach ($messages as $m) {
            if (($m['role'] ?? '') === 'assistant' && ! empty($m['tool_calls'])) {
                $out[] = [
                    'role' => 'assistant',
                    'content' => $m['content'] ?? '',
                    'tool_calls' => array_map(fn ($c) => [
                        'id' => $c['id'],
                        'type' => 'function',
                        'function' => ['name' => $c['name'], 'arguments' => json_encode($c['arguments'])],
                    ], $m['tool_calls']),
                ];
            } elseif (($m['role'] ?? '') === 'tool') {
                $out[] = [
                    'role' => 'tool',
                    'tool_call_id' => $m['tool_call_id'],
                    'content' => (string) ($m['content'] ?? ''),
                ];
            } else {
                $out[] = ['role' => $m['role'] ?? 'user', 'content' => (string) ($m['content'] ?? '')];
            }
        }
        return $out;
    }
}
