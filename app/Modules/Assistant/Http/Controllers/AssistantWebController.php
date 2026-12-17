<?php

namespace App\Modules\Assistant\Http\Controllers;

use App\Modules\Assistant\Services\AssistantService;
use App\Modules\Assistant\Support\HelpCatalog;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * The built-in guide as a desk in the browser.
 *
 * It is deliberately not an app in the suite catalogue. Help is the one surface a
 * workspace has to reach while it is still deciding what to pay for, so the route
 * sits inside the suite session — tenant and seat resolved, signed in — and
 * outside every per-app entitlement gate. Adding `assistant` to `SuiteApps` would
 * have put a paywall between a person and the answer to "how do I subscribe?".
 *
 * The controller decides nothing. `AssistantService` answers, and the same service
 * answers the mobile client, so a desk and a phone cannot describe the platform
 * differently.
 */
class AssistantWebController extends Controller
{
    public function __construct(
        private readonly AssistantService $guide,
    ) {}

    public function show(Request $request, SuiteContext $context): View
    {
        $thread = $this->guide->thread($context, $request->integer('t') ?: null);

        return view('suite.helper.index', [
            'thread' => $thread,
            'turns' => $thread === null ? [] : $this->guide->transcript($context, $thread),
            'threads' => $thread === null ? $this->guide->threads($context) : [],
            'suggestions' => HelpCatalog::suggestions(),
            'subjects' => HelpCatalog::grouped(),
        ]);
    }

    /**
     * One question. The browser desk posts here without JavaScript, its enhanced
     * form asks for just the new row, and a client with its own rendering takes JSON.
     */
    public function ask(Request $request, SuiteContext $context): JsonResponse|RedirectResponse|Response
    {
        $data = $request->validate([
            'question' => ['required', 'string', 'max:300'],
            'thread' => ['nullable', 'integer'],
            'app' => ['nullable', 'string', 'max:40'],
        ]);

        $question = trim((string) $data['question']);
        $thread = $this->guide->continued($context, isset($data['thread']) ? (int) $data['thread'] : null);

        $answer = $this->guide->ask($context, $question, $thread, $data['app'] ?? null);

        // The desk's own enhancement asks for the finished row and appends it, so
        // one Blade template renders an answer whether it arrives in a page or in
        // a fetch. JSON is for a client with its own rendering — the mobile API.
        if ($request->boolean('partial')) {
            return response()->view('suite.helper.partials.turn', [
                'turn' => [
                    'id' => null,
                    'asked_at' => now()->toIso8601String(),
                    'question' => $question,
                    'answer' => $answer,
                ],
            ])
                // The first question of a conversation mints the thread, so the
                // form has to learn its id or every question starts a new one.
                ->header('X-Guide-Thread', (string) $thread->id)
                ->header('Cache-Control', 'private, no-store');
        }

        if ($request->expectsJson()) {
            return response()->json([
                'thread' => ['id' => (int) $thread->id, 'title' => $thread->title],
                'turn' => ['question' => $question, 'answer' => $answer],
            ])->header('Cache-Control', 'private, no-store');
        }

        // The answer is already on the thread, so a redirect renders it: no flash
        // payload duplicating a figure that was read from the database once.
        return redirect()->route('suite.helper', ['t' => $thread->id]);
    }

    /**
     * Start over. The old thread is dropped rather than hidden, because the guide
     * keeps nothing a person might later want and a seat cannot unsee.
     */
    public function clear(Request $request, SuiteContext $context): RedirectResponse
    {
        $data = $request->validate(['thread' => ['required', 'integer']]);
        $thread = $this->guide->thread($context, (int) $data['thread']);

        if ($thread !== null) {
            $this->guide->forget($context, $thread);
        }

        return redirect()->route('suite.helper');
    }
}
