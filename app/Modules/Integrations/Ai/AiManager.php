<?php

namespace App\Modules\Integrations\Ai;

use App\Modules\Integrations\Ai\Contracts\AiClient;
use App\Modules\Integrations\Ai\Contracts\AiVisionClient;
use App\Modules\Integrations\Ai\Drivers\AnthropicClient;
use App\Modules\Integrations\Ai\Drivers\DisabledAiClient;
use App\Modules\Integrations\Ai\Drivers\GeminiClient;
use App\Modules\Integrations\Ai\Drivers\OpenAiChatClient;
use RuntimeException;

class AiManager implements AiClient, AiVisionClient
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

    public function supportsVision(): bool
    {
        return $this->vision()?->supportsVision() ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function generateJsonFromImage(string $prompt, string $image, string $mime): array
    {
        $vision = $this->vision();

        if ($vision === null) {
            throw new RuntimeException('The active AI provider cannot read images. Choose a vision-capable one in Settings > Integrations.');
        }

        return $vision->generateJsonFromImage($prompt, $image, $mime);
    }

    /**
     * The current client when it answers with images, and nothing when it does not,
     * so a text-only provider is a missing capability rather than a failed call.
     */
    public function vision(): ?AiVisionClient
    {
        $client = $this->client();

        return $client instanceof AiVisionClient ? $client : null;
    }

    private function client(): AiClient
    {
        $provider = AiProviders::get($this->driver);

        if ($provider === null) {
            return new DisabledAiClient;
        }

        $settings = AiProviders::settings($this->driver);

        $client = match ($provider['style']) {
            AiProviders::GEMINI => new GeminiClient(
                $settings['api_key'],
                $settings['model'],
                $settings['base_url'],
                $settings['timeout'],
            ),
            AiProviders::ANTHROPIC => new AnthropicClient(
                $settings['api_key'],
                $settings['model'],
                $settings['base_url'],
                $settings['timeout'],
            ),
            default => new OpenAiChatClient(
                $settings['api_key'],
                $settings['model'],
                $settings['base_url'],
                $settings['timeout'],
                $this->driver,
                $provider['label'],
                $provider['keyless'],
            ),
        };

        // A provider that rate-limits or 5xxs clears on its own; a refusal does
        // not, so only the transient half of the failure class is retried.
        $attempts = (int) config('services.ai.retry_attempts', 3);

        return $attempts > 1
            ? new RetryingAiClient($client, $attempts, (int) config('services.ai.retry_backoff_ms', 400))
            : $client;
    }
}
