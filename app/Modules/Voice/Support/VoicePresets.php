<?php

namespace App\Modules\Voice\Support;

/**
 * The recording modes a member can pick, and the grid of sample rates and bit rates
 * the platform will accept.
 *
 * This is server-side on purpose. The recorder screen offers these presets, but a
 * request that names a rate nobody offered is clamped here rather than refused, because
 * a client with a cached screen should still record something sane instead of failing
 * on save. The numbers themselves are not arbitrary: MediaRecorder negotiates Opus at
 * the rates browsers expose, and 96 kHz survives an AudioWorklet re-encode but nothing
 * downstream can play it faster than the device's output, so the ceiling is honest.
 */
final class VoicePresets
{
    public const MODES = [
        'standard',
        'meeting',
        'lecture',
        'interview',
        'music',
    ];

    /**
     * What a capture can be filed as. `mp4` is here because Safari and recent Chrome
     * write AAC into it from MediaRecorder, which is how a member gets an .m4a out of a
     * browser at all; no browser encodes MP3, so that one stays out of the list rather
     * than being offered as a promise the recorder cannot keep.
     *
     * @var list<string>
     */
    public const FORMATS = [
        'webm',
        'ogg',
        'wav',
        'mp4',
    ];

    /**
     * Hz. The set a browser will actually honour for a MediaStream source; anything
     * else is resampled on decode, which is why an off-grid value gets snapped.
     *
     * @var list<int>
     */
    public const SAMPLE_RATES = [16000, 22050, 32000, 44100, 48000, 96000];

    /**
     * kbps for the lossy containers. A wav carries none: it is PCM, so its size is
     * fully described by rate, channels and 16-bit depth.
     *
     * @var list<int>
     */
    public const BIT_RATES = [32, 64, 96, 128, 160, 192, 256, 320];

    /**
     * @return array<string, array{label: string, blurb: string, sample_rate: int, bit_rate: int|null, channels: int, format: string}>
     */
    public static function all(): array
    {
        return [
            'standard' => [
                'label' => 'Standard',
                'blurb' => 'Everyday notes and reminders. Small files, voice-first tuning.',
                'sample_rate' => 44100,
                'bit_rate' => 96,
                'channels' => 1,
                'format' => 'webm',
            ],
            'meeting' => [
                'label' => 'Meetings',
                'blurb' => 'A room of voices, stereo, so who said what stays separable.',
                'sample_rate' => 48000,
                'bit_rate' => 128,
                'channels' => 2,
                'format' => 'webm',
            ],
            'lecture' => [
                'label' => 'Lectures',
                'blurb' => 'One speaker at the front, hours long. Mono keeps an hour under 60 MB.',
                'sample_rate' => 48000,
                'bit_rate' => 128,
                'channels' => 1,
                'format' => 'webm',
            ],
            'interview' => [
                'label' => 'Interviews',
                'blurb' => 'Two people facing each other. Stereo spacing and headroom for overlap.',
                'sample_rate' => 48000,
                'bit_rate' => 160,
                'channels' => 2,
                'format' => 'webm',
            ],
            'music' => [
                'label' => 'Music & raw sound',
                'blurb' => 'CD-quality capture for singing, instruments and field recordings.',
                'sample_rate' => 48000,
                'bit_rate' => 256,
                'channels' => 2,
                'format' => 'webm',
            ],
        ];
    }

    public static function exists(string $mode): bool
    {
        return isset(self::all()[$mode]);
    }

    /**
     * @return array{label: string, blurb: string, sample_rate: int, bit_rate: int|null, channels: int, format: string}|null
     */
    public static function find(string $mode): ?array
    {
        return self::all()[$mode] ?? null;
    }

    /**
     * The nearest offered value on a grid, preferring the step the member did not
     * overshoot. A request for 50 kHz means 48 kHz, and 100 kbps means 96.
     *
     * @param  list<int>  $grid
     */
    public static function snap(int $value, array $grid, int $fallback): int
    {
        if ($value <= 0) {
            return $fallback;
        }

        $under = null;
        $over = null;

        foreach ($grid as $step) {
            if ($step <= $value && ($under === null || $step > $under)) {
                $under = $step;
            }
            if ($step >= $value && ($over === null || $step < $over)) {
                $over = $step;
            }
        }

        if ($under !== null && $over !== null) {
            return ($value - $under) <= ($over - $value) ? $under : $over;
        }

        return $under ?? $over ?? $fallback;
    }

    /**
     * A wav is PCM, so a bit rate on it is meaningless; every other container needs
     * one to size itself. Null means "derived from the rate", which the client answers
     * with 16-bit depth.
     */
    public static function bitRateFor(string $format, ?int $requested, ?int $presetBitRate): ?int
    {
        if ($format === 'wav') {
            return null;
        }

        $value = $requested ?? $presetBitRate ?? self::snap(128, self::BIT_RATES, 128);

        return self::snap((int) $value, self::BIT_RATES, 128);
    }

    /**
     * Bytes per second for a configuration, used to answer "how long can I still
     * record" before the library quota runs out.
     */
    public static function bytesPerSecond(string $format, int $sampleRate, ?int $bitRate, int $channels): int
    {
        if ($format === 'wav') {
            return $sampleRate * max(1, $channels) * 2;
        }

        return intdiv(max(1, $bitRate ?? 128) * 1000, 8);
    }

    /**
     * @return array<string, mixed>
     */
    public static function publicCatalogue(): array
    {
        return [
            'modes' => array_map(
                fn (string $key, array $mode): array => ['key' => $key, ...$mode],
                array_keys(self::all()),
                array_values(self::all()),
            ),
            'formats' => self::FORMATS,
            'sample_rates' => self::SAMPLE_RATES,
            'bit_rates' => self::BIT_RATES,
        ];
    }
}
