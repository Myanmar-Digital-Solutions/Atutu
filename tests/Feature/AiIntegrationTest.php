<?php

namespace Tests\Feature;

use App\Modules\Integrations\Ai\AiManager;
use App\Modules\Integrations\Ai\AiProviders;
use App\Modules\Integrations\Ai\Contracts\AiClient;
use App\Modules\Settings\Models\Setting;
use App\Modules\Settings\Services\SettingsConfigurator;
use App\Modules\Settings\Services\SettingsRepository;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class AiIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_gemini_is_the_default_ai_provider(): void
    {
        $this->assertSame('gemini', config('services.ai.driver'));
        $this->assertSame('gemini', app(AiClient::class)->driverName());
    }

    public function test_gemini_client_sends_the_prompt_and_returns_the_text(): void
    {
        config([
            'services.ai.gemini.api_key' => 'test-key',
            'services.ai.gemini.model' => 'gemini-3.8-flash',
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    ['content' => ['parts' => [['text' => 'Hello '], ['text' => 'Atutu']]]],
                ],
            ]),
        ]);

        $text = app(AiClient::class)->generate('Say hello');

        $this->assertSame('Hello Atutu', $text);

        Http::assertSent(function (Request $request): bool {
            return str_contains($request->url(), '/models/gemini-3.8-flash:generateContent')
                && $request->hasHeader('x-goog-api-key', 'test-key')
                && $request['contents'][0]['parts'][0]['text'] === 'Say hello';
        });
    }

    public function test_gemini_client_surfaces_provider_errors(): void
    {
        config(['services.ai.gemini.api_key' => 'test-key']);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['message' => 'User location is not supported for the API use.'],
            ], 400),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('User location is not supported for the API use.');

        app(AiClient::class)->generate('Say hello');
    }

    public function test_a_rate_limited_provider_is_asked_again(): void
    {
        config([
            'services.ai.gemini.api_key' => 'test-key',
            'services.ai.retry_backoff_ms' => 0,
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push(['error' => ['message' => 'Resource has been exhausted out of quota.']], 429)
                ->push(['candidates' => [
                    ['content' => ['parts' => [['text' => 'Hello Atutu']]]],
                ]]),
        ]);

        $this->assertSame('Hello Atutu', app(AiClient::class)->generate('Say hello'));

        Http::assertSentCount(2);
    }

    public function test_a_refusal_is_not_paid_for_twice(): void
    {
        config([
            'services.ai.gemini.api_key' => 'test-key',
            'services.ai.retry_attempts' => 3,
            'services.ai.retry_backoff_ms' => 0,
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['message' => 'User location is not supported for the API use.'],
            ], 400),
        ]);

        try {
            app(AiClient::class)->generate('Say hello');
            $this->fail('Expected the refusal to surface.');
        } catch (RuntimeException) {
            Http::assertSentCount(1);
        }
    }

    public function test_gemini_client_requires_a_key(): void
    {
        config(['services.ai.gemini.api_key' => '']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The Gemini API key is not configured.');

        app(AiClient::class)->generate('Say hello');
    }

    public function test_disabled_driver_refuses_to_generate(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The AI integration is disabled.');

        (new AiManager('disabled'))->generate('Say hello');
    }

    public function test_integrations_settings_page_shows_every_provider(): void
    {
        $admin = User::factory()->admin()->create();

        $response = $this->actingAs($admin)
            ->get(route('admin.settings.show', 'integrations'))
            ->assertOk()
            ->assertSee('AI provider')
            ->assertSee('Google Gemini')
            ->assertSee('Gemini API key')
            ->assertSee('OpenAI API key')
            ->assertSee('Anthropic Claude API key')
            ->assertSee('Groq API key')
            ->assertSee('Mistral AI API key')
            ->assertSee('DeepSeek API key')
            ->assertSee('xAI Grok API key')
            ->assertSee('Ollama (local) API key (optional)');

        foreach (array_keys(AiProviders::options()) as $driver) {
            $response->assertSee($driver);
        }
    }

    public function test_admin_saves_the_gemini_key_encrypted_and_it_overrides_config(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->put(route('admin.settings.update', 'integrations'), [
                'settings' => [
                    'ai_driver' => 'gemini',
                    'gemini_api_key' => 'secret-test-key',
                    'gemini_model' => 'gemini-3.8-flash',
                    'gemini_base_url' => 'https://generativelanguage.googleapis.com/v1beta',
                    'gemini_timeout' => '30',
                    'ai_layout_max_per_run' => 6,
                ],
            ])
            ->assertRedirect(route('admin.settings.show', 'integrations'))
            ->assertSessionHasNoErrors();

        $settings = app(SettingsRepository::class);
        $this->assertSame('secret-test-key', $settings->get('integrations.gemini_api_key'));

        $stored = Setting::query()->where('key', 'integrations.gemini_api_key')->value('value');
        $this->assertStringNotContainsString('secret-test-key', (string) $stored);
        $this->assertStringContainsString('enc:v1:', (string) $stored);

        app(SettingsConfigurator::class)->apply();
        $this->assertSame('secret-test-key', config('services.ai.gemini.api_key'));
        $this->assertSame('gemini', config('services.ai.driver'));
    }

    public function test_each_provider_key_is_stored_separately_and_encrypted(): void
    {
        $admin = User::factory()->admin()->create();

        $payload = [
            'ai_driver' => 'groq',
            'ai_layout_max_per_run' => 6,
        ];

        foreach (array_keys(AiProviders::all()) as $driver) {
            $payload[$driver.'_api_key'] = $driver.'-key';
            $payload[$driver.'_model'] = $driver.'-model';
        }

        $this->actingAs($admin)
            ->put(route('admin.settings.update', 'integrations'), ['settings' => $payload])
            ->assertSessionHasNoErrors();

        $settings = app(SettingsRepository::class);

        foreach (array_keys(AiProviders::all()) as $driver) {
            $this->assertSame($driver.'-key', $settings->get('integrations.'.$driver.'_api_key'));
            $this->assertStringContainsString(
                'enc:v1:',
                (string) Setting::query()->where('key', 'integrations.'.$driver.'_api_key')->value('value'),
            );
        }

        app(SettingsConfigurator::class)->apply();

        $this->assertSame('groq-key', config('services.ai.groq.api_key'));
        $this->assertSame('groq-model', config('services.ai.groq.model'));
        $this->assertSame('groq', app(AiClient::class)->driverName());
    }

    public function test_openai_compatible_provider_is_asked_at_its_own_endpoint(): void
    {
        config([
            'services.ai.driver' => 'deepseek',
            'services.ai.deepseek.api_key' => 'ds-key',
            'services.ai.deepseek.model' => 'deepseek-chat',
        ]);

        Http::fake([
            'api.deepseek.com/*' => Http::response([
                'choices' => [['message' => ['content' => 'Drafted.']]],
            ]),
        ]);

        $this->assertSame('Drafted.', app(AiClient::class)->generate('Draft a listing'));

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://api.deepseek.com/v1/chat/completions'
                && $request->hasHeader('Authorization', 'Bearer ds-key')
                && $request['model'] === 'deepseek-chat'
                && $request['messages'][0]['content'] === 'Draft a listing';
        });
    }

    public function test_anthropic_is_asked_through_the_messages_api(): void
    {
        config([
            'services.ai.driver' => 'anthropic',
            'services.ai.anthropic.api_key' => 'sk-test',
            'services.ai.anthropic.model' => 'claude-sonnet-4-6',
        ]);

        Http::fake([
            'api.anthropic.com/*' => Http::response([
                'content' => [['type' => 'text', 'text' => 'Carefully.']],
            ]),
        ]);

        $this->assertSame('Carefully.', app(AiClient::class)->generate('Answer gently'));

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://api.anthropic.com/v1/messages'
                && $request->hasHeader('x-api-key', 'sk-test')
                && $request->hasHeader('anthropic-version')
                && $request['max_tokens'] > 0
                && $request['messages'][0]['role'] === 'user';
        });
    }

    public function test_local_ollama_answers_without_a_key(): void
    {
        config([
            'services.ai.driver' => 'ollama',
            'services.ai.ollama.api_key' => '',
            'services.ai.ollama.base_url' => 'http://127.0.0.1:11434/v1',
            'services.ai.ollama.model' => 'llama3.1',
        ]);

        Http::fake([
            'http://127.0.0.1:11434/*' => Http::response([
                'choices' => [['message' => ['content' => '{"items":[]}']]],
            ]),
        ]);

        $this->assertSame('{"items":[]}', app(AiClient::class)->generate('Say hi'));
        $this->assertSame([], app(AiClient::class)->generateJson('List seats')['items']);
        $this->assertTrue(AiProviders::isReady('ollama'));

        Http::assertSent(fn (Request $request): bool => ! $request->hasHeader('Authorization'));
    }

    public function test_a_provider_without_a_key_is_not_offered_to_the_harvester(): void
    {
        config(['services.ai.driver' => 'groq', 'services.ai.groq.api_key' => '']);
        $this->assertFalse(AiProviders::isReady('groq'));

        config(['services.ai.driver' => 'disabled']);
        $this->assertFalse(AiProviders::isReady('disabled'));

        config(['services.ai.groq.api_key' => 'groq-key']);
        $this->assertTrue(AiProviders::isReady('groq'));
    }

    public function test_blank_key_keeps_the_stored_key(): void
    {
        $admin = User::factory()->admin()->create();
        $settings = app(SettingsRepository::class);
        $settings->setMany([
            'integrations.gemini_api_key' => SettingsRepository::encryptSecret('existing-key'),
        ], 'integrations');

        $this->actingAs($admin)
            ->put(route('admin.settings.update', 'integrations'), [
                'settings' => [
                    'ai_driver' => 'gemini',
                    'gemini_api_key' => '',
                    'gemini_model' => 'gemini-3.8-flash',
                    'gemini_timeout' => '30',
                    'ai_layout_max_per_run' => 6,
                ],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('existing-key', $settings->get('integrations.gemini_api_key'));
    }
}
