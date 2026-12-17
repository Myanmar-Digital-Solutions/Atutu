<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Ai;

use App\Modules\Integrations\Ai\Contracts\AiClient;
use App\Modules\Integrations\Ai\Contracts\AiVisionClient;
use App\Modules\Integrations\Ai\Support\TransientAiFailure;
use App\Modules\Shared\Support\RetryLoop;
use RuntimeException;

/**
 * Wraps an AiClient and re-asks a provider that failed transiently. A refusal
 * (bad key, unsupported region, filtered prompt) passes straight through, so
 * the decorator never pays for a reply the provider will not give.
 */
class RetryingAiClient implements AiClient, AiVisionClient
{
    public function __construct(
        private readonly AiClient $inner,
        private readonly int $attempts = 3,
        private readonly int $backoffMs = 400,
    ) {}

    public function generate(string $prompt): string
    {
        return RetryLoop::run(
            fn () => $this->inner->generate($prompt),
            $this->attempts,
            $this->backoffMs,
            TransientAiFailure::class,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function generateJson(string $prompt): array
    {
        return RetryLoop::run(
            fn () => $this->inner->generateJson($prompt),
            $this->attempts,
            $this->backoffMs,
            TransientAiFailure::class,
        );
    }

    public function driverName(): string
    {
        return $this->inner->driverName();
    }

    public function supportsVision(): bool
    {
        return $this->inner instanceof AiVisionClient && $this->inner->supportsVision();
    }

    /**
     * @return array<string, mixed>
     */
    public function generateJsonFromImage(string $prompt, string $image, string $mime): array
    {
        if (! $this->supportsVision()) {
            throw new RuntimeException('The active AI provider cannot read images.');
        }

        /** @var AiVisionClient $inner */
        $inner = $this->inner;

        return RetryLoop::run(
            fn () => $inner->generateJsonFromImage($prompt, $image, $mime),
            $this->attempts,
            $this->backoffMs,
            TransientAiFailure::class,
        );
    }
}
