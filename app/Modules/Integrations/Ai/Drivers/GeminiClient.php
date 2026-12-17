<?php

namespace App\Modules\Integrations\Ai\Drivers;

use App\Modules\Integrations\Ai\Contracts\AiClient;
use App\Modules\Integrations\Ai\Contracts\AiVisionClient;
use App\Modules\Integrations\Ai\Support\JsonExtractor;
use App\Modules\Integrations\Ai\Support\TransientAiFailure;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GeminiClient implements AiClient, AiVisionClient
{
    public function __construct(
        private readonly string $apiKey,
        private readonly string $model,
        private readonly string $baseUrl,
        private readonly int $timeout,
    ) {}

    public function generate(string $prompt): string
    {
        return $this->ask($prompt, []);
    }

    public function generateJson(string $prompt): array
    {
        return JsonExtractor::parse(
            $this->ask($prompt, ['responseMimeType' => 'application/json']),
            'Gemini',
        );
    }

    public function driverName(): string
    {
        return 'gemini';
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
        return JsonExtractor::parse(
            $this->ask($prompt, ['responseMimeType' => 'application/json'], [$mime => $image]),
            'Gemini',
        );
    }

    /**
     * @param  array<string, mixed>  $generationConfig
     * @param  array<string, string>  $images  media type => raw bytes
     */
    private function ask(string $prompt, array $generationConfig, array $images = []): string
    {
        if ($this->apiKey === '') {
            throw new RuntimeException('The Gemini API key is not configured. Set it in Settings > Integrations.');
        }

        $parts = [];

        foreach ($images as $mime => $image) {
            $parts[] = ['inlineData' => ['mimeType' => $mime, 'data' => base64_encode($image)]];
        }

        $parts[] = ['text' => $prompt];

        $body = [
            'contents' => [
                ['parts' => $parts],
            ],
        ];

        if ($generationConfig !== []) {
            $body['generationConfig'] = $generationConfig;
        }

        $response = Http::timeout($this->timeout)
            ->withHeaders(['x-goog-api-key' => $this->apiKey])
            ->acceptJson()
            ->post(rtrim($this->baseUrl, '/').'/models/'.$this->model.':generateContent', $body);

        if (! $response->successful()) {
            $message = $response->json('error.message') ?: 'HTTP '.$response->status();

            throw TransientAiFailure::resolve($response->status(), 'Gemini request failed: '.$message);
        }

        $parts = $response->json('candidates.0.content.parts', []);
        $text = trim(implode('', array_map(
            static fn (array $part): string => (string) ($part['text'] ?? ''),
            is_array($parts) ? $parts : [],
        )));

        if ($text === '') {
            throw new RuntimeException('Gemini returned an empty response.');
        }

        return $text;
    }
}
