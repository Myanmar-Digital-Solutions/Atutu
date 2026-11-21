<?php

namespace App\Modules\Shared\Support;

final class Csv
{
    /**
     * Neutralize spreadsheet formula injection: string cells beginning with
     * a formula trigger (=, +, -, @, tab, CR) are prefixed with a single
     * quote. Genuine numeric types pass through untouched.
     */
    public static function cell(mixed $cell): mixed
    {
        if (is_string($cell) && $cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$cell;
        }

        return $cell;
    }

    /**
     * @param  array<int, mixed>  $row
     * @return array<int, mixed>
     */
    public static function row(array $row): array
    {
        return array_map(self::cell(...), $row);
    }
}
