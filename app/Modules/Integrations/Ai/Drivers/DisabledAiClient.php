<?php

namespace App\Modules\Integrations\Ai\Drivers;

use App\Modules\Integrations\Ai\Contracts\AiClient;
use RuntimeException;

class DisabledAiClient implements AiClient
{
    public function generate(string $prompt): string
    {
        throw new RuntimeException('The AI integration is disabled. Enable a provider in Settings > Integrations > AI assistant.');
    }

    public function generateJson(string $prompt): array
    {
        $this->generate($prompt);

        return [];
    }

    public function driverName(): string
    {
        return 'disabled';
    }
}
