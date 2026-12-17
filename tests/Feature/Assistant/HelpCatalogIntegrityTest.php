<?php

namespace Tests\Feature\Assistant;

use App\Modules\Assistant\Services\LiveAnswers;
use App\Modules\Assistant\Support\GuideSearch;
use App\Modules\Assistant\Support\HelpCatalog;
use App\Modules\Authorization\Support\PermissionCatalog;
use App\Modules\Shared\Support\SearchText;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuitePages;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The guide is only honest if what it points at still exists.
 *
 * Every destination in the catalogue is checked against the same registries the
 * shell builds its own links from — `SuiteApps`, `SuitePages`, `PermissionCatalog`
 * and the route table — so an entry that outlives the screen it describes fails
 * the build rather than sending a member to a 404.
 */
class HelpCatalogIntegrityTest extends TestCase
{
    public function test_every_entry_leads_to_a_screen_that_actually_exists(): void
    {
        foreach (HelpCatalog::all() as $key => $entry) {
            $destinations = (array) ($entry['destinations'] ?? []);

            $this->assertNotSame([], $destinations, $key.' has nothing to open.');

            foreach ($destinations as $destination) {
                if (isset($destination['route'])) {
                    $this->assertTrue(Route::has((string) $destination['route']), $key.' points at an unknown route.');
                    $this->assertNotEmpty($destination['label'] ?? null, $key.' names no button for its route.');

                    continue;
                }

                $this->assertTrue(SuiteApps::has((string) ($destination['app'] ?? '')), $key.' names an app that is not in the suite.');
                $this->assertTrue(
                    SuitePages::has((string) $destination['app'], (string) ($destination['page'] ?? '')),
                    $key.' points at '.$destination['app'].'/'.($destination['page'] ?? '').', which has no page.',
                );

                if (isset($destination['permission'])) {
                    $this->assertContains(
                        $destination['permission'],
                        PermissionCatalog::keysFor((string) $destination['app']),
                        $key.' asks for a permission the catalogue never heard of.',
                    );
                }
            }
        }
    }

    public function test_an_answer_is_short_enough_to_read_on_a_phone(): void
    {
        foreach (HelpCatalog::all() as $key => $entry) {
            $this->assertLessThanOrEqual(60, mb_strlen((string) $entry['title']), $key.' has a title nobody will read.');

            foreach ((array) ($entry['steps'] ?? []) as $step) {
                $this->assertLessThanOrEqual(200, mb_strlen($step), $key.' has a step the length of a paragraph.');
                $this->assertLessThanOrEqual(
                    2,
                    preg_match_all('/[.!?][\s\x{3000}]/u', $step),
                    $key.' has a step of more than two sentences.',
                );
            }

            $this->assertSame(
                strip_tags((string) $entry['title']),
                $entry['title'],
                $key.' carries markup; the view escapes what it renders.',
            );
        }
    }

    public function test_a_definition_quotes_a_figure_the_platform_recomputes(): void
    {
        foreach (HelpCatalog::DEFINITIONS as $key => $entry) {
            $facts = (array) ($entry['facts'] ?? []);

            $this->assertNotSame([], $facts, $key.' explains a rule without naming a live figure.');

            foreach ($facts as $fact) {
                // The figure has to be wired back to the words about it, or the
                // answer explains one rule and shows another's number.
                $this->assertSame(
                    $key,
                    HelpCatalog::factEntry((string) $fact)['key'] ?? null,
                    $key.' quotes '.$fact.', which is not read from here.',
                );
            }
        }
    }

    public function test_every_suggestion_is_something_this_build_can_answer(): void
    {
        $suggestions = HelpCatalog::suggestions();

        $this->assertLessThanOrEqual(5, count($suggestions), 'The empty desk is offering a menu, not a prompt.');

        foreach ($suggestions as $suggestion) {
            $answered = LiveAnswers::intent($suggestion) !== null
                || GuideSearch::rank($suggestion, HelpCatalog::all()) !== [];

            $this->assertTrue($answered, 'The desk offers “'.$suggestion.'”, which nothing answers.');
        }
    }

    public function test_a_question_about_anything_outside_this_build_matches_nothing(): void
    {
        foreach (['what is the weather in Manila', 'translate this poem', 'zzzz qqqq'] as $question) {
            $this->assertSame([], GuideSearch::rank($question, HelpCatalog::all()), $question.' was matched to an entry.');
        }
    }

    public function test_a_word_only_question_needs_backing_before_it_is_treated_as_a_match(): void
    {
        // One shared word ("change", "help") names a topic, not a question: answering
        // it with an arbitrary page is worse than admitting the guide has no entry.
        foreach (['i want to change my password', 'how do I start?', 'help'] as $question) {
            $this->assertSame([], GuideSearch::rank($question, HelpCatalog::all()), $question.' matched on a single word.');
        }
    }

    public function test_a_live_question_about_the_guide_is_answered_by_the_suites_own_data(): void
    {
        foreach (LiveAnswers::INTENTS as $intent => $row) {
            // Every group contributes the words that make the intent what it is.
            $question = implode(' ', array_map(static fn (array $group): string => $group[0], $row['when']));

            $this->assertSame(
                $intent,
                LiveAnswers::intent($question),
                '“'.$question.'” should read as '.$intent.', so its phrase list and its reader have drifted.',
            );
        }
    }

    public function test_a_question_asked_as_a_how_to_is_left_for_the_catalogue(): void
    {
        $entries = HelpCatalog::all();

        // A number is only worth reading when no steps were asked for: every one of
        // these names a figure, and every one of them asks how.
        foreach ([
            'how do I see who is on leave today',
            'how do I check how many leave days are left',
            'how do I read the attendance count',
            'steps to post a journal entry by hand',
            'where do I add a customer',
        ] as $question) {
            $this->assertNull(LiveAnswers::intent($question), $question.' was answered with a figure.');
            $this->assertNotSame([], GuideSearch::rank($question, $entries), $question.' matched no entry.');
        }
    }

    public function test_the_same_words_in_either_script_reach_the_same_entry(): void
    {
        $unicode = 'ခွင့်တင်နည်း';
        $zawgyi = null;

        foreach (SearchText::variants($unicode) as $variant) {
            if ($variant !== $unicode) {
                $zawgyi = $variant;

                break;
            }
        }

        $this->assertNotNull($zawgyi, 'SearchText gave no second encoding for a Myanmar question.');

        foreach ([$unicode, $zawgyi] as $question) {
            $ranked = GuideSearch::rank($question, HelpCatalog::all());

            $this->assertNotSame([], $ranked, $question.' matched nothing.');
            $this->assertSame('request-leave', $ranked[0]['key']);
        }
    }

    public function test_no_entry_shadows_another_under_the_same_key(): void
    {
        $all = HelpCatalog::all();

        $this->assertCount(count(HelpCatalog::TASKS) + count(HelpCatalog::DEFINITIONS), $all);

        foreach ($all as $key => $entry) {
            $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', (string) $key);
            $this->assertSame($entry['title'], HelpCatalog::get((string) $key)['title'] ?? null);
        }
    }
}
