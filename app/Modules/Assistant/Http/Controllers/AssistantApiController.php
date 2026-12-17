<?php

namespace App\Modules\Assistant\Http\Controllers;

use App\Modules\Assistant\Models\AssistantThread;
use App\Modules\Assistant\Services\AssistantService;
use App\Modules\Assistant\Support\HelpCatalog;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The built-in guide for a client that renders its own screens.
 *
 * Same service as the browser desk, same answers, same doors: this controller
 * decides nothing of its own, so a phone and a laptop cannot be told two
 * different things about one workspace. Every figure in a reply is read live and
 * every link is refused here if the asking seat may not open it.
 *
 * The routes sit on the plain workspace gate rather than an app gate. Help is the
 * one surface a workspace needs while it is still deciding what to buy, so no
 * entitlement may stand between a person and "how do I subscribe?".
 */
class AssistantApiController extends Controller
{
    public function __construct(
        private readonly AssistantService $guide,
    ) {}

    /**
     * What the guide can be asked, and what this seat has recently asked it.
     *
     * The catalogue is code, not tenant data, so it is the same list for every
     * workspace; only the threads belong to the seat reading them. `?thread=`
     * hands back that conversation with its links decided again for *this* read,
     * because a door granted since the question was asked is a door that should
     * open now.
     */
    public function topics(Request $request, SuiteContext $context): JsonResponse
    {
        $thread = $this->guide->thread($context, $request->integer('thread') ?: null);

        return response()->json([
            'suggestions' => HelpCatalog::suggestions(),
            'topics' => $this->catalogue(),
            'threads' => $thread === null
                ? array_map(fn (AssistantThread $row): array => [
                    'id' => (int) $row->id,
                    'title' => (string) $row->title,
                    'turns' => (int) ($row->turns_count ?? 0),
                    'asked_at' => $row->updated_at?->toIso8601String(),
                ], $this->guide->threads($context))
                : [],
            'thread' => $thread === null ? null : [
                'id' => (int) $thread->id,
                'title' => (string) $thread->title,
                'turns' => $this->guide->transcript($context, $thread),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * One question, kept on the seat's thread and answered as the desk answers it.
     *
     * Omitting `thread` starts a new conversation, which is how a client offers
     * "start over" without deleting the transcript a person may still be reading.
     */
    public function ask(Request $request, SuiteContext $context): JsonResponse
    {
        $data = $request->validate([
            'question' => ['required', 'string', 'max:300'],
            'thread' => ['nullable', 'integer'],
            'app' => ['nullable', 'string', 'max:40'],
        ]);

        $question = trim((string) $data['question']);
        $thread = $this->guide->continued($context, isset($data['thread']) ? (int) $data['thread'] : null);

        return response()->json([
            'thread' => ['id' => (int) $thread->id, 'title' => $thread->title],
            'turn' => [
                'question' => $question,
                'answer' => $this->guide->ask($context, $question, $thread, $data['app'] ?? null),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * The catalogue as a list a client can scroll: the groups carry their own keys
     * so a tap can ask for one entry by name without parsing a map.
     *
     * @return list<array{group: string, items: list<array{key: string, title: string}>}>
     */
    private function catalogue(): array
    {
        $out = [];

        foreach (HelpCatalog::grouped() as $group => $items) {
            $out[] = ['group' => (string) $group, 'items' => array_values($items)];
        }

        return $out;
    }
}
