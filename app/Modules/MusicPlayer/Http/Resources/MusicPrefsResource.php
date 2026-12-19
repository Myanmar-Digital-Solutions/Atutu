<?php

namespace App\Modules\MusicPlayer\Http\Resources;

use App\Modules\MusicPlayer\Models\MusicPrefs;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The saved playback screen, in the keys {@see PlaybackPrefs.fromJson} reads.
 *
 * A null here means the member never set that option, which is not the same as the app's
 * default — the distinction is why a fresh account gets nulls rather than `volume: 1` and a
 * curve of five zeros. The phone chooses its own defaults; the server only repeats what it was
 * told, so switching handsets restores the choices a member made and nothing else.
 *
 * `volume` comes back as the client's own 0..1 double. The column holds thousandths to keep the
 * round trip exact, and the conversion happens in one place on the way out.
 */
class MusicPrefsResource extends JsonResource
{
    public function __construct(private readonly MusicPrefs $model)
    {
        parent::__construct($model);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'repeat_mode' => $this->model->repeat_mode,
            'shuffle' => (bool) $this->model->shuffle,
            'volume' => $this->model->volumeUnit(),
            'sleep_minutes' => $this->model->sleep_minutes === null ? null : (int) $this->model->sleep_minutes,
            'crossfade_seconds' => $this->model->crossfade_seconds === null ? null : (int) $this->model->crossfade_seconds,
            'equalizer' => $this->model->equalizer,
            'updated_at' => $this->model->updated_at?->toIso8601String(),
        ];
    }
}
