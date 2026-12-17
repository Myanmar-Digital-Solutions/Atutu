<?php

namespace App\Modules\Shared\Support;

use Illuminate\Support\Str;

/**
 * Minimal dependency-free PDF writer (PDF 1.4, Helvetica).
 *
 * The project ships without a PDF library, so receipts are rendered as a
 * sequence of positioned text lines with the two standard base-14 fonts.
 */
final class SimplePdf
{
    /**
     * A4 is the default because that is what a Myanmar office feeds a printer.
     * `pageSize()` exists for the letter-sized copies a foreign customer asks
     * for, and is honoured by the page box and by the wrapping width together —
     * a page that wraps for A5 and is handed out as Letter is still an A5 page.
     */
    public const SIZES = [
        'a4' => [595.28, 841.89],
        'letter' => [612.0, 792.0],
    ];

    private const MARGIN = 48.0;

    private float $pageWidth = 595.28;

    private float $pageHeight = 841.89;

    /**
     * @var list<array{text: string, size: float, bold: bool, gap: float, align: string}>
     */
    private array $lines = [];

    public function pageSize(string $size): self
    {
        [$width, $height] = self::SIZES[strtolower($size)] ?? self::SIZES['a4'];

        $this->pageWidth = $width;
        $this->pageHeight = $height;

        return $this;
    }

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
        $y = $this->pageHeight - self::MARGIN;

        foreach ($this->lines as $line) {
            $height = $line['size'] + $line['gap'];

            if ($y - $height < self::MARGIN) {
                $pages[] = $stream;
                $stream = '';
                $y = $this->pageHeight - self::MARGIN;
            }

            $y -= $height;

            if ($line['text'] === '') {
                continue;
            }

            $wrapped = $this->wrap($line['text'], $line['size'], $line['bold'], $this->pageWidth - self::MARGIN * 2);

            foreach ($wrapped as $index => $part) {
                if ($index > 0) {
                    $y -= $line['size'] + 2;

                    if ($y < self::MARGIN) {
                        $pages[] = $stream;
                        $stream = '';
                        $y = $this->pageHeight - self::MARGIN - $line['size'];
                    }
                }

                $width = $this->width($part, $line['size'], $line['bold']);
                $x = match ($line['align']) {
                    'right' => $this->pageWidth - self::MARGIN - $width,
                    'center' => ($this->pageWidth - $width) / 2,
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
                $this->pageWidth,
                $this->pageHeight,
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
