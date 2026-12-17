<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Ai\Support;

use RuntimeException;

/*
 * Models wrap JSON in prose or code fences even when asked not to, and the
 * providers differ in how strictly they honour a JSON mode. So the payload
 * is recovered from the text rather than trusted to the flag.
 */
final class JsonExtractor
{
    /**
     * @return array<string, mixed>
     */
    public static function parse(string $text, string $label): array
    {
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        $json = $start !== false && $end !== false && $end > $start
            ? substr($text, $start, $end - $start + 1)
            : $text;

        $decoded = json_decode($json, true);

        if (! is_array($decoded)) {
            throw new RuntimeException($label.' returned JSON that could not be parsed.');
        }

        return $decoded;
    }
}
