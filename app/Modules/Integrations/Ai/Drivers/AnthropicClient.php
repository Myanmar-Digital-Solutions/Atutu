<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Ai\Drivers;

use App\Modules\Integrations\Ai\Contracts\AiClient;
use App\Modules\Integrations\Ai\Contracts\AiVisionClient;
use App\Modules\Integrations\Ai\Support\JsonExtractor;
use App\Modules\Integrations\Ai\Support\TransientAiFailure;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class AnthropicClient implements AiClient, AiVisionClient
{
    /** The Messages API makes an output cap mandatory rather than inferring one. */
    private const MAX_TOKENS = 4096;

    private const VERSION = '2023-06-01';

    public function __construct(
        private readonly string $apiKey,
        private readonly string $model,
        private readonly string $baseUrl,
        private readonly int $timeout,
    ) {}

    public function generate(string $prompt): string
    {
        return $this->ask($prompt);
    }

    public function generateJson(string $prompt): array
    {
        return JsonExtractor::parse($this->ask($prompt), 'Claude');
    }

    public function driverName(): string
    {
        return 'anthropic';
    }

    public function supportsVision(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function generateJsonFromImage(string $prompt, string $image, string $mime): array
    {
        return JsonExtractor::parse($this->ask($prompt, [$mime => $image]), 'Claude');
    }

    /**
     * @param  array<string, string>  $images  media type => raw bytes
     */
    private function ask(string $prompt, array $images = []): string
    {
        if ($this->apiKey === '') {
            throw new RuntimeException('The Anthropic API key is not configured. Set it in Settings > Integrations.');
        }

        $content = [];

        foreach ($images as $mime => $image) {
            $content[] = [
                'type' => 'image',
                'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => base64_encode($image)],
            ];
        }

        $content[] = ['type' => 'text', 'text' => $prompt];

        $response = Http::timeout($this->timeout)
            ->withHeaders([
                'x-api-key' => $this->apiKey,
                'anthropic-version' => self::VERSION,
            ])
            ->acceptJson()
            ->post(rtrim($this->baseUrl, '/').'/messages', [
                'model' => $this->model,
                'max_tokens' => self::MAX_TOKENS,
                'messages' => [['role' => 'user', 'content' => $content]],
            ]);

        if (! $response->successful()) {
            $message = $response->json('error.message') ?: 'HTTP '.$response->status();

            throw TransientAiFailure::resolve($response->status(), 'Anthropic request failed: '.$message);
        }

        $blocks = $response->json('content', []);
        $text = trim(implode('', array_map(
            static fn (array $block): string => ($block['type'] ?? null) === 'text' ? (string) ($block['text'] ?? '') : '',
            is_array($blocks) ? $blocks : [],
        )));

        if ($text === '') {
            throw new RuntimeException('Anthropic returned an empty response.');
        }

        return $text;
    }
}
