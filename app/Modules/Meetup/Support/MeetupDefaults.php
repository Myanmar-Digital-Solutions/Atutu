<?php

namespace App\Modules\Meetup\Support;

/**
 * The difference between "not filled in" and "deliberately empty".
 *
 * A select that nobody touched posts an empty string, and `ConvertEmptyStringsToNull` turns that
 * into null before the controller ever sees it. For a comment or a venue that is correct — the
 * member cleared it. For a column the schema refuses to hold a null in, it would answer with a
 * database error on create and wipe a schedule on update, so those keys are dropped and the row
 * keeps what it already had.
 */
final class MeetupDefaults
{
    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function withoutBlanks(array $validated, array $keys): array
    {
        foreach ($keys as $key) {
            if (($validated[$key] ?? null) === null) {
                unset($validated[$key]);
            }
        }

        return $validated;
    }
}
