<?php

namespace App\Modules\Suite\Support;

use App\Modules\GoldPos\Services\RateService;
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

    /** A clock is a 24-hour HH:MM, the only time format the attendance policy reads. */
    private const CLOCK_PATTERN = '/^([01]\d|2[0-3]):[0-5]\d$/';

    /**
     * @var array<string, array<string, array{type: string, label: string, help: string, default: mixed, min?: int, max?: int}>>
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
                'max' => 240,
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

        return array_replace_recursive(self::defaults($app), $clean);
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
                default => $value,
            };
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
            default => ['nullable'],
        };
    }
}
