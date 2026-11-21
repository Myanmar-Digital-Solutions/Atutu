<?php

namespace App\Modules\Integrations\Ai;

use App\Modules\Integrations\Ai\Contracts\AiClient;
use App\Modules\Integrations\Ai\Drivers\DisabledAiClient;
use App\Modules\Integrations\Ai\Drivers\GeminiClient;

class AiManager implements AiClient
{
    public function __construct(private readonly string $driver) {}

    public function generate(string $prompt): string
    {
        return $this->client()->generate($prompt);
    }

    public function generateJson(string $prompt): array
    {
        return $this->client()->generateJson($prompt);
    }

    public function driverName(): string
    {
        return $this->driver;
    }

    private function client(): AiClient
    {
        return match ($this->driver) {
            'gemini' => new GeminiClient(
                (string) config('services.ai.gemini.api_key', ''),
                (string) config('services.ai.gemini.model', 'gemini-3.8-flash'),
                (string) config('services.ai.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta'),
                (int) config('services.ai.gemini.timeout', 30),
            ),
            default => new DisabledAiClient,
        };
    }
}
