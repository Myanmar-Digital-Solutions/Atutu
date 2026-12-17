<?php

declare(strict_types=1);

namespace App\Modules\Territory\Http\Middleware;

use App\Modules\Territory\Models\TerritoryAgent;
use App\Modules\Territory\Support\TerritoryContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Locks an agent request onto one hold on one territory.
 *
 * The seat is chosen from the person's own live appointments only: a session value
 * or an `?agent=` id that is not theirs, is no longer live, or has run out simply
 * falls back to their heaviest hold, so nothing on this route can be steered by a
 * hand-edited id.
 *
 * Someone with no live hold is sent to the application page rather than shown a 403.
 * Being an agent is the thing a person asks for, and the page that explains how to
 * ask is a kinder answer than a locked door.
 */
class EnsureTerritoryAgent
{
    public const SESSION_KEY = 'territory.agent_id';

    public function __construct(
        private readonly TerritoryContext $context,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_if($user === null, 401, 'Sign in to open your agent console.');

        $seat = TerritoryAgent::resolveSeat(
            (int) $user->id,
            $this->preferredId($request),
        );

        if ($seat === null) {
            return redirect()
                ->route('agent.apply')
                ->withErrors(['agent' => 'You do not represent a territory yet. Apply for one and Atutu will review it.']);
        }

        $this->context->set($seat);

        return $next($request);
    }

    /**
     * A switch on the URL wins over the session, and the session is refreshed so the
     * choice survives the rest of the visit.
     */
    private function preferredId(Request $request): ?int
    {
        $wanted = $request->integer('agent');
        $stored = (int) $request->session()->get(self::SESSION_KEY, 0);

        if ($wanted > 0) {
            $request->session()->put(self::SESSION_KEY, $wanted);

            return $wanted;
        }

        return $stored > 0 ? $stored : null;
    }
}
