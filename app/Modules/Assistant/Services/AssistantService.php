<?php

namespace App\Modules\Assistant\Services;

use App\Modules\Assistant\Models\AssistantThread;
use App\Modules\Assistant\Models\AssistantTurn;
use App\Modules\Assistant\Support\GuideLink;
use App\Modules\Assistant\Support\GuideSearch;
use App\Modules\Assistant\Support\HelpCatalog;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteAvailability;
use App\Modules\Suite\Support\SuiteContext;

/**
 * The guide's one way in: a question goes, an answer comes.
 *
 * The order is fixed and is the whole product rule. A question that has a number
 * behind it is answered from that number; otherwise the built-in catalogue is
 * ranked for word overlap; otherwise the bot lists what it can answer at all.
 * Nothing is composed from anything outside this repository — no model, no
 * network, no key — so an answer is either a fact the platform is already
 * showing or the guide's own words about a screen that exists.
 *
 * Every destination an answer carries then goes through `GuideLink`, which is
 * what lets one service serve a browser desk and a mobile client with the same
 * honesty: a door the asking seat cannot open is returned as the platform's own
 * reason, never as a link.
 */
class AssistantService
{
    public function __construct(
        private readonly GuideLink $links,
        private readonly LiveAnswers $live,
        private readonly SuiteAvailability $availability,
    ) {}

    /**
     * Answer, and keep the exchange when a thread was offered.
     *
     * @return array<string, mixed>
     */
    public function ask(SuiteContext $context, string $question, ?AssistantThread $thread = null, ?string $currentApp = null): array
    {
        $question = trim($question);
        $answer = $this->respond($context, $question, $currentApp);

        if ($thread !== null && $question !== '') {
            $this->remember($context, $thread, $question, $answer);
        }

        return $answer;
    }

    /**
     * Answer without remembering.
     *
     * @return array<string, mixed>
     */
    public function respond(SuiteContext $context, string $question, ?string $currentApp = null): array
    {
        $answer = $this->live->answer($context, $question)
            ?? $this->catalogue($context, $question, $currentApp)
            ?? $this->capabilities($context);

        return $this->withLinks($context, $answer);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function catalogue(SuiteContext $context, string $question, ?string $currentApp): ?array
    {
        $entries = HelpCatalog::all();
        $usable = $this->usableApps($context);
        $ranked = GuideSearch::rank(
            $question,
            $entries,
            $currentApp,
            fn (string $key): int => $this->opens($entries[$key] ?? [], $usable) ? 2 : 0,
        );

        $top = $ranked[0] ?? null;

        if ($top === null) {
            return null;
        }

        $entry = $entries[$top['key']];

        $answer = [
            'kind' => (string) $entry['kind'],
            'key' => $top['key'],
            'title' => (string) $entry['title'],
            'summary' => null,
            'metrics' => [],
            'steps' => array_values((array) ($entry['steps'] ?? [])),
            'predicate' => null,
            'destinations' => array_values((array) ($entry['destinations'] ?? [])),
            'source' => sprintf('HelpCatalog::%s[%s]', $entry['kind'] === 'definition' ? 'DEFINITIONS' : 'TASKS', $top['key']),
            'read_from' => 'catalogue',
            'blocked' => null,
            'also' => collect($ranked)
                ->reject(static fn (array $row): bool => $row['key'] === $top['key'])
                ->take(3)
                ->map(static fn (array $row): array => ['key' => $row['key'], 'title' => (string) $entries[$row['key']]['title']])
                ->values()
                ->all(),
        ];

        // A definition entry is the rule behind a figure, so it is answered with
        // the figure — read live, which is what keeps help and the screen the same
        // number rather than two texts that once agreed.
        foreach ((array) ($entry['facts'] ?? []) as $fact) {
            $live = $this->live->fact($context, (string) $fact);

            if ($live === null) {
                continue;
            }

            $answer['summary'] = $live['summary'];
            $answer['metrics'] = $live['metrics'];
            $answer['predicate'] = $live['predicate'];
            $answer['source'] = $live['source'];
            $answer['blocked'] = $live['blocked'];

            break;
        }

        return $answer;
    }

    /**
     * What the guide was built to answer, which is also the honest reply to a
     * question it has no entry for.
     *
     * @return array<string, mixed>
     */
    private function capabilities(SuiteContext $context): array
    {
        $usable = $this->usableApps($context);
        $groups = [];

        foreach (HelpCatalog::grouped() as $group => $titles) {
            $groups[] = [
                'group' => (string) $group,
                'items' => array_slice($titles, 0, 8),
            ];
        }

        return [
            'kind' => AssistantTurn::KIND_CAPABILITIES,
            'key' => 'capabilities',
            'title' => 'The guide only answers from this build',
            'summary' => sprintf(
                'It has %d subjects written into it, and it reads live figures from the %d app(s) your seat can open. It has no outside knowledge and will not guess: if your question is not one of these, the wording below is what it does know.',
                count(HelpCatalog::all()),
                count($usable),
            ),
            'metrics' => [],
            'steps' => [],
            'predicate' => null,
            'destinations' => [
                ['route' => 'suite.home', 'label' => 'Back to the dashboard'],
            ],
            'source' => 'HelpCatalog::all()',
            'read_from' => 'catalogue',
            'blocked' => null,
            'capabilities' => $groups,
            'suggestions' => HelpCatalog::suggestions(),
        ];
    }

    /**
     * Resolve the doors once, at the moment the answer is shown.
     *
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    public function withLinks(SuiteContext $context, array $answer): array
    {
        $links = [];

        foreach ((array) ($answer['destinations'] ?? []) as $destination) {
            if (! is_array($destination)) {
                continue;
            }

            $resolved = $this->links->resolve($context, $destination);
            // A destination the catalogue points at that has no page at all is a
            // build fault; keeping it would only print an empty line.
            if ($resolved['state'] === GuideLink::STATE_MISSING) {
                continue;
            }

            $links[] = $resolved;
        }

        $answer['links'] = $links;

        return $answer;
    }

    /**
     * A thread, created on the first question rather than on every page load.
     */
    public function thread(SuiteContext $context, ?int $id = null): ?AssistantThread
    {
        $member = $context->member();

        if ($member === null) {
            return null;
        }

        return AssistantThread::query()
            ->where('member_id', $member->id)
            ->when($id === null,
                fn ($query) => $query->latest('updated_at'),
                fn ($query) => $query->whereKey($id))
            ->first();
    }

    /**
     * @return list<AssistantThread>
     */
    public function threads(SuiteContext $context, int $limit = 12): array
    {
        $member = $context->member();

        if ($member === null) {
            return [];
        }

        return AssistantThread::query()
            ->where('member_id', $member->id)
            ->withCount('turns')
            ->latest('updated_at')
            ->limit($limit)
            ->get()
            ->all();
    }

    public function start(SuiteContext $context): AssistantThread
    {
        return AssistantThread::query()->create([
            'member_id' => $context->member()?->id,
            'title' => null,
        ]);
    }

    /**
     * The thread a question belongs to: the one asked for while this seat still
     * holds it, a new one otherwise. A thread id that is not this seat's is
     * ignored rather than refused, because a client holding a stale id asked a
     * question, not a question about somebody else's transcript.
     */
    public function continued(SuiteContext $context, ?int $threadId): AssistantThread
    {
        return $this->thread($context, $threadId) ?? $this->start($context);
    }

    /**
     * A saved conversation, with its doors decided again.
     *
     * @return list<array<string, mixed>>
     */
    public function transcript(SuiteContext $context, AssistantThread $thread): array
    {
        return $thread->turns()
            ->get()
            ->map(fn (AssistantTurn $turn): array => [
                'id' => (int) $turn->id,
                'asked_at' => $turn->created_at?->toIso8601String(),
                'question' => $turn->question,
                'answer' => $this->withLinks($context, (array) $turn->payload + [
                    'kind' => $turn->kind,
                    'key' => $turn->entry_key,
                ]),
            ])
            ->values()
            ->all();
    }

    public function forget(SuiteContext $context, AssistantThread $thread): void
    {
        $thread->delete();
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    private function remember(SuiteContext $context, AssistantThread $thread, string $question, array $answer): void
    {
        unset($answer['links']);

        $thread->turns()->create([
            'member_id' => $context->member()?->id,
            'question' => mb_substr($question, 0, 500),
            'kind' => (string) $answer['kind'],
            'entry_key' => (string) $answer['key'],
            'payload' => $answer,
        ]);

        if ($thread->title === null) {
            $thread->forceFill(['title' => AssistantThread::titleFor($question)])->save();
        } else {
            $thread->touch();
        }
    }

    /**
     * The apps this seat could actually open right now.
     *
     * @return list<string>
     */
    private function usableApps(SuiteContext $context): array
    {
        $member = $context->member();

        if ($member === null) {
            return [];
        }

        $states = $this->availability->forWorkspace($context->workspace());
        $usable = [];

        foreach (array_keys($states) as $app) {
            if ($states[$app]['open'] && SuiteAccess::allows($member, (string) $app, SuiteAccess::ACTION_READ)) {
                $usable[] = (string) $app;
            }
        }

        return $usable;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  list<string>  $usable
     */
    private function opens(array $entry, array $usable): bool
    {
        foreach ((array) ($entry['destinations'] ?? []) as $destination) {
            if (is_array($destination) && in_array((string) ($destination['app'] ?? ''), $usable, true)) {
                return true;
            }
        }

        return false;
    }
}
