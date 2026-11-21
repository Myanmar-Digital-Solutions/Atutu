<?php

namespace Tests\Feature;

use App\Modules\Integrations\Ai\AiManager;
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

    public function test_integrations_settings_page_shows_the_ai_section(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.settings.show', 'integrations'))
            ->assertOk()
            ->assertSee('AI assistant')
            ->assertSee('Gemini API key')
            ->assertSee('Google Gemini');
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
