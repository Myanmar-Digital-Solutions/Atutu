<?php

namespace App\Modules\Integrations\Ai\Contracts;

interface AiClient
{
    public function generate(string $prompt): string;

    /**
     * @return array<string, mixed>
     */
    public function generateJson(string $prompt): array;

    public function driverName(): string;
}
