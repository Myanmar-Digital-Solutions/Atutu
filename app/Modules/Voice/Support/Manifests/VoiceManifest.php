<?php

namespace App\Modules\Voice\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;
use App\Modules\Voice\Models\VoiceRecording;
use App\Modules\Voice\Support\VoicePresets;

/**
 * Voice Recorder: captures, marks and tags a member keeps in their own cloud library.
 *
 * No `searches()` entry, and that is the whole point of reading this manifest before
 * adding one. The cross-app index runs its catalogues without a viewer, so a declaration
 * over `voice_recordings` would surface one person's lecture titles in another's search
 * results. A private library stays out of a global index until that kernel learns who is
 * asking.
 */
final class VoiceManifest extends AbstractMiniAppModule
{
    protected string $slug = 'voice';

    protected string $name = 'Voice Recorder';

    protected string $description = 'Record lectures, meetings and ideas at the quality you choose, mark the moments, tag them and keep the library in sync.';

    protected string $icon = 'mic';

    protected string $color = '#E8A317';

    protected int $position = 52;

    protected string $module = 'Voice';

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'voice', label: 'Recordings'),
            'record' => MiniAppLink::make('record', 'voice', label: 'Record now', defaults: ['view' => 'record']),
            'favorites' => MiniAppLink::make('favorites', 'voice', label: 'Starred', defaults: ['view' => 'favorites']),
            'recording' => MiniAppLink::make('recording', 'voice-detail', ['recording_id', 'id'], label: 'Recording'),
        ];
    }

    public function entities(): array
    {
        return ['voice.recording', 'voice.mark', 'voice.tag'];
    }

    public function relatedApps(): array
    {
        return ['moments', 'mindfulness', 'dictionary', 'learning'];
    }

    /**
     * The line under the tile leads with what happened today, because a recorder is an
     * app people open on the way to something. With nothing recorded today it falls back
     * to the size of the library so the tile is never blank for a member who uses it.
     *
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $today = VoiceRecording::query()
            ->for($user)
            ->whereDate('created_at', today())
            ->selectRaw('COUNT(*) as takes')
            ->selectRaw('COALESCE(SUM(duration_ms), 0) as ms')
            ->first();

        $takes = (int) ($today?->takes ?? 0);

        if ($takes > 0) {
            $minutes = (int) ceil(((int) $today->ms) / 60000);

            return $this->entry(
                $this->count($takes, 'recording').' today · '.$this->count(max(1, $minutes), 'minute', 'minutes'),
                StatusTone::POSITIVE,
            );
        }

        $total = VoiceRecording::query()->for($user)->count();

        if ($total === 0) {
            return $this->entry(VoicePresets::all()['standard']['label'].' mode ready', StatusTone::NEUTRAL);
        }

        return $this->entry($this->count($total, 'recording'), StatusTone::NEUTRAL);
    }
}
