<?php

namespace Tests\Feature;

use App\Modules\Settings\Models\Setting;
use App\Modules\Settings\Services\SettingsConfigurator;
use App\Modules\Settings\Services\SettingsRepository;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminSettingsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function admin(array $attributes = []): User
    {
        return User::factory()->admin()->create(array_merge([
            'name' => 'Admin',
            'email' => 'admin@atutu.test',
            'password' => 'correct-horse',
        ], $attributes));
    }

    public function test_guests_are_redirected_to_the_admin_login_page(): void
    {
        $this->get('/admin/settings')->assertRedirect(route('admin.login'));
        $this->get('/admin/settings/general')->assertRedirect(route('admin.login'));
    }

    public function test_non_admin_users_cannot_open_settings(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('admin.settings.index'))->assertForbidden();
        $this->actingAs($user)->get(route('admin.settings.show', 'general'))->assertForbidden();
    }

    public function test_admin_can_open_every_settings_group(): void
    {
        $this->actingAs($this->admin());

        $this->get(route('admin.settings.index'))
            ->assertRedirect(route('admin.settings.show', 'general'));

        foreach (array_keys(config('settings.groups')) as $group) {
            $this->get(route('admin.settings.show', $group))
                ->assertOk()
                ->assertSee('Save changes');
        }

        $this->get(route('admin.settings.show', 'not-a-group'))->assertNotFound();
    }

    public function test_admin_can_save_delivery_fee_bounds(): void
    {
        $this->actingAs($this->admin())
            ->put(route('admin.settings.update', 'delivery'), [
                'settings' => [
                    'standard_min_fee' => '6000',
                    'standard_max_fee' => '9000',
                    'same_day_min_fee' => '0',
                    'same_day_max_fee' => '0',
                    'express_min_fee' => '0',
                    'express_max_fee' => '0',
                ],
            ])
            ->assertRedirect(route('admin.settings.show', 'delivery'))
            ->assertSessionHasNoErrors();

        app(SettingsConfigurator::class)->apply();

        $this->assertSame(6000, config('delivery.services.standard.min_fee'));
        $this->assertSame(9000, config('delivery.services.standard.max_fee'));
    }

    public function test_admin_can_save_general_settings(): void
    {
        $this->actingAs($this->admin())
            ->put(route('admin.settings.update', 'general'), [
                'settings' => [
                    'app_name' => 'Atutu HQ',
                    'tagline' => 'Stay close',
                    'description' => 'A calmer way to stay in touch.',
                    'support_email' => 'help@atutu.test',
                    'support_phone' => '+959555000111',
                    'support_url' => 'https://help.atutu.test',
                    'contact_address' => 'Yangon',
                    'timezone' => 'Asia/Yangon',
                    'date_format' => 'Y-m-d',
                    'time_format' => 'H:i',
                ],
            ])
            ->assertRedirect(route('admin.settings.show', 'general'))
            ->assertSessionHasNoErrors();

        $settings = app(SettingsRepository::class);

        $this->assertSame('Atutu HQ', $settings->get('general.app_name'));
        $this->assertSame('Asia/Yangon', $settings->get('general.timezone'));
        $this->assertSame('Y-m-d', $settings->get('general.date_format'));

        $this->assertDatabaseHas('settings', [
            'group' => 'general',
            'key' => 'general.app_name',
        ]);
    }

    public function test_unchecked_booleans_are_saved_as_false_and_cleared_multiselects_as_empty(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->put(route('admin.settings.update', 'calls'), [
                'settings' => [
                    'ringing_timeout' => '90',
                    'max_duration_minutes' => '0',
                ],
            ])
            ->assertSessionHasNoErrors();

        $settings = app(SettingsRepository::class);

        $this->assertFalse($settings->get('calls.enabled'));
        $this->assertFalse($settings->get('calls.video_enabled'));
        $this->assertFalse($settings->get('calls.force_relay'));

        $this->actingAs($admin)
            ->put(route('admin.settings.update', 'language'), [
                'settings' => [
                    'default_locale' => 'en',
                    'fallback_locale' => 'en',
                ],
            ])
            ->assertSessionHasNoErrors();

        $settings = app(SettingsRepository::class);

        $this->assertSame([], $settings->get('language.enabled_locales'));
    }

    public function test_secret_values_are_encrypted_and_kept_when_left_blank(): void
    {
        $admin = $this->admin();
        $payload = [
            'mailer' => 'smtp',
            'host' => 'smtp.atutu.test',
            'port' => '587',
            'scheme' => 'smtp',
            'timeout' => '15',
            'username' => 'postmaster',
            'from_address' => 'hello@atutu.test',
            'from_name' => 'Atutu',
            'reply_to_address' => '',
            'reply_to_name' => '',
        ];

        $this->actingAs($admin)
            ->put(route('admin.settings.update', 'mail'), [
                'settings' => $payload + ['password' => 'super-secret'],
            ])
            ->assertSessionHasNoErrors();

        $stored = Setting::query()->where('key', 'mail.password')->sole();
        $this->assertStringNotContainsString('super-secret', $stored->value);
        $this->assertSame('super-secret', app(SettingsRepository::class)->get('mail.password'));

        $this->actingAs($admin)
            ->put(route('admin.settings.update', 'mail'), [
                'settings' => $payload + ['password' => ''],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('super-secret', app(SettingsRepository::class)->get('mail.password'));

        $this->actingAs($admin)
            ->put(route('admin.settings.update', 'mail'), [
                'settings' => $payload,
                'clear_settings' => ['password' => '1'],
            ])
            ->assertSessionHasNoErrors();

        $this->assertNull(app(SettingsRepository::class)->get('mail.password'));
        $this->assertDatabaseMissing('settings', ['key' => 'mail.password']);
    }

    public function test_invalid_settings_are_rejected(): void
    {
        $this->actingAs($this->admin())
            ->put(route('admin.settings.update', 'theme'), [
                'settings' => [
                    'primary_color' => 'not-a-colour',
                    'accent_color' => '#7c3aed',
                    'surface_color' => '#f4f5f8',
                    'dark_mode' => 'purple',
                    'font_family' => 'Inter',
                    'border_radius' => '999',
                    'sidebar_style' => 'dark',
                ],
            ])
            ->assertSessionHasErrors([
                'settings.primary_color',
                'settings.dark_mode',
                'settings.border_radius',
            ]);

        $this->assertDatabaseCount('settings', 0);
    }

    /**
     * The theme group's required fields, so a branding upload can be posted on
     * its own the way the settings form posts the whole group.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function theme(array $overrides = []): array
    {
        return array_merge([
            'primary_color' => '#4f46e5',
            'accent_color' => '#7c3aed',
            'surface_color' => '#f4f5f8',
            'dark_mode' => 'system',
            'border_radius' => '14',
        ], $overrides);
    }

    public function test_the_theme_page_offers_upload_boxes_for_the_branding_images(): void
    {
        $this->actingAs($this->admin())
            ->get(route('admin.settings.show', 'theme'))
            ->assertOk()
            ->assertSee('name="settings[logo_url]"', false)
            ->assertSee('name="settings[favicon_url]"', false)
            ->assertSee('name="settings[login_background_url]"', false)
            ->assertDontSee('Paste a hosted image URL');
    }

    public function test_branding_images_upload_to_the_public_disk_and_stay_urls(): void
    {
        Storage::fake('public');

        $this->actingAs($this->admin())
            ->put(route('admin.settings.update', 'theme'), [
                'settings' => $this->theme([
                    'logo_url' => UploadedFile::fake()->image('logo.png'),
                    'login_background_url' => UploadedFile::fake()->image('hero.jpg'),
                ]),
            ])
            ->assertSessionHasNoErrors();

        $settings = app(SettingsRepository::class);
        $logo = (string) $settings->get('theme.logo_url');

        $this->assertStringContainsString('/storage/settings/theme/logo_url/', $logo);
        $this->assertCount(1, Storage::disk('public')->allFiles('settings/theme/logo_url'));
        $this->assertCount(1, Storage::disk('public')->allFiles('settings/theme/login_background_url'));
        $this->assertDatabaseMissing('settings', ['key' => 'theme.favicon_url']);

        app(SettingsConfigurator::class)->apply();

        $this->assertSame($logo, config('atutu.theme.logo_url'));
    }

    public function test_uploading_a_replacement_branding_image_removes_the_previous_file(): void
    {
        Storage::fake('public');
        $admin = $this->admin();

        $this->actingAs($admin)
            ->put(route('admin.settings.update', 'theme'), [
                'settings' => $this->theme(['favicon_url' => UploadedFile::fake()->image('tab.png')]),
            ])
            ->assertSessionHasNoErrors();

        $previous = (string) app(SettingsRepository::class)->get('theme.favicon_url');

        $this->actingAs($admin)
            ->put(route('admin.settings.update', 'theme'), [
                'settings' => $this->theme(['favicon_url' => UploadedFile::fake()->image('tab-2026.png')]),
            ])
            ->assertSessionHasNoErrors();

        $current = (string) app(SettingsRepository::class)->get('theme.favicon_url');

        $this->assertNotSame($previous, $current);
        $this->assertCount(1, Storage::disk('public')->allFiles('settings/theme/favicon_url'));
        Storage::disk('public')->assertMissing(ltrim(Str::after($previous, '/storage/'), '/'));
    }

    public function test_saving_other_theme_settings_keeps_the_uploaded_branding_image(): void
    {
        Storage::fake('public');
        $admin = $this->admin();

        $this->actingAs($admin)
            ->put(route('admin.settings.update', 'theme'), [
                'settings' => $this->theme(['logo_url' => UploadedFile::fake()->image('logo.png')]),
            ])
            ->assertSessionHasNoErrors();

        $logo = app(SettingsRepository::class)->get('theme.logo_url');

        $this->actingAs($admin)
            ->put(route('admin.settings.update', 'theme'), [
                'settings' => $this->theme(['primary_color' => '#0f766e']),
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame($logo, app(SettingsRepository::class)->get('theme.logo_url'));
    }

    public function test_a_branding_image_can_be_removed_again(): void
    {
        Storage::fake('public');
        $admin = $this->admin();

        $this->actingAs($admin)
            ->put(route('admin.settings.update', 'theme'), [
                'settings' => $this->theme(['logo_url' => UploadedFile::fake()->image('logo.png')]),
            ])
            ->assertSessionHasNoErrors();

        $stored = (string) app(SettingsRepository::class)->get('theme.logo_url');

        $this->actingAs($admin)
            ->get(route('admin.settings.show', 'theme'))
            ->assertOk()
            ->assertSee($stored, false)
            ->assertSee('Remove this image');

        $this->actingAs($admin)
            ->put(route('admin.settings.update', 'theme'), [
                'settings' => $this->theme(),
                'clear_settings' => ['logo_url' => '1'],
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('settings', ['key' => 'theme.logo_url']);
        $this->assertNull(app(SettingsRepository::class)->get('theme.logo_url'));
        Storage::disk('public')->assertMissing(ltrim(Str::after($stored, '/storage/'), '/'));
    }

    public function test_branding_uploads_must_be_images(): void
    {
        Storage::fake('public');

        $this->actingAs($this->admin())
            ->put(route('admin.settings.update', 'theme'), [
                'settings' => $this->theme([
                    'logo_url' => UploadedFile::fake()->create('brand-guide.pdf', 64, 'application/pdf'),
                ]),
            ])
            ->assertSessionHasErrors('settings.logo_url');

        $this->assertDatabaseMissing('settings', ['key' => 'theme.logo_url']);
    }

    public function test_saved_settings_override_runtime_configuration(): void
    {
        $settings = app(SettingsRepository::class);

        $settings->setMany([
            'mail.host' => 'smtp.atutu.test',
            'mail.password' => SettingsRepository::encryptSecret('secret'),
            'calls.ringing_timeout' => 45,
            'calls.enabled' => false,
            'sms.driver' => 'twilio',
            'security.registration_enabled' => false,
        ]);

        app(SettingsConfigurator::class)->apply();

        $this->assertSame('smtp.atutu.test', config('mail.mailers.smtp.host'));
        $this->assertSame('secret', config('mail.mailers.smtp.password'));
        $this->assertSame(45, config('atutu.calls.ringing_timeout'));
        $this->assertFalse(config('atutu.calls.enabled'));
        $this->assertSame('twilio', config('services.sms.driver'));
        $this->assertFalse(config('atutu.security.registration_enabled'));
    }

    public function test_admin_can_save_google_analytics_settings(): void
    {
        $this->actingAs($this->admin())
            ->put(route('admin.settings.update', 'conversions'), [
                'settings' => [
                    'tracking_enabled' => '1',
                    'ga_measurement_id' => 'G-ABC1234567',
                ],
            ])
            ->assertRedirect(route('admin.settings.show', 'conversions'))
            ->assertSessionHasNoErrors();

        $settings = app(SettingsRepository::class);

        $this->assertTrue($settings->get('conversions.tracking_enabled'));
        $this->assertSame('G-ABC1234567', $settings->get('conversions.ga_measurement_id'));

        app(SettingsConfigurator::class)->apply();

        $this->assertTrue(config('atutu.analytics.enabled'));
        $this->assertSame('G-ABC1234567', config('atutu.analytics.google_analytics_id'));
    }

    public function test_invalid_google_analytics_measurement_ids_are_rejected(): void
    {
        $this->actingAs($this->admin())
            ->put(route('admin.settings.update', 'conversions'), [
                'settings' => [
                    'ga_measurement_id' => 'UA-123456-1',
                ],
            ])
            ->assertSessionHasErrors('settings.ga_measurement_id');

        $this->assertDatabaseMissing('settings', ['key' => 'conversions.ga_measurement_id']);
    }

    public function test_integrations_page_generates_api_url_from_the_current_address(): void
    {
        $this->actingAs($this->admin())
            ->get('http://192.168.1.50:8000/admin/settings/integrations')
            ->assertOk()
            ->assertSee('http://192.168.1.50:8000/api');
    }

    public function test_generated_api_url_is_saved_to_settings(): void
    {
        $this->actingAs($this->admin())
            ->get('http://192.168.1.50:8000/admin/settings/integrations')
            ->assertOk();

        $this->assertSame(
            'http://192.168.1.50:8000/api',
            app(SettingsRepository::class)->get('integrations.api_url'),
        );
        $this->assertDatabaseHas('settings', [
            'key' => 'integrations.api_url',
            'group' => 'integrations',
        ]);
    }

    public function test_saved_api_url_overrides_the_generated_value(): void
    {
        app(SettingsRepository::class)->setMany([
            'integrations.api_url' => 'https://api.atutu.test/v1',
        ], 'integrations');

        $this->actingAs($this->admin())
            ->get('http://192.168.1.50:8000/admin/settings/integrations')
            ->assertOk()
            ->assertSee('https://api.atutu.test/v1');
    }
}
