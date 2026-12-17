<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Publishers\Concerns;

use Illuminate\Support\Str;

/*
 * The one job every publisher has: take only the fields it decided in advance
 * it may write, and drop anything the source left empty.
 *
 * A payload arrives as JSON from a queue row, so it can contain a key nobody
 * typed. Whitelisting is what makes "the internet cannot set a business's
 * featured flag or a match's score" true in code rather than in a comment.
 */
trait MapsPayload
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    protected function only(array $payload, array $fields): array
    {
        $out = [];

        foreach ($fields as $field) {
            if (! array_key_exists($field, $payload)) {
                continue;
            }

            $value = $payload[$field];

            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            $out[$field] = $value;
        }

        return $out;
    }

    /**
     * A column is a promise about length; a source is not.
     */
    protected function clip(mixed $value, int $max): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : Str::limit($text, $max, '');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function string(array $payload, string $field, int $max): ?string
    {
        return array_key_exists($field, $payload) ? $this->clip($payload[$field], $max) : null;
    }
}
