<?php

namespace Modules\Assistant\Support;

/**
 * Provider-agnostic chat contract for the assistant.
 *
 * The service speaks one normalized message shape (OpenAI-style):
 *
 *   ['role' => 'system'|'user', 'content' => string]
 *   ['role' => 'assistant', 'content' => string, 'tool_calls' => [
 *       ['id' => string, 'name' => string, 'arguments' => array],
 *   ]]
 *   ['role' => 'tool', 'tool_call_id' => string, 'name' => string, 'content' => string(json)]
 *
 * and each driver converts to/from its own wire format.
 *
 * chat() returns: ['text' => string, 'tool_calls' => list<['id','name','arguments']>]
 */
interface ChatClient
{
    public function configured(): bool;

    /** @return array{text:string, tool_calls:array<int,array{id:string,name:string,arguments:array}>} */
    public function chat(array $messages, array $tools): array;
}
