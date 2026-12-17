<?php

namespace Database\Seeders\Support;

/**
 * Cover art for the demo bookshelf.
 *
 * A Myanmar bookshop is judged by its covers, so the storefront needs something other
 * than a gradient tile. Stock photography of somebody else's titles is not an option,
 * and shipping 300 generated bitmaps in the repository is not either, so the seeder
 * draws the cover instead: one small SVG per book, with the real title and byline in
 * the file, on the public disk like any other product image.
 *
 * SVG is the honest format here — a browser shapes the Myanmar text with the fonts the
 * reader already has, which a rasterised preview could not do.
 */
final class DemoBookCover
{
    private const WIDTH = 400;

    private const HEIGHT = 600;

    /**
     * @param  list<string>  $palette  [from, to] as hex
     */
    public static function build(
        string $title,
        ?string $subtitle,
        string $author,
        string $category,
        array $palette,
        bool $free = false,
    ): string {
        [$from, $to] = $palette;
        $uid = substr(md5($title.$author), 0, 8);

        $titleLines = self::wrap($title, 15, 3);
        $subLines = $subtitle === null ? [] : self::wrap($subtitle, 26, 2);
        $authorLines = self::wrap($author, 24, 1);

        $titleStart = 250 - (count($titleLines) * 40) / 2;
        $titleMarkup = self::textBlock($titleLines, 40, $titleStart, 34, 600, '#FFFFFF');

        $subStart = $titleStart + count($titleLines) * 40 + 12;
        $subMarkup = $subLines === []
            ? ''
            : self::textBlock($subLines, 26, $subStart, 17, 400, 'rgba(255,255,255,0.82)');

        $authorMarkup = self::textBlock($authorLines, 24, self::HEIGHT - 84, 18, 500, 'rgba(255,255,255,0.9)');

        $badge = $free
            ? '<g transform="translate('.(self::WIDTH - 116).', 40)">'
                .'<rect width="88" height="30" rx="15" fill="#FFFFFF"/>'
                .'<text x="44" y="20" font-size="13" font-weight="700" text-anchor="middle" fill="'.$from.'">FREE</text>'
                .'</g>'
            : '';

        $w = self::WIDTH;
        $h = self::HEIGHT;
        $ruleOne = 120;
        $ruleTwo = 470;
        $wordmarkY = $h - 32;

        return <<<SVG
        <svg xmlns="http://www.w3.org/2000/svg" width="{$w}" height="{$h}" viewBox="0 0 {$w} {$h}" role="img">
          <defs>
            <linearGradient id="bg-{$uid}" x1="0" y1="0" x2="1" y2="1">
              <stop offset="0" stop-color="{$to}"/>
              <stop offset="1" stop-color="{$from}"/>
            </linearGradient>
          </defs>
          <rect width="{$w}" height="{$h}" fill="url(#bg-{$uid})"/>
          <rect width="14" height="{$h}" fill="rgba(0,0,0,0.22)"/>
          <g fill="none" stroke="rgba(255,255,255,0.10)" stroke-width="1">
            <path d="M0 {$ruleOne} H{$w}"/>
            <path d="M0 {$ruleTwo} H{$w}"/>
          </g>
          <text x="40" y="76" font-size="13" font-weight="700" letter-spacing="3" fill="rgba(255,255,255,0.72)">{$category}</text>
          {$titleMarkup}
          {$subMarkup}
          {$authorMarkup}
          <text x="40" y="{$wordmarkY}" font-size="12" letter-spacing="2" fill="rgba(255,255,255,0.6)">ATUTU BOOKS</text>
          {$badge}
        </svg>
        SVG;
    }

    /**
     * @param  list<string>  $lines
     */
    private static function textBlock(array $lines, float $leading, float $startY, float $size, int $weight, string $fill): string
    {
        $y = $startY;
        $out = [];

        foreach ($lines as $index => $line) {
            $out[] = sprintf(
                '<text x="40" y="%.1f" font-size="%.0f" font-weight="%d" fill="%s">%s</text>',
                $y,
                $size,
                $weight,
                $fill,
                self::escape($line),
            );

            $y += $index === count($lines) - 1 ? 0 : $leading;
        }

        return implode("\n", $out);
    }

    /**
     * Myanmar prose runs long between spaces, so wrapping counts clusters rather than
     * words and lets a line break anywhere the reader's eye can catch up.
     *
     * @return list<string>
     */
    private static function wrap(string $value, int $size, int $maxLines): array
    {
        $value = trim($value);

        if ($value === '') {
            return [];
        }

        if (mb_strlen($value) <= $size) {
            return [$value];
        }

        $lines = [];
        $remaining = $value;

        for ($index = 0; $index < $maxLines && $remaining !== ''; $index++) {
            $isLast = $index === $maxLines - 1;
            $limit = $isLast ? $size + 8 : $size;

            if (mb_strlen($remaining) <= $limit) {
                $lines[] = $remaining;
                $remaining = '';
                break;
            }

            $cut = $limit;
            $space = mb_strrpos($remaining, ' ', 0, 'UTF-8');

            if ($space !== false && $space > (int) ($limit * 0.5) && $space <= $limit) {
                $cut = $space;
            }

            $lines[] = rtrim(mb_substr($remaining, 0, $cut, 'UTF-8'));
            $remaining = ltrim(mb_substr($remaining, $cut, null, 'UTF-8'), ' ');
        }

        return $lines;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
