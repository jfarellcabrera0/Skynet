<?php

namespace App\Workflows\Graph;

/**
 * A step failed; carries where and why, for RunResult::$failure.
 */
final class StepFailed extends \RuntimeException
{
    /** @var array{path: string, id: string, tool: string|null, error: string, message: string} */
    public readonly array $failure;

    public function __construct(string $path, ?string $tool, string $error, string $message)
    {
        parent::__construct($message);
        $segments = explode('.', $path);
        $this->failure = [
            'path' => $path,
            'id' => (string) preg_replace('/\[\d+\]$/', '', (string) end($segments)),
            'tool' => $tool,
            'error' => $error,
            'message' => $message,
        ];
    }
}
