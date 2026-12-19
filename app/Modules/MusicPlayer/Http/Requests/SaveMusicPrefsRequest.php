<?php

namespace App\Modules\MusicPlayer\Http\Requests;

use App\Modules\MusicPlayer\Models\MusicPrefs;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The playback screen's state, on its way to being kept for the member's next phone.
 *
 * Nothing here is checked against hardware, because the server has none. The bounds are the
 * audio-effect unit's own: a curve sent as millibel is accepted within ±1 500, because
 * android.media.audiofx.Equalizer.getBandLevelRange() answers ±15 dB on practically every
 * handset, and a curve sent in the decibels the drawing screen works in is accepted within
 * ±20 dB. A handset with a narrower range clamps again on the way in — storing a value the
 * member typed is better than discarding it and telling them their curve was saved.
 *
 * `volume` is the client's own 0..1 double and is stored in thousandths by the controller, so
 * no rounding argument can happen at the boundary.
 *
 * The whole payload is optional. This request fires when the screen closes, which includes the
 * time the member opened it by accident and changed nothing.
 */
class SaveMusicPrefsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $bands = MusicPrefs::MAX_EQ_BANDS;
        $floor = MusicPrefs::MIN_GAIN_MILLIBEL;
        $ceiling = MusicPrefs::MAX_GAIN_MILLIBEL;

        return [
            'repeat_mode' => ['sometimes', 'nullable', 'string', Rule::in(MusicPrefs::REPEAT_MODES)],
            'shuffle' => ['sometimes', 'nullable', 'boolean'],
            'volume' => ['sometimes', 'nullable', 'numeric', 'between:0,1'],
            'sleep_minutes' => ['sometimes', 'nullable', 'integer', 'between:1,600'],
            'crossfade_seconds' => ['sometimes', 'nullable', 'integer', 'between:0,30'],
            'equalizer' => ['sometimes', 'nullable', 'array'],
            'equalizer.id' => ['sometimes', 'nullable', 'string', 'max:60'],
            'equalizer.name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'equalizer.enabled' => ['sometimes', 'nullable', 'boolean'],
            'equalizer.preselect' => ['sometimes', 'nullable', 'integer', 'min:-1'],
            'equalizer.bass_boost' => ['sometimes', 'nullable', 'integer', 'between:0,1000'],
            'equalizer.virtualizer' => ['sometimes', 'nullable', 'integer', 'between:0,1000'],
            // The curve as the drawing screen holds it: one gain per band, in decibels.
            // Twenty is the widest cut or boost a handset unit can be asked for, so a
            // client that sent millibel here would be refused rather than clamped later.
            'equalizer.gains_db' => ['sometimes', 'nullable', 'array', 'min:1', 'max:'.$bands],
            'equalizer.gains_db.*' => ['required', 'numeric', 'between:-20,20'],
            // The curve as the effect unit holds it: bands with frequencies, gains in millibel.
            'equalizer.bands' => ['sometimes', 'nullable', 'array', 'min:1', 'max:'.$bands],
            'equalizer.bands.*.frequency_hz' => ['sometimes', 'nullable', 'integer', 'between:20,24000'],
            'equalizer.bands.*.gain_millibel' => ['required_with:equalizer.bands', 'integer', "between:{$floor},{$ceiling}"],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'equalizer.gains_db.max' => 'An equalizer curve holds up to 10 bands.',
            'equalizer.bands.max' => 'An equalizer curve holds up to 10 bands.',
            'equalizer.bands.*.gain_millibel.between' => 'That gain is outside the range an equalizer can apply.',
        ];
    }

    /**
     * Volume as this module stores it: thousandths of unity, or null when untouched.
     */
    public function volumeMilli(): ?int
    {
        $volume = $this->input('volume');

        return is_numeric($volume) ? (int) round(((float) $volume) * 1000) : null;
    }
}
