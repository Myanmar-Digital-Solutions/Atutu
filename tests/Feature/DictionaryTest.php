<?php

namespace Tests\Feature;

use App\Modules\Users\Models\User;
use Database\Seeders\DictionarySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DictionaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DictionarySeeder::class);
        Sanctum::actingAs(User::factory()->create());
    }

    public function test_meta_returns_categories_word_of_day_and_totals(): void
    {
        $response = $this->getJson('/api/dictionary/meta')->assertOk();

        $this->assertCount(11, $response->json('categories'));
        $this->assertSame(120, $response->json('stats.entries'));
        $this->assertSame(120, $response->json('stats.curated'));
        $this->assertNotEmpty($response->json('word_of_day.word'));
        $this->assertNotEmpty($response->json('featured'));
        $this->assertSame(0, $response->json('stats.illustrated'));
    }

    public function test_meta_exposes_alphabet_letters_for_both_scripts(): void
    {
        $response = $this->getJson('/api/dictionary/meta')->assertOk();

        $latin = collect($response->json('alphabet.en'));
        $myanmar = collect($response->json('alphabet.my'));

        $this->assertTrue($latin->contains(fn (array $item) => $item['letter'] === 'H' && $item['count'] > 0));
        $this->assertTrue($myanmar->contains(fn (array $item) => $item['letter'] === 'က' && $item['count'] > 0));
    }

    public function test_it_browses_by_myanmar_letter(): void
    {
        $response = $this->getJson('/api/dictionary?letter='.rawurlencode('က'))
            ->assertOk()
            ->assertJsonPath('direction', 'my')
            ->assertJsonPath('letter', 'က');

        $this->assertGreaterThan(0, $response->json('meta.total'));

        foreach ($response->json('data') as $entry) {
            $this->assertStringStartsWith('က', $entry['myanmar']);
        }
    }

    public function test_it_searches_english_words(): void
    {
        $response = $this->getJson('/api/dictionary?q=hello')->assertOk();

        $this->assertSame('hello', $response->json('data.0.word'));
        $this->assertSame('မင်္ဂလာပါ', $response->json('data.0.myanmar'));
    }

    public function test_it_searches_myanmar_words(): void
    {
        $this->getJson('/api/dictionary?q='.rawurlencode('ကျေးဇူးတင်ပါတယ်'))
            ->assertOk()
            ->assertJsonPath('direction', 'my')
            ->assertJsonPath('data.0.word', 'thank you');
    }

    public function test_it_forces_english_direction(): void
    {
        $this->getJson('/api/dictionary?q=water&direction=en')
            ->assertOk()
            ->assertJsonPath('direction', 'en')
            ->assertJsonPath('data.0.word', 'water');
    }

    public function test_suggest_returns_typeahead_matches_with_direction(): void
    {
        $this->getJson('/api/dictionary/suggest?q=wat')
            ->assertOk()
            ->assertJsonPath('direction', 'en')
            ->assertJsonPath('data.0.word', 'water');

        $this->getJson('/api/dictionary/suggest?q='.rawurlencode('ကျေးဇူးတင်ပါတယ်'))
            ->assertOk()
            ->assertJsonPath('direction', 'my')
            ->assertJsonPath('data.0.word', 'thank you');
    }

    public function test_suggest_requires_a_query(): void
    {
        $this->getJson('/api/dictionary/suggest')->assertStatus(422);
    }

    public function test_it_filters_by_category(): void
    {
        $response = $this->getJson('/api/dictionary?category=numbers&limit=5')->assertOk();

        $this->assertCount(5, $response->json('data'));
        foreach ($response->json('data') as $entry) {
            $this->assertSame('numbers', $entry['category']);
        }
    }

    public function test_it_filters_by_letter_with_paging_meta(): void
    {
        $response = $this->getJson('/api/dictionary?letter=t&limit=5')->assertOk();

        $this->assertSame('T', $response->json('letter'));
        $this->assertGreaterThan(0, $response->json('meta.total'));
        $this->assertLessThanOrEqual(5, $response->json('meta.returned'));
        foreach ($response->json('data') as $entry) {
            $this->assertSame('t', strtolower(substr($entry['word'], 0, 1)));
        }
    }

    public function test_paged_results_do_not_repeat_entries(): void
    {
        $first = $this->getJson('/api/dictionary?limit=10&page=1')->assertOk();
        $second = $this->getJson('/api/dictionary?limit=10&page=2')->assertOk();

        $this->assertTrue($first->json('meta.has_more'));
        $this->assertSame(2, $second->json('meta.page'));
        $this->assertEmpty(array_intersect(
            array_column($first->json('data'), 'id'),
            array_column($second->json('data'), 'id'),
        ));
    }

    public function test_invalid_letter_is_rejected(): void
    {
        $this->getJson('/api/dictionary?letter=hello')->assertStatus(422);
    }

    public function test_favorite_toggle_and_saved_words(): void
    {
        $id = $this->getJson('/api/dictionary?q=hello')->json('data.0.id');

        $this->postJson("/api/dictionary/{$id}/favorite")
            ->assertOk()
            ->assertJsonPath('favorited', true)
            ->assertJsonPath('entry.is_favorite', true);

        $saved = $this->getJson('/api/dictionary/favorites')->assertOk();
        $this->assertSame(1, $saved->json('count'));
        $this->assertSame($id, $saved->json('data.0.id'));

        $this->postJson("/api/dictionary/{$id}/favorite")
            ->assertOk()
            ->assertJsonPath('favorited', false);

        $this->assertSame(0, $this->getJson('/api/dictionary/favorites')->json('count'));
    }

    public function test_quiz_builds_questions_with_four_options(): void
    {
        $response = $this->getJson('/api/dictionary/quiz?limit=3')->assertOk();

        $questions = $response->json('questions');
        $this->assertCount(3, $questions);

        foreach ($questions as $question) {
            $this->assertCount(4, $question['options']);
            $this->assertSame('en', $question['prompt_language']);
            $this->assertSame($question['word'], $question['prompt']);
            $ids = array_column($question['options'], 'id');
            $this->assertContains($question['answer_id'], $ids);

            $labels = array_map('mb_strtolower', array_column($question['options'], 'label'));
            $this->assertCount(4, array_unique($labels));
        }
    }

    public function test_quiz_supports_myanmar_to_english_direction(): void
    {
        $response = $this->getJson('/api/dictionary/quiz?limit=3&direction=my')
            ->assertOk()
            ->assertJsonPath('direction', 'my');

        $questions = $response->json('questions');
        $this->assertCount(3, $questions);

        foreach ($questions as $question) {
            $this->assertSame('my', $question['prompt_language']);
            $this->assertSame($question['myanmar'], $question['prompt']);

            $labels = array_column($question['options'], 'label');
            $this->assertCount(4, $labels);
            $this->assertCount(4, array_unique(array_map('mb_strtolower', $labels)));
            $this->assertContains($question['word'], $labels);
        }
    }

    public function test_unknown_category_is_rejected(): void
    {
        $this->getJson('/api/dictionary?category=unknown')->assertStatus(422);
    }

    public function test_search_also_matches_definitions(): void
    {
        \App\Modules\Dictionary\Models\DictionaryEntry::query()->create([
            'word' => 'kettle',
            'myanmar' => 'ရေနွေးအိုး',
            'definition' => 'A container used for boiling water',
            'category' => 'everyday',
        ]);

        $this->getJson('/api/dictionary?q=boiling')
            ->assertOk()
            ->assertJsonPath('data.0.word', 'kettle');
    }

    public function test_search_ranks_exact_and_prefix_matches_first(): void
    {
        $model = \App\Modules\Dictionary\Models\DictionaryEntry::class;
        $model::query()->create([
            'word' => 'sparkling water',
            'myanmar' => 'ဆိုဒါရေ',
            'definition' => 'Carbonated drinking water',
            'category' => 'food',
        ]);
        $model::query()->create([
            'word' => 'watermelon',
            'myanmar' => 'ဖရဲသီး',
            'definition' => 'A large juicy fruit',
            'category' => 'food',
        ]);

        $response = $this->getJson('/api/dictionary?q=water')->assertOk();

        $this->assertSame('water', $response->json('data.0.word'));
        $this->assertSame('watermelon', $response->json('data.1.word'));
        $this->assertContains('sparkling water', array_column($response->json('data'), 'word'));
    }

    public function test_show_returns_related_words_from_synonyms_and_category(): void
    {
        $model = \App\Modules\Dictionary\Models\DictionaryEntry::class;
        $model::query()->create([
            'word' => 'aqua',
            'myanmar' => 'ရေ',
            'definition' => 'Water',
            'category' => 'nature',
        ]);
        $entry = $model::query()->create([
            'word' => 'water',
            'myanmar' => 'ရေ',
            'definition' => 'Clear liquid for drinking',
            'category' => 'nature',
            'synonyms' => ['aqua'],
        ]);

        $response = $this->getJson("/api/dictionary/{$entry->id}")->assertOk();

        $related = array_column($response->json('related'), 'word');
        $this->assertContains('aqua', $related);
        $this->assertNotContains('water', $related);
        $this->assertLessThanOrEqual(6, count($related));
        $this->assertNotEmpty($related);
    }

    public function test_show_returns_previous_and_next_entries(): void
    {
        \App\Modules\Dictionary\Models\DictionaryEntry::query()->delete();

        $model = \App\Modules\Dictionary\Models\DictionaryEntry::class;
        $first = $model::query()->create(['word' => 'alpha', 'myanmar' => 'အာလ်ဖာ', 'definition' => 'First.', 'category' => 'general']);
        $middle = $model::query()->create(['word' => 'beta', 'myanmar' => 'ဘီတာ', 'definition' => 'Second.', 'category' => 'general']);
        $last = $model::query()->create(['word' => 'gamma', 'myanmar' => 'ဂါမာ', 'definition' => 'Third.', 'category' => 'general']);

        $response = $this->getJson("/api/dictionary/{$middle->id}")->assertOk();

        $this->assertSame($first->id, $response->json('neighbors.previous.id'));
        $this->assertSame('alpha', $response->json('neighbors.previous.word'));
        $this->assertSame($last->id, $response->json('neighbors.next.id'));
        $this->assertSame('gamma', $response->json('neighbors.next.word'));

        $edges = $this->getJson("/api/dictionary/{$first->id}")->assertOk();
        $this->assertNull($edges->json('neighbors.previous'));
        $this->assertSame('beta', $edges->json('neighbors.next.word'));
    }

    public function test_missing_entry_returns_404(): void
    {
        $this->getJson('/api/dictionary/999999')->assertNotFound();
    }

    public function test_show_returns_full_definition_html_and_source_metadata(): void
    {
        $entry = \App\Modules\Dictionary\Models\DictionaryEntry::query()->create([
            'word' => 'tidal',
            'myanmar' => 'ဒီရေ',
            'definition' => 'Relating to tides',
            'definition_html' => '<p><b>tidal</b> <i>adj</i></p><p>ဒီရေနှင့် ဆိုင်သော။</p>',
            'myanmar_search' => 'ဒီရေနှင့် ဆိုင်သော။',
            'keywords' => ['tide', 'sea'],
            'category' => 'general',
            'source' => 'engmyan',
            'source_ref' => 'en:tidal',
        ]);

        $response = $this->getJson("/api/dictionary/{$entry->id}")->assertOk();

        $this->assertSame($entry->definition_html, $response->json('entry.definition_html'));
        $this->assertSame(['tide', 'sea'], $response->json('entry.keywords'));
        $this->assertSame('EngMyanDictionary', $response->json('entry.source_label'));
        $this->assertNull($response->json('entry.image_url'));
        $this->assertArrayHasKey('myanmar_search', $response->json('entry'));
    }

    public function test_zawgyi_text_is_transliterated_to_unicode(): void
    {
        $this->assertSame(
            'နှာခေါင်း',
            \App\Modules\Dictionary\Support\ZawgyiConverter::toUnicode('ႏွာေခါင္း'),
        );
    }

    public function test_import_command_stores_engmyan_entries_and_illustrations(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');

        $path = tempnam(sys_get_temp_dir(), 'engmyan');
        $pdo = new \PDO('sqlite:'.$path);
        $pdo->exec('CREATE TABLE dictionary (_id INTEGER PRIMARY KEY, word TEXT, stripword TEXT, title TEXT, definition TEXT, keywords TEXT, synonym TEXT, picture TEXT)');
        $insert = $pdo->prepare('INSERT INTO dictionary (_id, word, stripword, title, definition, keywords, synonym, picture) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $insert->execute([
            1,
            'zebra',
            'zebra',
            'zebra /ˈziːbrə/ noun',
            '<p><b>zebra</b> <i>noun</i></p><p>ဇီဘရား။</p>',
            'stripes,africa',
            'zebra fish',
            'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
        ]);
        $insert->execute([2, 'zebra crossing', 'zebra crossing', 'zebra crossing noun', '<p>ဇီဘရား လမ်းကူး။</p>', '', '', '']);
        $pdo = null;

        try {
            $this->artisan('dictionary:import', [
                '--source' => 'engmyan',
                '--engmyan' => $path,
            ])->assertSuccessful();
        } finally {
            @unlink($path);
        }

        $entry = \App\Modules\Dictionary\Models\DictionaryEntry::query()->where('word', 'zebra')->firstOrFail();

        $this->assertSame('engmyan', $entry->source);
        $this->assertFalse($entry->is_curated);
        $this->assertNotNull($entry->image_path);
        $this->assertSame('image/png', $entry->image_mime);
        $this->assertStringContainsString('ဇီဘရား', $entry->myanmar);
        $this->assertSame('general', $entry->category);
        \Illuminate\Support\Facades\Storage::disk('local')->assertExists($entry->image_path);

        $this->assertDatabaseHas('dictionary_entries', [
            'word' => 'hello',
            'source' => 'atutu',
            'is_curated' => true,
        ]);
    }

    public function test_quiz_result_is_stored_and_reflected_in_meta_and_history(): void
    {
        $this->postJson('/api/dictionary/quiz/results', [
            'score' => 4,
            'total' => 5,
            'category' => 'food',
        ])
            ->assertCreated()
            ->assertJsonPath('result.score', 4)
            ->assertJsonPath('quiz.played', 1)
            ->assertJsonPath('quiz.best.score', 4)
            ->assertJsonPath('quiz.streak', 1);

        $this->assertDatabaseHas('dictionary_quiz_results', ['score' => 4, 'total' => 5, 'category' => 'food']);

        $this->getJson('/api/dictionary/meta')
            ->assertOk()
            ->assertJsonPath('quiz.played', 1)
            ->assertJsonPath('quiz.best.total', 5);

        $history = $this->getJson('/api/dictionary/quiz/history')->assertOk();
        $this->assertCount(1, $history->json('data'));
        $this->assertSame('Food & drinks', $history->json('data.0.category_label'));
    }

    public function test_quiz_best_keeps_the_highest_score(): void
    {
        $this->postJson('/api/dictionary/quiz/results', ['score' => 5, 'total' => 5])->assertCreated();
        $this->postJson('/api/dictionary/quiz/results', ['score' => 2, 'total' => 5])->assertCreated();

        $this->getJson('/api/dictionary/meta')
            ->assertOk()
            ->assertJsonPath('quiz.played', 2)
            ->assertJsonPath('quiz.best.score', 5);
    }

    public function test_quiz_result_rejects_score_above_total(): void
    {
        $this->postJson('/api/dictionary/quiz/results', [
            'score' => 6,
            'total' => 5,
        ])->assertStatus(422);

        $this->assertDatabaseCount('dictionary_quiz_results', 0);
    }

    public function test_quiz_result_rejects_unknown_category(): void
    {
        $this->postJson('/api/dictionary/quiz/results', [
            'score' => 1,
            'total' => 5,
            'category' => 'unknown',
        ])->assertStatus(422);
    }
}
