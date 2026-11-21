<?php

namespace Tests\Feature;

use App\Modules\Bills\Models\BillPayment;
use App\Modules\Bills\Models\BillProduct;
use App\Modules\Bills\Models\BillProvider;
use App\Modules\Dictionary\Models\DictionaryEntry;
use App\Modules\Settings\Services\SettingsConfigurator;
use App\Modules\Settings\Services\SettingsRepository;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminEverydayModulesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create(['name' => 'Admin']);
    }

    private function provider(string $slug = 'mpt'): BillProvider
    {
        return BillProvider::query()->create([
            'slug' => $slug,
            'name' => strtoupper($slug),
            'category' => BillProvider::CATEGORY_MOBILE,
            'description' => 'Test provider',
            'icon' => 'smartphone',
            'color' => '#1B5EA8',
            'account_label' => 'Phone number',
            'is_active' => true,
            'sort_order' => 0,
        ]);
    }

    private function entry(string $word = 'hello'): DictionaryEntry
    {
        return DictionaryEntry::query()->create([
            'word' => $word,
            'myanmar' => 'မင်္ဂလာပါ',
            'definition' => 'A greeting.',
            'category' => 'greetings',
            'is_featured' => false,
        ]);
    }

    public function test_guests_and_non_admins_cannot_reach_the_new_panels(): void
    {
        foreach (['admin.bills.index', 'admin.weather.index', 'admin.dictionary.index'] as $name) {
            $this->get(route($name))->assertRedirect(route('admin.login'));
        }

        $member = User::factory()->create();

        foreach (['admin.bills.index', 'admin.weather.index', 'admin.dictionary.index'] as $name) {
            $this->actingAs($member)->get(route($name))->assertForbidden();
        }
    }

    public function test_admin_can_toggle_bill_providers_and_products(): void
    {
        $provider = $this->provider();
        $product = BillProduct::query()->create([
            'bill_provider_id' => $provider->id,
            'sku' => 'MPT-1000',
            'name' => 'MPT 1,000 ATT top-up',
            'type' => 'topup',
            'amount' => 1000,
            'is_active' => true,
            'sort_order' => 0,
        ]);

        $this->actingAs($this->admin);

        $this->post(route('admin.bills.providers.toggle', $provider))
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertFalse($provider->fresh()->is_active);

        $this->post(route('admin.bills.products.toggle', $product))
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertFalse($product->fresh()->is_active);
    }

    public function test_admin_can_filter_and_export_bill_payments(): void
    {
        $provider = $this->provider();
        $customer = User::factory()->create(['name' => 'Khin Mya']);

        BillPayment::query()->create([
            'reference' => 'BP-TEST-0001',
            'user_id' => $customer->id,
            'bill_provider_id' => $provider->id,
            'kind' => BillPayment::KIND_TOPUP,
            'account_number' => '09777777777',
            'customer_name' => 'Khin Mya',
            'amount' => 1000,
            'fee' => 50,
            'total' => 1050,
            'currency' => 'ATT',
            'status' => BillPayment::STATUS_PAID,
            'paid_at' => now(),
        ]);

        $this->actingAs($this->admin);

        $this->get(route('admin.bills.payments', ['status' => BillPayment::STATUS_PAID, 'q' => 'BP-TEST']))
            ->assertOk()
            ->assertSee('BP-TEST-0001');

        $this->get(route('admin.bills.payments.export'))
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
    }

    public function test_admin_can_create_update_toggle_and_delete_dictionary_entries(): void
    {
        $this->actingAs($this->admin);

        $this->post(route('admin.dictionary.entries.store'), [
            'word' => 'Hello',
            'myanmar' => 'မင်္ဂလာပါ',
            'definition' => 'A greeting.',
            'category' => 'greetings',
            'synonyms' => 'hi, hey',
            'is_featured' => 1,
        ])->assertRedirect(route('admin.dictionary.entries'));

        $entry = DictionaryEntry::query()->where('word', 'Hello')->sole();
        $this->assertSame(['hi', 'hey'], $entry->synonyms);
        $this->assertTrue($entry->is_featured);

        $this->patch(route('admin.dictionary.entries.update', $entry), [
            'word' => 'Hello',
            'myanmar' => 'မင်္ဂလာပါ',
            'definition' => 'A common greeting.',
            'category' => 'greetings',
        ])->assertRedirect(route('admin.dictionary.entries'));

        $this->assertSame('A common greeting.', $entry->fresh()->definition);
        $this->assertFalse($entry->fresh()->is_featured);

        $this->post(route('admin.dictionary.entries.toggle', $entry))->assertRedirect();
        $this->assertTrue($entry->fresh()->is_featured);

        $this->delete(route('admin.dictionary.entries.destroy', $entry))->assertRedirect();
        $this->assertDatabaseMissing('dictionary_entries', ['id' => $entry->id]);
    }

    public function test_admin_can_import_and_export_dictionary_entries(): void
    {
        $this->actingAs($this->admin);

        $csv = implode("\n", [
            'word,myanmar,definition,category,featured',
            'water,ရေ,Liquid we drink.,nature,yes',
            'fire,မီး,Combustion.,nature,no',
        ]);

        $this->post(route('admin.dictionary.entries.import'), [
            'file' => UploadedFile::fake()->createWithContent('dictionary.csv', $csv),
        ])
            ->assertRedirect(route('admin.dictionary.entries'))
            ->assertSessionHasNoErrors();

        $this->assertSame(2, DictionaryEntry::query()->count());
        $this->assertTrue(DictionaryEntry::query()->where('word', 'water')->sole()->is_featured);

        $this->get(route('admin.dictionary.entries.export'))
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
    }

    public function test_admin_manages_imported_fields_and_removes_illustrations(): void
    {
        $this->actingAs($this->admin);

        Storage::fake('local');

        $entry = $this->entry('hello');
        $path = 'dictionary/images/hello.png';
        Storage::disk('local')->put($path, 'image-bytes');

        $entry->forceFill([
            'source' => 'engmyan',
            'source_ref' => 'en:hello',
            'image_path' => $path,
            'image_mime' => 'image/png',
        ])->save();

        $this->patch(route('admin.dictionary.entries.update', $entry), [
            'word' => 'hello',
            'myanmar' => 'မင်္ဂလာပါ',
            'definition' => 'A greeting.',
            'definition_html' => '<p><b>hello</b> <i>exclamation</i></p>',
            'category' => 'greetings',
            'keywords' => 'hi, hey, howdy',
            'frequency' => 42,
        ])->assertRedirect(route('admin.dictionary.entries'));

        $entry->refresh();
        $this->assertSame(['hi', 'hey', 'howdy'], $entry->keywords);
        $this->assertSame(42, $entry->frequency);
        $this->assertSame('<p><b>hello</b> <i>exclamation</i></p>', $entry->definition_html);

        $this->patch(route('admin.dictionary.entries.update', $entry), [
            'word' => 'hello',
            'myanmar' => 'မင်္ဂလာပါ',
            'definition' => 'A greeting.',
            'category' => 'greetings',
            'remove_image' => 1,
        ])->assertRedirect(route('admin.dictionary.entries'));

        $this->assertNull($entry->fresh()->image_path);
        $this->assertNull($entry->fresh()->image_mime);
        Storage::disk('local')->assertMissing($path);

        $this->get(route('admin.dictionary.entries', ['quality' => 'missing_image']))
            ->assertOk()
            ->assertSee('hello');
    }

    public function test_admin_bulk_features_and_deletes_dictionary_entries(): void
    {
        $this->actingAs($this->admin);

        $first = $this->entry('hello');
        $second = $this->entry('goodbye');
        $third = $this->entry('thanks');

        $this->post(route('admin.dictionary.entries.bulk'), [
            'action' => 'feature',
            'ids' => [$first->id, $second->id],
        ])->assertRedirect();

        $this->assertTrue($first->fresh()->is_featured);
        $this->assertTrue($second->fresh()->is_featured);
        $this->assertFalse($third->fresh()->is_featured);

        $this->post(route('admin.dictionary.entries.bulk'), [
            'action' => 'unfeature',
            'ids' => [$first->id],
        ])->assertRedirect();
        $this->assertFalse($first->fresh()->is_featured);

        $this->post(route('admin.dictionary.entries.bulk'), [
            'action' => 'delete',
            'ids' => [$second->id, $third->id],
        ])->assertRedirect();

        $this->assertDatabaseMissing('dictionary_entries', ['id' => $second->id]);
        $this->assertDatabaseMissing('dictionary_entries', ['id' => $third->id]);
        $this->assertDatabaseHas('dictionary_entries', ['id' => $first->id]);
    }

    public function test_admin_bulk_rejects_unknown_action_and_empty_ids(): void
    {
        $this->actingAs($this->admin);
        $entry = $this->entry();

        $this->post(route('admin.dictionary.entries.bulk'), [
            'action' => 'explode',
            'ids' => [$entry->id],
        ])->assertSessionHasErrors('action');

        $this->post(route('admin.dictionary.entries.bulk'), [
            'action' => 'delete',
            'ids' => [],
        ])->assertSessionHasErrors('ids');

        $this->assertDatabaseHas('dictionary_entries', ['id' => $entry->id]);
    }

    public function test_admin_quality_filter_finds_incomplete_entries(): void
    {
        $this->actingAs($this->admin);

        $complete = $this->entry('hello');
        $complete->fill(['example' => 'Hello there!', 'pronunciation' => 'hə-ˈlō'])->save();
        $this->entry('goodbye');

        $response = $this->get(route('admin.dictionary.entries', ['quality' => 'missing_example']));
        $response->assertOk()->assertSee('goodbye')->assertDontSee('Hello there!');

        $this->get(route('admin.dictionary.entries', ['quality' => 'missing_pronunciation']))
            ->assertOk()
            ->assertSee('goodbye');
    }

    public function test_admin_duplicates_page_groups_matching_entries(): void
    {
        $this->actingAs($this->admin);

        $this->entry('hello');
        DictionaryEntry::query()->create([
            'word' => 'Hello',
            'myanmar' => 'မင်္ဂလာပါ',
            'definition' => 'Another greeting.',
            'category' => 'greetings',
        ]);
        $this->entry('goodbye');

        $this->get(route('admin.dictionary.duplicates'))
            ->assertOk()
            ->assertSee('2 copies')
            ->assertSee('Another greeting.');
    }

    public function test_admin_quiz_page_shows_results(): void
    {
        $this->actingAs($this->admin);

        \App\Modules\Dictionary\Models\DictionaryQuizResult::query()->create([
            'user_id' => $this->admin->id,
            'score' => 5,
            'total' => 5,
            'category' => 'food',
        ]);

        $this->get(route('admin.dictionary.quiz'))
            ->assertOk()
            ->assertSee('Admin')
            ->assertSee('100%');
    }

    public function test_admin_can_save_weather_settings(): void
    {
        $this->actingAs($this->admin)
            ->put(route('admin.weather.settings.update'), [
                'settings' => [
                    'sample_fallback' => 1,
                    'default_city' => 'mandalay',
                    'cache_ttl' => 600,
                    'sample_ttl' => 30,
                    'timeout' => 10,
                    'heavy_rain_mm' => 45,
                    'short_rain_mm' => 20,
                    'strong_wind_kmh' => 35,
                    'heat_c' => 37,
                    'flood_3day_mm' => 90,
                    'cold_c' => 10,
                    'thunderstorm_probability' => 65,
                    'cyclone_kmh' => 120,
                    'storm_watch_kmh' => 60,
                    'hazards_enabled' => 1,
                    'hazard_max_alerts' => 8,
                    'earthquake_enabled' => 1,
                    'earthquake_min_magnitude' => 4.2,
                    'air_quality_enabled' => 1,
                    'river_enabled' => 1,
                    'landslide_enabled' => 0,
                    'bulletins_enabled' => 1,
                ],
            ])
            ->assertRedirect(route('admin.weather.settings'))
            ->assertSessionHasNoErrors();

        $settings = app(SettingsRepository::class);

        $this->assertSame('mandalay', $settings->get('weather.default_city'));
        $this->assertSame(600, $settings->get('weather.cache_ttl'));
        $this->assertEquals(45.0, $settings->get('weather.heavy_rain_mm'));
        $this->assertSame(8, $settings->get('weather.hazard_max_alerts'));
        $this->assertEquals(4.2, $settings->get('weather.earthquake_min_magnitude'));
        $this->assertFalse((bool) $settings->get('weather.landslide_enabled'));

        // The stored switch has to reach the runtime config the services read.
        app(SettingsConfigurator::class)->apply();

        $this->assertSame(8, (int) config('weather.hazards.max_alerts'));
        $this->assertEquals(4.2, (float) config('weather.hazards.earthquake.min_magnitude'));
        $this->assertFalse((bool) config('weather.hazards.landslide.enabled'));
        $this->assertTrue((bool) config('weather.hazards.bulletins.enabled'));

        $this->get(route('admin.weather.settings'))
            ->assertOk()
            ->assertSee('Natural disasters &amp; alerts', false);
    }

    public function test_weather_threshold_settings_are_validated(): void
    {
        $this->actingAs($this->admin)
            ->put(route('admin.weather.settings.update'), [
                'settings' => [
                    'sample_fallback' => 1,
                    'default_city' => 'atlantis',
                    'cache_ttl' => 5,
                    'sample_ttl' => 1,
                    'timeout' => 99,
                    'heavy_rain_mm' => -4,
                    'short_rain_mm' => 20,
                    'strong_wind_kmh' => 35,
                    'heat_c' => 37,
                    'flood_3day_mm' => 90,
                ],
            ])
            ->assertSessionHasErrors([
                'settings.default_city',
                'settings.cache_ttl',
                'settings.sample_ttl',
                'settings.timeout',
                'settings.heavy_rain_mm',
            ]);
    }
}
