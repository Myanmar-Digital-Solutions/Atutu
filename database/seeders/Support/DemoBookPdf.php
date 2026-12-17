<?php

namespace Database\Seeders\Support;

/**
 * Writes the small PDFs the demo bookshelf is made of.
 *
 * The catalogue needs real, openable files — a listing that leads to a broken reader
 * teaches nothing — and pulling in a PDF library to print a few pages of demo prose
 * is not a dependency worth the lock file. So this emits the smallest PDF that
 * behaves: a catalog, one page tree, a page and a content stream per page, and two
 * core fonts.
 *
 * Core fonts are WinAnsi, which is why the body text is romanised. The Myanmar title
 * lives in the database and on the cover, where a browser can shape it with a real
 * font; a PDF drawn with Helvetica would only ever show tofu.
 */
final class DemoBookPdf
{
    private const PAGE_WIDTH = 595.28;

    private const PAGE_HEIGHT = 841.89;

    private const MARGIN = 64.0;

    /**
     * @param  list<string>  $paragraphs
     */
    public static function build(string $title, string $author, array $paragraphs, int $pages = 6): string
    {
        $lines = self::layout($title, $author, $paragraphs, max(1, $pages));

        $objects = [];
        $pageCount = count($lines);

        // 1 catalog, 2 page tree, 3 regular font, 4 bold font, then pages and streams.
        $pageIds = [];
        $contentIds = [];
        $next = 5;

        for ($index = 0; $index < $pageCount; $index++) {
            $pageIds[] = $next++;
            $contentIds[] = $next++;
        }

        $objects[1] = '<< /Type /Catalog /Pages 2 R >>';
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', array_map(
            fn (int $id): string => "{$id} R",
            $pageIds,
        )).'] /Count '.$pageCount.' >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

        foreach ($lines as $index => $page) {
            $stream = self::stream($page, $index === 0, $title, $author, $index + 1, $pageCount);

            $objects[$pageIds[$index]] = '<< /Type /Page /Parent 2 R '
                .'/MediaBox [0 0 '.self::num(self::PAGE_WIDTH).' '.self::num(self::PAGE_HEIGHT).'] '
                .'Resources << /Font << /F1 3 R /F2 4 R >> >> '
                ."/Contents {$contentIds[$index]} R >>";

            $objects[$contentIds[$index]] = '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream";
        }

        return self::assemble($objects);
    }

    /**
     * @return list<list<string>>
     */
    private static function layout(string $title, string $author, array $paragraphs, int $pages): array
    {
        $body = [];

        foreach ($paragraphs as $paragraph) {
            foreach (explode("\n", wordwrap($paragraph, 78, "\n", true)) as $line) {
                $body[] = $line;
            }

            $body[] = '';
        }

        $per = max(1, (int) ceil(count($body) / $pages));
        $out = [];

        for ($index = 0; $index < $pages; $index++) {
            $out[] = array_slice($body, $index * $per, $per);
        }

        return $out === [] ? [[]] : $out;
    }

    /**
     * @param  list<string>  $lines
     */
    private static function stream(array $lines, bool $first, string $title, string $author, int $pageNumber, int $pageCount): string
    {
        $top = self::num(self::PAGE_HEIGHT - self::MARGIN);
        $left = self::num(self::MARGIN);
        $ops = ['BT'];

        if ($first) {
            $ops[] = '/F2 22 Tf '.$left.' '.$top.' Td ('.self::esc(self::ascii($title)).') Tj';
            $ops[] = '/F1 12 Tf '.$left.' '.self::num($top - 30).' Td ('.self::esc(self::ascii($author)).') Tj';
            $ops[] = '/F1 9 Tf '.$left.' '.self::num($top - 50).' Td ('
                .self::esc('An Atutu Books demo sample - the full edition is longer.')
                .') Tj ET';
            $ops[] = 'BT /F1 11 Tf '.$left.' '.self::num($top - 78).' Td 16 TL';
        } else {
            $ops[] = '/F1 11 Tf '.$left.' '.$top.' Td 16 TL';
        }

        foreach ($lines as $line) {
            $ops[] = '('.self::esc(self::ascii($line)).') Tj T*';
        }

        $ops[] = 'ET';
        $ops[] = '0.55 0.36 0.09 RG 0.8 w '.$left.' '.self::num(self::MARGIN - 24)
            .' m '.self::num(self::PAGE_WIDTH - self::MARGIN).' '.self::num(self::MARGIN - 24).' l S';
        $ops[] = 'BT /F1 9 Tf '.$left.' '.self::num(self::MARGIN - 44).' Td ('
            .self::esc('Atutu Books - page '.$pageNumber.' of '.$pageCount).') Tj ET';

        return implode("\n", $ops);
    }

    /**
     * @param  array<int, string>  $objects
     */
    private static function assemble(array $objects): string
    {
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $size = count($objects) + 1;
        $xrefPos = strlen($pdf);

        $pdf .= "xref\n0 {$size}\n0000000000 65535 f \n";

        for ($id = 1; $id < $size; $id++) {
            $pdf .= sprintf("%010d %05d n \n", $offsets[$id] ?? 0, 0);
        }

        $pdf .= "trailer\n<< /Size {$size} /Root 1 R >>\nstartxref\n{$xrefPos}\n%%EOF\n";

        return $pdf;
    }

    private static function esc(string $value): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $value);
    }

    private static function ascii(string $value): string
    {
        $converted = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);

        return $converted === false ? preg_replace('/[^\x20-\x7E]/', '', $value) : $converted;
    }

    private static function num(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
