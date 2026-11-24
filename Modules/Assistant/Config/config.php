<?php

return [
    /*
    | Which provider answers questions. 'groq' uses the OpenAI-compatible
    | driver below (also works for OpenRouter, Mistral, OpenAI — just change
    | base_url/model/key). 'gemini' uses Google's generateContent API.
    */
    'driver' => env('ASSISTANT_DRIVER', 'groq'),

    /*
    | OpenAI-compatible providers — Groq is the default.
    |   Groq:        https://console.groq.com        recommended tool-capable
    |   models: openai/gpt-oss-120b or llama-3.3-70b-versatile
    |   OpenRouter:  https://openrouter.ai           base_url https://openrouter.ai/api/v1
    |   OpenAI:      https://platform.openai.com     base_url https://api.openai.com/v1
    |   Mistral:     https://console.mistral.ai      base_url https://api.mistral.ai/v1
    */
    'openai' => [
        'api_key' => env('ASSISTANT_API_KEY', ''),
        'model' => env('ASSISTANT_MODEL', 'openai/gpt-oss-120b'),
        'base_url' => env('ASSISTANT_BASE_URL', 'https://api.groq.com/openai/v1'),
        'timeout' => 30,
    ],

    /*
    | Google Gemini (AI Studio) — https://aistudio.google.com/apikey
    */
    'gemini' => [
        'api_key' => env('GEMINI_API_KEY', ''),
        'model' => env('GEMINI_MODEL', 'gemini-2.5-flash'),
        'endpoint' => env('GEMINI_ENDPOINT', 'https://generativelanguage.googleapis.com/v1beta/models'),
        'timeout' => 25,
    ],

    // Hard guardrails — the model never writes SQL; it can only call the
    // curated, permission-checked tools in Support\ToolCatalog.
    'max_tool_rounds' => 5,   // chained tool calls per question
    'max_tool_calls' => 5,    // total tool executions per message (cost control)
    'max_tokens' => (int) env('ASSISTANT_MAX_TOKENS', 4096), // cap answer length + cost; must leave room for big tool-call args
    'max_rows' => 30,         // rows a single tool result may return
    'question_max' => 2000,   // chars
];
