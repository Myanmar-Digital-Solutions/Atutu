<?php

/**
 * Detects destructive schema operations inside a migration's up() method.
 *
 * The ATUTU transformation rule is additive-only: up() may add tables,
 * columns and indexes, but may never remove data. down() is exempt because
 * rollbacks are performed by restoring a backup, not by running down().
 */
final class DestructiveMigrationScanner
{
    /** @var list<string> */
    public const FORBIDDEN_METHODS = [
        'dropColumn',
        'dropColumns',
        'dropForeign',
        'dropConstrainedForeignId',
        'dropPrimary',
        'dropTable',
        'dropIfExists',
        'renameColumn',
        'rename',
    ];

    /**
     * Index and unique-constraint changes do not remove rows. They are
     * reported so reviewers see them, but they do not fail the check.
     *
     * @var list<string>
     */
    public const CONSTRAINT_METHODS = [
        'dropUnique',
        'dropIndex',
    ];

    /**
     * @return list<string> Forbidden operations found in up(), e.g. "dropColumn".
     */
    public static function violations(string $source): array
    {
        return array_values(array_diff(self::scan($source), self::CONSTRAINT_METHODS));
    }

    /**
     * @return list<string> Constraint-only changes found in up().
     */
    public static function constraintChanges(string $source): array
    {
        return array_values(array_intersect(self::scan($source), self::CONSTRAINT_METHODS));
    }

    /**
     * @return list<string>
     */
    private static function scan(string $source): array
    {
        $stripped = self::stripComments($source);
        $range = self::upBodyRange(self::maskStrings($stripped));

        if ($range === null) {
            return [];
        }

        $body = substr($stripped, $range[0], $range[1]);
        $found = [];

        foreach (array_merge(self::FORBIDDEN_METHODS, self::CONSTRAINT_METHODS) as $method) {
            if (preg_match('/(?:->|::)\s*'.preg_quote($method, '/').'\s*\(/', $body) === 1) {
                $found[] = $method;
            }
        }

        if (preg_match('/\bDROP\s+(COLUMN|TABLE)\b/i', $body) === 1) {
            $found[] = 'raw DROP statement';
        }

        return array_values(array_unique($found));
    }

    private static function stripComments(string $source): string
    {
        $output = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $output .= is_array($token) ? $token[1] : $token;
        }

        return $output;
    }

    /**
     * Replaces string contents with spaces so braces inside SQL or JSON
     * literals cannot confuse the brace matcher. Length is preserved so
     * offsets still point into the stripped source.
     */
    private static function maskStrings(string $source): string
    {
        $masked = '';
        $length = strlen($source);
        $quote = null;

        for ($i = 0; $i < $length; $i++) {
            $char = $source[$i];

            if ($quote === null) {
                if ($char === "'" || $char === '"') {
                    $quote = $char;
                }

                $masked .= $char;

                continue;
            }

            if ($char === '\\') {
                $masked .= '  ';
                $i++;

                continue;
            }

            if ($char === $quote) {
                $quote = null;
                $masked .= $char;

                continue;
            }

            $masked .= ' ';
        }

        return $masked;
    }

    /**
     * @return array{0:int,1:int}|null offset and length of the up() body
     */
    private static function upBodyRange(string $masked): ?array
    {
        if (preg_match('/function\s+up\s*\([^)]*\)\s*(?::\s*[^{]+)?\{/', $masked, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $start = $match[0][1] + strlen($match[0][0]);
        $depth = 1;
        $length = strlen($masked);

        for ($i = $start; $i < $length; $i++) {
            if ($masked[$i] === '{') {
                $depth++;
            } elseif ($masked[$i] === '}') {
                $depth--;

                if ($depth === 0) {
                    return [$start, $i - $start];
                }
            }
        }

        return null;
    }
}
