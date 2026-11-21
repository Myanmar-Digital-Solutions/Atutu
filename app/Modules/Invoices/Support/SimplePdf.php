<?php

namespace App\Modules\Invoices\Support;

use Illuminate\Support\Str;

/**
 * Minimal dependency-free PDF writer (PDF 1.4, Helvetica).
 *
 * The project ships without a PDF library, so receipts are rendered as a
 * sequence of positioned text lines with the two standard base-14 fonts.
 */
final class SimplePdf
{
    private const PAGE_WIDTH = 595.28;

    private const PAGE_HEIGHT = 841.89;

    private const MARGIN = 48.0;

    /**
     * @var list<array{text: string, size: float, bold: bool, gap: float, align: string}>
     */
    private array $lines = [];

    public function line(string $text, float $size = 11, bool $bold = false, float $gap = 5, string $align = 'left'): self
    {
        $this->lines[] = [
            'text' => $text,
            'size' => $size,
            'bold' => $bold,
            'gap' => $gap,
            'align' => in_array($align, ['left', 'right', 'center'], true) ? $align : 'left',
        ];

        return $this;
    }

    public function space(float $gap = 8): self
    {
        return $this->line('', 1, false, $gap);
    }

    public static function render(self $pdf): string
    {
        return $pdf->build();
    }

    private function build(): string
    {
        $pages = [];
        $stream = '';
        $y = self::PAGE_HEIGHT - self::MARGIN;

        foreach ($this->lines as $line) {
            $height = $line['size'] + $line['gap'];

            if ($y - $height < self::MARGIN) {
                $pages[] = $stream;
                $stream = '';
                $y = self::PAGE_HEIGHT - self::MARGIN;
            }

            $y -= $height;

            if ($line['text'] === '') {
                continue;
            }

            $wrapped = $this->wrap($line['text'], $line['size'], $line['bold'], self::PAGE_WIDTH - self::MARGIN * 2);

            foreach ($wrapped as $index => $part) {
                if ($index > 0) {
                    $y -= $line['size'] + 2;

                    if ($y < self::MARGIN) {
                        $pages[] = $stream;
                        $stream = '';
                        $y = self::PAGE_HEIGHT - self::MARGIN - $line['size'];
                    }
                }

                $width = $this->width($part, $line['size'], $line['bold']);
                $x = match ($line['align']) {
                    'right' => self::PAGE_WIDTH - self::MARGIN - $width,
                    'center' => (self::PAGE_WIDTH - $width) / 2,
                    default => self::MARGIN,
                };

                $font = $line['bold'] ? '/F2' : '/F1';
                $stream .= sprintf(
                    "BT %s %.2F Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET\n",
                    $font,
                    $line['size'],
                    $x,
                    $y,
                    $this->escape($part),
                );
            }
        }

        $pages[] = $stream;

        return $this->assemble($pages);
    }

    /**
     * @param  list<string>  $streams
     */
    private function assemble(array $streams): string
    {
        $pageCount = count($streams);
        $firstPageObject = 5;

        $objects = [];
        $kids = [];

        for ($i = 0; $i < $pageCount; $i++) {
            $kids[] = ($firstPageObject + $i * 2).' 0 R';
        }

        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.$pageCount.' >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

        foreach ($streams as $index => $content) {
            $pageObject = $firstPageObject + $index * 2;
            $contentObject = $pageObject + 1;

            $objects[$pageObject] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>',
                self::PAGE_WIDTH,
                self::PAGE_HEIGHT,
                $contentObject,
            );

            $objects[$contentObject] = '<< /Length '.strlen($content)." >>\nstream\n".$content.'endstream';
        }

        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($pdf);
            $pdf .= $number." 0 obj\n".$body."\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $maxObject = max(array_keys($objects));

        $pdf .= 'xref'."\n".'0 '.($maxObject + 1)."\n";
        $pdf .= "0000000000 65535 f \n";

        for ($i = 1; $i <= $maxObject; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }

        $pdf .= 'trailer'."\n".'<< /Size '.($maxObject + 1).' /Root 1 0 R >>'."\n";
        $pdf .= 'startxref'."\n".$xrefOffset."\n".'%%EOF';

        return $pdf;
    }

    /**
     * @return list<string>
     */
    private function wrap(string $text, float $size, bool $bold, float $maxWidth): array
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);

        if ($text === '') {
            return [''];
        }

        $words = explode(' ', $text);
        $lines = [];
        $current = '';

        foreach ($words as $word) {
            $candidate = $current === '' ? $word : $current.' '.$word;

            if ($this->width($candidate, $size, $bold) <= $maxWidth || $current === '') {
                $current = $candidate;

                continue;
            }

            $lines[] = $current;
            $current = $word;
        }

        if ($current !== '') {
            $lines[] = $current;
        }

        return $lines;
    }

    private function width(string $text, float $size, bool $bold): float
    {
        return strlen($text) * $size * ($bold ? 0.56 : 0.52);
    }

    private function escape(string $text): string
    {
        $ascii = Str::ascii($text);
        $ascii = preg_replace('/[^\x20-\x7E]/', '?', $ascii) ?? '';

        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $ascii);
    }
}
