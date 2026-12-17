<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Http\Controllers;

use App\Modules\GrabIT\Models\GrabitPref;
use App\Modules\GrabIT\Services\GrabitSettings;
use App\Modules\GrabIT\Services\GrabQueue;
use App\Modules\GrabIT\Support\LinkKind;
use App\Modules\GrabIT\Support\SourceRegistry;
use App\Modules\GrabIT\Support\Uris;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Everything the settings screen and the empty queue need to draw themselves.
 *
 * One call rather than five, because this is the first thing the app asks for and it
 * would otherwise spend a round-trip per panel. The list of sources comes from the
 * registry, not from the client's idea of them, so a source an operator switched off
 * disappears from the screen the next time it is opened.
 */
class MetaController extends GrabitController
{
    public function __construct(
        private readonly GrabitSettings $settings,
        private readonly GrabQueue $queue,
        private readonly SourceRegistry $sources,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $pref = GrabitPref::for($user);
        $language = (string) $request->query('lang', 'en');

        return response()->json(['data' => [
            'sources' => $this->sources->states(),
            'kinds' => array_map(static fn (string $key): array => [
                'key' => $key,
                'label' => LinkKind::label($key, $language),
            ], LinkKind::keys()),
            'extensions' => Uris::allowedExtensions(),
            'limits' => $this->settings->limits($user),
            'usage' => $this->settings->usage($user),
            'footprint' => $this->settings->footprint($user),
            'prefs' => $pref->payload(),
            'stats' => $this->queue->stats($user),
        ]]);
    }
}
