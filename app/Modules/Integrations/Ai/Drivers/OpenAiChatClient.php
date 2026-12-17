<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Ai\Drivers;

use App\Modules\Integrations\Ai\Contracts\AiClient;
use App\Modules\Integrations\Ai\Contracts\AiVisionClient;
use App\Modules\Integrations\Ai\Support\JsonExtractor;
use App\Modules\Integrations\Ai\Support\TransientAiFailure;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/*
 * The chat-completions dialect, which OpenAI, Groq, Mistral, DeepSeek, xAI
 * and Ollama all answer. One client, because the request differs between
 * them only in endpoint and model name.
 */
class OpenAiChatClient implements AiClient, AiVisionClient
{
    public function __construct(
        private readonly string $apiKey,
        private readonly string $model,
        private readonly string $baseUrl,
        private readonly int $timeout,
        private readonly string $driver,
        private readonly string $label,
        private readonly bool $keyless = false,
    ) {}

    public function generate(string $prompt): string
    {
        return $this->ask($prompt, []);
    }

    public function generateJson(string $prompt): array
    {
        return JsonExtractor::parse(
            $this->ask($prompt, ['response_format' => ['type' => 'json_object']]),
            $this->label,
        );
    }

    public function driverName(): string
    {
        return $this->driver;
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
            $this->ask($prompt, ['response_format' => ['type' => 'json_object']], [$mime => $image]),
            $this->label,
        );
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  array<string, string>  $images  media type => raw bytes
     */
    private function ask(string $prompt, array $extra, array $images = []): string
    {
        if ($this->apiKey === '' && ! $this->keyless) {
            throw new RuntimeException("The {$this->label} API key is not configured. Set it in Settings > Integrations.");
        }

        $request = Http::timeout($this->timeout)->acceptJson();

        if ($this->apiKey !== '') {
            $request = $request->withHeaders(['Authorization' => 'Bearer '.$this->apiKey]);
        }

        $content = $images === []
            ? $prompt
            : $this->contentWithImages($prompt, $images);

        $response = $request->post(
            rtrim($this->baseUrl, '/').'/chat/completions',
            array_merge([
                'model' => $this->model,
                'messages' => [['role' => 'user', 'content' => $content]],
            ], $extra),
        );

        if (! $response->successful()) {
            $message = $response->json('error.message') ?: 'HTTP '.$response->status();

            throw TransientAiFailure::resolve($response->status(), $this->label.' request failed: '.$message);
        }

        $text = trim((string) $response->json('choices.0.message.content', ''));

        if ($text === '') {
            throw new RuntimeException($this->label.' returned an empty response.');
        }

        return $text;
    }

    /**
     * The chat-dialect image part is a data URL rather than a separate upload, so
     * the photo travels inside the same JSON body as the question about it.
     *
     * @param  array<string, string>  $images
     * @return list<array<string, mixed>>
     */
    private function contentWithImages(string $prompt, array $images): array
    {
        $parts = array_map(
            static fn (string $image, string $mime): array => [
                'type' => 'image_url',
                'image_url' => ['url' => 'data:'.$mime.';base64,'.base64_encode($image)],
            ],
            $images,
            array_keys($images),
        );

        $parts[] = ['type' => 'text', 'text' => $prompt];

        return $parts;
    }
}
