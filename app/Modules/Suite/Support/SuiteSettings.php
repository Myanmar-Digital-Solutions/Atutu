<?php

namespace App\Modules\Suite\Support;

use App\Modules\GoldPos\Services\RateService;
use App\Modules\GoldPos\Support\GoldUnits;
use App\Modules\People\Services\AttendanceService;
use Illuminate\Validation\ValidationException;

/**
 * The settings a workspace may customise inside an app, and what each falls back
 * on when the workspace has not chosen.
 *
 * `suite_settings` is for the choices that have no table of their own. Where an
 * app keeps its configuration in real columns — Books has its chart of accounts,
 * its ledger and its numbering sequences — that is where the setting lives, and
 * nothing here claims it. So this is the whole vocabulary the owner panel may
 * render without guessing, and the only keys the settings endpoint accepts: an
 * unlisted key is a typo that would otherwise sit in a JSON bag, unread, forever.
 *
 * The defaults are the owning app's own constants rather than a copy, because a
 * ladder that drifts from the counter's is a bug nobody notices until a price is
 * quoted against the wrong purities.
 */
final class SuiteSettings
{
    public const TYPE_BOOL = 'bool';

    public const TYPE_INT = 'int';

    public const TYPE_STRING = 'string';

    public const TYPE_CLOCK = 'clock';

    public const TYPE_INT_LIST = 'int_list';

    /** A map of a named weight to the micrograms a shop reads it as. */
    public const TYPE_WEIGHT_MAP = 'weight_map';

    /** A clock is a 24-hour HH:MM, the only time format the attendance policy reads. */
    private const CLOCK_PATTERN = '/^([01]\d|2[0-3]):[0-5]\d$/';

    /**
     * @var array<string, array<string, array{type: string, label: string, help: string, default: mixed, min?: int, max?: int, ladder?: array<string, array{name: string, burmese: string, ug: int>}>>
     */
    public const SCHEMA = [
        SuiteApps::BOOKS => [],

        SuiteApps::GOLD_POS => [
            'ladder' => [
                'type' => self::TYPE_INT_LIST,
                'label' => 'Fineness ladder',
                'help' => 'The purities the counter quotes against, richest first.',
                'default' => RateService::DEFAULT_LADDER,
            ],
            'units' => [
                'type' => self::TYPE_WEIGHT_MAP,
                'label' => 'Weight ladder',
                'help' => 'Micrograms a shop reads each named weight as. A bench that has weighed its own way for forty years restates the rung rather than being corrected.',
                'default' => [],
                'ladder' => GoldUnits::UNITS,
            ],
            // Pledging terms are read here so a shop sets its own money rules
            // through the same door as its weights, instead of only by config.
            // The figures below mirror the environment defaults in config/atutu.php.
            'pawn_term_days' => [
                'type' => self::TYPE_INT,
                'label' => 'Pawn term',
                'help' => 'Days a pledge runs from the day it starts before it falls due.',
                'default' => 30,
                'min' => 1,
                'max' => 3650,
            ],
            'pawn_interest_bps' => [
                'type' => self::TYPE_INT,
                'label' => 'Pawn interest',
                'help' => 'Hundredths of a percent a month, counted over the days between the two dates.',
                'default' => 300,
                'min' => 0,
                'max' => 5000,
            ],
            'pawn_advance_pct' => [
                'type' => self::TYPE_INT,
                'label' => 'Pawn advance',
                'help' => 'Percent of what the shop would pay for the gold today that it will lend against it.',
                'default' => 75,
                'min' => 1,
                'max' => 100,
            ],
        ],

        SuiteApps::CRM => [
            'web_to_lead' => [
                'type' => self::TYPE_BOOL,
                'label' => 'Web-to-lead form',
                'help' => 'Let the public form on the site push leads into CRM.',
                'default' => false,
            ],
            'web_to_lead_owner' => [
                'type' => self::TYPE_INT,
                'label' => 'New leads go to',
                'help' => 'The member a public lead is assigned to. 0 leaves it with the pipeline rules.',
                'default' => 0,
                'min' => 0,
            ],
        ],

        SuiteApps::DESK => [
            'public_intake' => [
                'type' => self::TYPE_BOOL,
                'label' => 'Public ticket form',
                'help' => 'Let someone without a seat raise a ticket.',
                'default' => false,
            ],
        ],

        SuiteApps::HELP_CENTER => [
            'portal_open' => [
                'type' => self::TYPE_BOOL,
                'label' => 'Published help centre',
                'help' => 'Answer articles at a public address.',
                'default' => false,
            ],
        ],

        SuiteApps::PEOPLE => [
            'workday_start' => [
                'type' => self::TYPE_CLOCK,
                'label' => 'Workday starts',
                'help' => 'Local to the workspace timezone.',
                'default' => AttendanceService::DEFAULTS['workday_start'],
            ],
            'workday_hours' => [
                'type' => self::TYPE_INT,
                'label' => 'Workday hours',
                'help' => 'What a full day is paid as.',
                'default' => AttendanceService::DEFAULTS['workday_hours'],
                'min' => 1,
                'max' => 24,
            ],
            'late_grace_minutes' => [
                'type' => self::TYPE_INT,
                'label' => 'Late grace',
                'help' => 'Minutes past the start before the day counts as late.',
                'default' => AttendanceService::DEFAULTS['late_grace_minutes'],
                'min' => 0,
                'max' => AttendanceService::MAX_GRACE_MINUTES,
            ],
        ],
    ];

    /**
     * @return list<string>
     */
    public static function keys(string $app): array
    {
        return array_keys(self::SCHEMA[$app] ?? []);
    }

    /**
     * The editable shape of one app's settings, for a client to build a form from.
     *
     * @return list<array<string, mixed>>
     */
    public static function schemaFor(string $app): array
    {
        $rows = [];

        foreach (self::SCHEMA[$app] ?? [] as $key => $row) {
            $rows[] = [
                'key' => $key,
                'type' => $row['type'],
                'label' => $row['label'],
                'help' => $row['help'],
                'default' => $row['default'],
                'min' => $row['min'] ?? null,
                'max' => $row['max'] ?? null,
                'keys' => $row['type'] === self::TYPE_WEIGHT_MAP ? array_keys($row['ladder']) : null,
            ];
        }

        return $rows;
    }

    /**
     * Stored values over the defaults, so a workspace that never configured
     * anything still reads a complete policy.
     *
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    public static function merged(string $app, array $stored): array
    {
        $clean = array_filter($stored, static fn ($value): bool => $value !== null);

        $out = array_replace_recursive(self::defaults($app), $clean);

        foreach (self::SCHEMA[$app] ?? [] as $key => $row) {
            if ($row['type'] === self::TYPE_WEIGHT_MAP) {
                // A rung set to zero is the shop withdrawing its own figure, so
                // what reads back is the published weight rather than a nothing.
                $out[$key] = array_filter(
                    (array) ($out[$key] ?? []),
                    static fn ($micrograms): bool => (int) $micrograms > 0,
                );
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(string $app): array
    {
        $out = [];

        foreach (self::SCHEMA[$app] ?? [] as $key => $row) {
            $out[$key] = $row['default'];
        }

        return $out;
    }

    /**
     * Validation rules for a submitted settings bag, keyed the way the payload
     * arrives (`settings.<key>`).
     *
     * @return array<string, array<string>>
     */
    public static function rules(string $app): array
    {
        $rules = [];

        foreach (self::SCHEMA[$app] ?? [] as $key => $row) {
            $rules['settings.'.$key] = self::ruleFor($row);

            if ($row['type'] === self::TYPE_INT_LIST) {
                $rules['settings.'.$key.'.*'] = ['integer', 'between:1,1000'];
            }

            if ($row['type'] === self::TYPE_WEIGHT_MAP) {
                // Zero is a legitimate answer: it is the shop taking its hand off
                // a rung it had restated, not a weight it expects to be paid in.
                $rules['settings.'.$key.'.*'] = ['integer', 'min:0'];
            }
        }

        return $rules;
    }

    /**
     * Refuse keys the app never said it reads, then bring what is left to the
     * types the app expects.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public static function clean(string $app, array $settings): array
    {
        $known = self::SCHEMA[$app] ?? [];

        $unknown = array_diff(array_keys($settings), array_keys($known));

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'settings' => [$known === []
                    ? SuiteApps::name($app).' keeps its options inside the app, so there is nothing to set here.'
                    : 'Not a '.SuiteApps::name($app).' setting: '.implode(', ', $unknown).'.'],
            ]);
        }

        $out = [];

        foreach ($settings as $key => $value) {
            $out[$key] = match ($known[$key]['type']) {
                self::TYPE_BOOL => filter_var($value, FILTER_VALIDATE_BOOLEAN),
                self::TYPE_INT => (int) $value,
                self::TYPE_STRING, self::TYPE_CLOCK => trim((string) $value),
                self::TYPE_INT_LIST => array_values(array_unique(array_map(
                    static fn ($fineness): int => (int) $fineness,
                    (array) $value,
                ))),
                self::TYPE_WEIGHT_MAP => self::weights($key, (array) $value, array_keys($known[$key]['ladder'])),
                default => $value,
            };
        }

        return $out;
    }

    /**
     * A rung of the ladder is written as the app reads it, and only the rungs the
     * shop names are written at all.
     *
     * A zero survives the write because the bag is merged, not replaced: the only
     * way to take a hand off a weight the shop had restated is to write over it.
     * Reading is where the zero falls away, in `merged()`.
     *
     * @param  array<string, mixed>  $value
     * @param  list<string>  $allowed
     * @return array<string, int>
     */
    private static function weights(string $key, array $value, array $allowed): array
    {
        $unknown = array_diff(array_keys($value), $allowed);

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'settings.'.$key => ['Not a gold weight: '.implode(', ', $unknown).'.'],
            ]);
        }

        $out = [];

        foreach ($value as $unit => $micrograms) {
            $out[$unit] = max(0, (int) $micrograms);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private static function ruleFor(array $row): array
    {
        return match ($row['type']) {
            self::TYPE_BOOL => ['boolean'],
            self::TYPE_INT => array_values(array_filter([
                'integer',
                isset($row['min']) ? 'min:'.$row['min'] : null,
                isset($row['max']) ? 'max:'.$row['max'] : null,
            ])),
            self::TYPE_STRING => ['string', 'max:200'],
            self::TYPE_CLOCK => ['string', 'regex:'.self::CLOCK_PATTERN],
            self::TYPE_INT_LIST => ['array', 'max:12'],
            self::TYPE_WEIGHT_MAP => ['array', 'max:'.count($row['ladder'])],
            default => ['nullable'],
        };
    }
}
