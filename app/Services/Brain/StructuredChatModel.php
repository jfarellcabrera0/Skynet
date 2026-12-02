<?php

namespace App\Services\Brain;

/**
 * A brain backend that can be constrained to answer JSON fitting a schema
 * (llama-server `response_format: json_schema`, Ollama `format`). The
 * workflow planner uses it; without it, the planner extracts JSON from a
 * plain answer and relies on the validator.
 */
interface StructuredChatModel
{
    /**
     * @param  array<int, array<string, mixed>>  $messages
     * @param  array<string, mixed>  $schema  JSON Schema of the answer
     * @return array<string, mixed> the decoded answer
     *
     * @throws \RuntimeException when the backend is unreachable or the answer isn't JSON
     */
    public function chatJson(array $messages, array $schema): array;
}
