<?php

namespace Modules\Assistant\Support;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Google Gemini (AI Studio) driver — converts the assistant's normalized
 * OpenAI-style messages to Gemini's contents/functionCall format and back.
 * Selected via assistant.driver = 'gemini'.
 */
class GeminiClient implements ChatClient
{
    public function __construct(
        private readonly string $apiKey,
        private readonly string $model,
        private readonly string $endpoint,
        private readonly int $timeout,
    ) {}

    public static function fromConfig(): self
    {
        $cfg = config('assistant.gemini');
        return new self(
            (string) ($cfg['api_key'] ?? ''),
            (string) ($cfg['model'] ?? 'gemini-2.5-flash'),
            rtrim((string) ($cfg['endpoint'] ?? 'https://generativelanguage.googleapis.com/v1beta/models'), '/'),
            (int) ($cfg['timeout'] ?? 25),
        );
    }

    public function configured(): bool
    {
        return $this->apiKey !== '';
    }

    public function chat(array $messages, array $tools): array
    {
        $payload = [
            'contents' => $this->wireContents($messages),
            'generationConfig' => ['temperature' => 0.2, 'maxOutputTokens' => (int) config('assistant.max_tokens', 1500)],
        ];
        if ($system = $this->extractSystem($messages)) {
            $payload['system_instruction'] = ['parts' => [['text' => $system]]];
        }
        if ($tools !== []) {
            $payload['tools'] = [['function_declarations' => $tools]];
        }

        $response = Http::timeout($this->timeout)
            ->post("{$this->endpoint}/{$this->model}:generateContent?key={$this->apiKey}", $payload);

        if (! $response->successful()) {
            $msg = $response->json('error.message') ?? __('Gemini request failed (:status)', ['status' => $response->status()]);
            throw new RuntimeException($msg);
        }

        $data = $response->json();
        if (isset($data['promptFeedback']['blockReason'])) {
            throw new RuntimeException(__('Gemini blocked the request: :reason', ['reason' => $data['promptFeedback']['blockReason']]));
        }

        $parts = $data['candidates'][0]['content']['parts'] ?? [];
        $text = '';
        $calls = [];
        foreach ($parts as $p) {
            if (isset($p['functionCall'])) {
                $calls[] = [
                    'id' => 'call_'.count($calls),
                    'name' => (string) ($p['functionCall']['name'] ?? ''),
                    'arguments' => (array) ($p['functionCall']['args'] ?? []),
                ];
            } elseif (isset($p['text'])) {
                $text .= $p['text'];
            }
        }

        return ['text' => $text, 'tool_calls' => $calls];
    }

    private function extractSystem(array $messages): string
    {
        foreach ($messages as $m) {
            if (($m['role'] ?? '') === 'system') {
                return (string) ($m['content'] ?? '');
            }
        }
        return '';
    }

    /** Normalized messages → Gemini contents (consecutive tool replies merge into one user turn). */
    private function wireContents(array $messages): array
    {
        $contents = [];
        $pendingToolParts = [];
        $flushTools = function () use (&$contents, &$pendingToolParts) {
            if ($pendingToolParts !== []) {
                $contents[] = ['role' => 'user', 'parts' => $pendingToolParts];
                $pendingToolParts = [];
            }
        };

        foreach ($messages as $m) {
            $role = $m['role'] ?? 'user';
            if ($role === 'system') {
                continue; // handled by system_instruction
            }
            if ($role === 'tool') {
                $pendingToolParts[] = [
                    'functionResponse' => [
                        'name' => $m['name'],
                        'response' => ['result' => json_decode((string) $m['content'], true) ?? $m['content']],
                    ],
                ];
                continue;
            }
            $flushTools();
            if ($role === 'assistant') {
                $parts = [];
                if (($m['content'] ?? '') !== '') {
                    $parts[] = ['text' => $m['content']];
                }
                foreach ((array) ($m['tool_calls'] ?? []) as $c) {
                    $parts[] = ['functionCall' => ['name' => $c['name'], 'args' => (object) $c['arguments']]];
                }
                $contents[] = ['role' => 'model', 'parts' => $parts];
            } else {
                $contents[] = ['role' => 'user', 'parts' => [['text' => (string) ($m['content'] ?? '')]]];
            }
        }
        $flushTools();

        return $contents;
    }
}
