<?php

namespace App\Modules\Voice\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use App\Modules\Voice\Http\Requests\SaveVoicePreferencesRequest;
use App\Modules\Voice\Models\VoicePreference;
use App\Modules\Voice\Support\VoicePresets;
use App\Modules\Voice\Support\VoiceStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The capture settings a member last used.
 *
 * Reading them back answers with the effective numbers rather than whatever was stored:
 * a saved 96 kHz is a promise the browser may not keep, so the response carries the grid
 * the client should clamp to and the ceiling this deployment will accept.
 */
class VoicePreferencesController extends Controller
{
    public function __construct(private readonly VoiceStorage $files) {}

    public function show(Request $request): JsonResponse
    {
        $preference = VoicePreference::for($this->user($request));

        return response()->json([
            'data' => $this->payload($preference, $this->user($request)),
        ]);
    }

    public function update(SaveVoicePreferencesRequest $request): JsonResponse
    {
        $preference = VoicePreference::for($this->user($request));
        $changes = $request->validated();

        if (isset($changes['sample_rate'])) {
            $changes['sample_rate'] = VoicePresets::snap(
                (int) $changes['sample_rate'],
                VoicePresets::SAMPLE_RATES,
                (int) $preference->sample_rate,
            );
        }

        if (isset($changes['bit_rate'])) {
            $changes['bit_rate'] = $changes['bit_rate'] === null
                ? null
                : VoicePresets::snap((int) $changes['bit_rate'], VoicePresets::BIT_RATES, 128);
        }

        $format = (string) ($changes['format'] ?? $preference->format);

        // A wav has no bit rate to keep, so saving one would leave a preference the
        // recorder could never honour and a member would have to fight every session.
        if ($format === 'wav') {
            $changes['bit_rate'] = null;
        }

        $preference->fill($changes)->save();

        return response()->json([
            'data' => $this->payload($preference, $this->user($request)),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(VoicePreference $preference, User $user): array
    {
        $usage = $this->files->usage($user);

        return [
            'settings' => $preference->snapshot(),
            'catalogue' => VoicePresets::publicCatalogue(),
            'limits' => [
                'upload_bytes' => $this->files->maxKb() * 1024,
                'library_bytes' => $usage['limit'],
                'remaining_bytes' => $usage['remaining_bytes'],
                'url_ttl_seconds' => $this->files->urlTtl(),
                'peaks' => max(16, (int) config('atutu.voice.peaks', 160)),
                'marks' => max(1, (int) config('atutu.voice.mark_limit', 64)),
                'tags' => max(1, (int) config('atutu.voice.tag_limit', 40)),
            ],
            // The browser-only half, stated here so a client building a sheet from the
            // API does not offer a control that can never do anything.
            'capabilities' => [
                'noise_suppression' => true,
                'echo_cancellation' => true,
                'auto_gain_control' => true,
                'switch_microphone' => true,
                'stereo' => true,
                'formats' => VoicePresets::FORMATS,
                'library_sync' => true,
            ],
        ];
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
