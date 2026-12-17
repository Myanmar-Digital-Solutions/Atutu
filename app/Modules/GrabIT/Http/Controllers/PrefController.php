<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Http\Controllers;

use App\Modules\GrabIT\Models\GrabitPref;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The member's own download settings.
 *
 * Every number here is a wish, and each one is clamped twice: once by the validator
 * so a client is told what it got wrong, and once by `GrabitPref` against the
 * platform's cap, so a wish can never outvote an operator's limit.
 */
class PrefController extends GrabitController
{
    public function show(Request $request): JsonResponse
    {
        $pref = GrabitPref::for($this->user($request));

        return response()->json(['data' => $pref->payload()]);
    }

    public function update(Request $request): JsonResponse
    {
        $pref = GrabitPref::for($this->user($request));

        $validated = $request->validate([
            'folder_label' => ['nullable', 'string', 'max:60'],
            'max_concurrent' => ['nullable', 'integer', 'min:1', 'max:6'],
            'slices' => ['nullable', 'integer', 'min:1', 'max:'.max(1, (int) config('grabit.parallel.max_slices', 12))],
            'default_quality' => ['nullable', 'string', Rule::in(GrabitPref::QUALITIES)],
            'default_audio_format' => ['nullable', 'string', Rule::in(GrabitPref::AUDIO_FORMATS)],
            'default_audio_bitrate' => ['nullable', 'string', Rule::in(GrabitPref::AUDIO_BITRATES)],
            'notify_done' => ['nullable', 'boolean'],
            'notify_failed' => ['nullable', 'boolean'],
            'notify_queued' => ['nullable', 'boolean'],
        ]);

        $pref->fill(array_filter($validated, static fn ($value): bool => $value !== null));
        $pref->save();

        return response()->json(['data' => $pref->payload()]);
    }
}
