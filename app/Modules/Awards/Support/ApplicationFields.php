<?php

namespace App\Modules\Awards\Support;

use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * What an entry has to contain, declared per category instead of coded per category.
 *
 * A music award needs a release date, a taxi award needs a licence and a food award needs a
 * hygiene certificate — but the workflow that receives, reviews and decides them must be one
 * workflow, or the platform has eleven awards systems that each drift on their own. So the
 * difference lives in a small JSON schema on the category and everything downstream reads it.
 *
 * A field whose type is `evidence_*` is a document slot rather than a form value: it is
 * satisfied by an uploaded file naming that slot, which is what lets the console say exactly
 * which proof is missing instead of "some attachments are absent".
 */
final class ApplicationFields
{
    /**
     * A payload key as it will be stored and looked up.
     *
     * `Str::slug` is the wrong tool here: it turns `release_date` into `release-date`, which
     * reads well in a URL and wrongly in a JSON body, where a hyphen cannot be an identifier
     * in the clients that have to echo it back as a form field name. Keys are snake_case.
     */
    public static function keyify(string $key): string
    {
        $collapsed = (string) preg_replace('/[^a-z0-9]+/', '_', Str::lower(trim($key)));

        return trim($collapsed, '_');
    }

    public const TEXT = 'text';

    public const TEXTAREA = 'textarea';

    public const URL = 'url';

    public const EMAIL = 'email';

    public const TEL = 'tel';

    public const DATE = 'date';

    public const NUMBER = 'number';

    public const SELECT = 'select';

    public const MULTISELECT = 'multiselect';

    public const CHECKBOX = 'checkbox';

    public const EVIDENCE_IMAGE = 'evidence_image';

    public const EVIDENCE_FILE = 'evidence_file';

    public const EVIDENCE_LINK = 'evidence_link';

    public const TYPES = [
        self::TEXT,
        self::TEXTAREA,
        self::URL,
        self::EMAIL,
        self::TEL,
        self::DATE,
        self::NUMBER,
        self::SELECT,
        self::MULTISELECT,
        self::CHECKBOX,
        self::EVIDENCE_IMAGE,
        self::EVIDENCE_FILE,
        self::EVIDENCE_LINK,
    ];

    public const EVIDENCE_TYPES = [
        self::EVIDENCE_IMAGE,
        self::EVIDENCE_FILE,
        self::EVIDENCE_LINK,
    ];

    /** A schema nobody can scroll past in a review window. */
    public const MAX_FIELDS = 30;

    /**
     * @param  array<array-key, mixed>  $fields
     * @return list<array<string, mixed>>
     */
    public static function normalise(array $fields): array
    {
        $clean = [];
        $seen = [];

        foreach ($fields as $field) {
            if (! is_array($field)) {
                continue;
            }

            $key = self::keyify((string) ($field['key'] ?? ''));
            $type = (string) ($field['type'] ?? self::TEXT);

            // An unknown type would silently collect nothing, which is worse than refusing
            // to save the schema: the operator sees the error instead of a season of blanks.
            if ($key === '' || ! in_array($type, self::TYPES, true) || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            $options = array_values(array_filter(
                array_map(static fn ($option): ?string => is_scalar($option) ? trim((string) $option) : null,
                    (array) ($field['options'] ?? [])),
                static fn (?string $option): bool => $option !== null && $option !== '',
            ));

            $clean[] = [
                'key' => $key,
                'label' => Str::limit(trim((string) ($field['label'] ?? Str::headline($key)))) ?: Str::headline($key),
                'label_myanmar' => filled($field['label_myanmar'] ?? null) ? Str::limit((string) $field['label_myanmar'], 160) : null,
                'type' => $type,
                'required' => (bool) ($field['required'] ?? false),
                'help' => filled($field['help'] ?? null) ? Str::limit((string) $field['help'], 300) : null,
                'max' => self::maxFor($field, $type),
                'options' => in_array($type, [self::SELECT, self::MULTISELECT], true) ? array_slice($options, 0, 60) : [],
            ];

            if (count($clean) >= self::MAX_FIELDS) {
                break;
            }
        }

        return $clean;
    }

    /**
     * @param  list<array<string, mixed>>  $schema
     * @return array<string, list<mixed>>
     */
    public static function validationRules(array $schema): array
    {
        $rules = [];

        foreach ($schema as $field) {
            $key = (string) $field['key'];
            $required = $field['required'] ? 'required' : 'nullable';
            $max = (int) $field['max'];

            // An evidence slot is answered by an uploaded file naming it, not by a typed
            // value, so the payload carries nothing to validate for those.
            if (in_array($field['type'], self::EVIDENCE_TYPES, true)) {
                $rules['payload.'.$key] = ['nullable', 'string', 'max:500'];

                continue;
            }

            if ($field['type'] === self::MULTISELECT) {
                // The element rule has to sit on `payload.key.*`: an `in:` applied to the
                // parent array compares the whole array against the list, which never matches.
                $rules['payload.'.$key] = [$required, 'array', 'max:12'];

                if ((array) $field['options'] !== []) {
                    $rules['payload.'.$key.'.*'] = [Rule::in((array) $field['options'])];
                }

                continue;
            }

            $rules['payload.'.$key] = match ($field['type']) {
                self::NUMBER => [$required, 'numeric', 'between:-1000000000,1000000000'],
                self::DATE => [$required, 'date'],
                self::CHECKBOX => ['nullable', 'boolean'],
                self::SELECT => self::enumRule($required, (array) $field['options'], $max),
                self::EMAIL => [$required, 'email:rfc', 'max:'.min($max, 180)],
                self::URL => [$required, 'url', 'max:'.min($max, 500)],
                self::TEL => [$required, 'regex:/^[0-9+()\-\s]{6,32}$/'],
                self::TEXTAREA => [$required, 'string', 'max:'.min($max, 4000)],
                default => self::textRule($required, $max),
            };
        }

        return $rules;
    }

    /**
     * @param  list<array<string, mixed>>  $schema
     * @return list<array<string, mixed>>
     */
    public static function evidenceSlots(array $schema): array
    {
        return array_values(array_filter(
            $schema,
            static fn (array $field): bool => in_array($field['type'], self::EVIDENCE_TYPES, true),
        ));
    }

    /**
     * Which required slots the entry has not satisfied yet.
     *
     * @param  list<array<string, mixed>>  $schema
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $uploadedFields
     * @return list<string>
     */
    public static function missingEvidenceSlots(array $schema, array $payload, array $uploadedFields): array
    {
        $uploaded = array_map(static fn (string $field): string => self::keyify($field), $uploadedFields);

        return array_values(array_filter(
            array_map(
                static fn (array $field): string => (string) $field['key'],
                self::evidenceSlots($schema),
            ),
            static function (string $slot) use ($schema, $uploaded): bool {
                $field = self::field($schema, $slot);

                if ($field === null || ! $field['required']) {
                    return false;
                }

                // A link slot may be satisfied by a typed URL instead of an uploaded file,
                // which is how a streaming single proves its own release.
                if ($field['type'] === self::EVIDENCE_LINK && filled($payload[$slot] ?? null)) {
                    return false;
                }

                return ! in_array($slot, $uploaded, true);
            },
        ));
    }

    /**
     * Which storage kind a filed answer is, so the console renders a thumbnail instead of a
     * paperclip. The declared slot wins over the sniffed mime because a member who photographs
     * a licence uploads an image into a document slot, and a reviewer still needs to see it.
     */
    public static function kindFor(?array $field, ?string $mime): string
    {
        $declared = match ((string) ($field['type'] ?? '')) {
            self::EVIDENCE_IMAGE => 'image',
            self::EVIDENCE_LINK => 'link',
            self::EVIDENCE_FILE => 'document',
            default => null,
        };

        if ($declared !== null) {
            return $declared;
        }

        return str_starts_with((string) $mime, 'image/') ? 'image' : 'document';
    }

    /**
     * @param  list<array<string, mixed>>  $schema
     * @return array<string, mixed>|null
     */
    public static function field(array $schema, string $key): ?array
    {
        $key = self::keyify($key);

        foreach ($schema as $field) {
            if ((string) $field['key'] === $key) {
                return $field;
            }
        }

        return null;
    }

    /**
     * @param  list<mixed>  $options
     * @return list<mixed>
     */
    private static function enumRule(string $required, array $options, int $max): array
    {
        $rule = [$required, 'string', 'max:'.max(1, min($max, 180))];

        if ($options !== []) {
            $rule[] = Rule::in($options);
        }

        return $rule;
    }

    /**
     * @return list<string>
     */
    private static function textRule(string $required, int $max): array
    {
        return [$required, 'string', 'max:'.max(1, min($max, 500))];
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private static function maxFor(array $field, string $type): int
    {
        $ceiling = match ($type) {
            self::TEXTAREA => 4000,
            self::URL, self::EVIDENCE_LINK => 500,
            self::EMAIL => 180,
            default => 300,
        };

        $declared = (int) ($field['max'] ?? 0);

        return $declared > 0 ? min($declared, $ceiling) : min(160, $ceiling);
    }
}
