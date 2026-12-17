<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Ai;

/*
 * The AI providers the platform can talk to.
 *
 * Style is the request dialect rather than the vendor: Groq, Mistral,
 * DeepSeek, xAI and Ollama all answer an OpenAI-compatible chat completion,
 * so one client serves them and only the endpoint and model name differ.
 *
 * Literal defaults live here because three places need the same list — the
 * services configuration, the admin settings schema and the manager that
 * builds a client. Environment values still win, and a key saved in
 * Settings wins over the environment at runtime.
 */
final class AiProviders
{
    public const GEMINI = 'gemini';

    public const OPENAI = 'openai';

    public const ANTHROPIC = 'anthropic';

    private const TIMEOUT = 30;

    /**
     * @return array<string, array{label: string, style: string, env: string, model: string, base_url: string, keyless: bool}>
     */
    public static function all(): array
    {
        return [
            'gemini' => [
                'label' => 'Google Gemini',
                'style' => self::GEMINI,
                'env' => 'GEMINI',
                'model' => 'gemini-3.8-flash',
                'base_url' => 'https://generativelanguage.googleapis.com/v1beta',
                'keyless' => false,
            ],
            'openai' => [
                'label' => 'OpenAI',
                'style' => self::OPENAI,
                'env' => 'OPENAI',
                'model' => 'gpt-5.4-mini',
                'base_url' => 'https://api.openai.com/v1',
                'keyless' => false,
            ],
            'anthropic' => [
                'label' => 'Anthropic Claude',
                'style' => self::ANTHROPIC,
                'env' => 'ANTHROPIC',
                'model' => 'claude-sonnet-4-6',
                'base_url' => 'https://api.anthropic.com/v1',
                'keyless' => false,
            ],
            'groq' => [
                'label' => 'Groq',
                'style' => self::OPENAI,
                'env' => 'GROQ',
                'model' => 'openai/gpt-oss-120b',
                'base_url' => 'https://api.groq.com/openai/v1',
                'keyless' => false,
            ],
            'mistral' => [
                'label' => 'Mistral AI',
                'style' => self::OPENAI,
                'env' => 'MISTRAL',
                'model' => 'mistral-small-latest',
                'base_url' => 'https://api.mistral.ai/v1',
                'keyless' => false,
            ],
            'deepseek' => [
                'label' => 'DeepSeek',
                'style' => self::OPENAI,
                'env' => 'DEEPSEEK',
                'model' => 'deepseek-chat',
                'base_url' => 'https://api.deepseek.com/v1',
                'keyless' => false,
            ],
            'xai' => [
                'label' => 'xAI Grok',
                'style' => self::OPENAI,
                'env' => 'XAI',
                'model' => 'grok-4-fast',
                'base_url' => 'https://api.x.ai/v1',
                'keyless' => false,
            ],
            'ollama' => [
                'label' => 'Ollama (local)',
                'style' => self::OPENAI,
                'env' => 'OLLAMA',
                'model' => 'llama3.1',
                'base_url' => 'http://localhost:11434/v1',
                'keyless' => true,
            ],
        ];
    }

    /**
     * @return array<string, string> provider setting options, keyed by driver slug
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::all() as $slug => $provider) {
            $options[$slug] = $provider['label'];
        }

        $options['disabled'] = 'Disabled';

        return $options;
    }

    /**
     * @return array{label: string, style: string, env: string, model: string, base_url: string, keyless: bool}|null
     */
    public static function get(string $driver): ?array
    {
        return self::all()[$driver] ?? null;
    }

    /**
     * The settings a client is built from, with blank or half-saved values
     * falling back so an empty form cannot send a zero-second timeout.
     *
     * @return array{api_key: string, model: string, base_url: string, timeout: int}
     */
    public static function settings(string $driver): array
    {
        $provider = self::get($driver);

        return [
            'api_key' => trim((string) config("services.ai.$driver.api_key", '')),
            'model' => (string) config("services.ai.$driver.model", $provider['model'] ?? ''),
            'base_url' => rtrim((string) config("services.ai.$driver.base_url", $provider['base_url'] ?? ''), '/'),
            'timeout' => max(5, (int) config("services.ai.$driver.timeout", self::TIMEOUT)),
        ];
    }

    /**
     * Can this driver actually be asked? A local Ollama answers without one.
     */
    public static function isReady(string $driver): bool
    {
        $provider = self::get($driver);

        if ($provider === null) {
            return false;
        }

        return $provider['keyless'] || self::settings($driver)['api_key'] !== '';
    }

    /**
     * The model the active provider will be asked for, recorded alongside a
     * generated layout so a later review can tell which answer to trust.
     */
    public static function activeModel(): string
    {
        $driver = (string) config('services.ai.driver', '');

        return self::get($driver) === null ? '' : self::settings($driver)['model'];
    }
}
