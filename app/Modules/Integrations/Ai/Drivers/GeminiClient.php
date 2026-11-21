<?php

namespace App\Modules\Integrations\Ai\Drivers;

use App\Modules\Integrations\Ai\Contracts\AiClient;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GeminiClient implements AiClient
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
        $text = $this->ask($prompt, ['responseMimeType' => 'application/json']);

        // Some models wrap JSON in prose or fences even in JSON mode.
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        $json = $start !== false && $end !== false && $end > $start
            ? substr($text, $start, $end - $start + 1)
            : $text;

        $decoded = json_decode($json, true);

        if (! is_array($decoded)) {
            throw new RuntimeException('Gemini returned JSON that could not be parsed.');
        }

        return $decoded;
    }

    public function driverName(): string
    {
        return 'gemini';
    }

    /**
     * @param  array<string, mixed>  $generationConfig
     */
    private function ask(string $prompt, array $generationConfig): string
    {
        if ($this->apiKey === '') {
            throw new RuntimeException('The Gemini API key is not configured. Set it in Settings > Integrations > AI assistant.');
        }

        $body = [
            'contents' => [
                ['parts' => [['text' => $prompt]]],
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

            throw new RuntimeException('Gemini request failed: '.$message);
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
