<?php

namespace App\Modules\DocScan\Support;

use App\Modules\DocScan\Models\DocScanPage;
use GdImage;
use Illuminate\Support\Arr;

/**
 * Turns a raw camera photo into a page that reads like paper.
 *
 * This is the server-side fallback. A capture client that can warp and filter on its own
 * uploads the processed bytes and the pipeline is skipped entirely, because the phone is
 * closer to the photo and the member is watching the result live. What lives here is for
 * the other paths: an imported gallery photo, a document re-processed after a member
 * changes their mind about the crop, and any client that cannot do it at all.
 *
 * Two choices in here are load-bearing for speed. The warp is a stack of thin horizontal
 * strips resampled by GD rather than a per-pixel homography, which keeps a 12-megapixel
 * page inside a request instead of a queue worker — a strip is close enough to a
 * parallelogram that the difference is invisible at document scale. And every page is
 * capped to a maximum edge first, because a scan of an A4 sheet at 1600px is already
 * above what a printer can resolve on the paper.
 */
final class ScanEnhancer
{
    /** Horizontal strips the quad is warped through. More is smoother, and slower. */
    private const STRIPS = 96;

    private int $maxEdge;

    /** Ceiling for the filters that make a per-pixel decision in PHP. */
    private int $binaryEdge;

    private int $jpegQuality;

    public function __construct(?int $maxEdge = null, ?int $jpegQuality = null, ?int $binaryEdge = null)
    {
        $this->maxEdge = max(600, (int) ($maxEdge ?? config('atutu.docscan.max_edge', 1600)));
        $this->binaryEdge = min($this->maxEdge, max(400, (int) ($binaryEdge ?? config('atutu.docscan.binarise_max_edge', 1200))));
        $this->jpegQuality = min(98, max(40, (int) ($jpegQuality ?? config('atutu.docscan.jpeg_quality', 82))));
    }

    /**
     * Where the page actually is inside the frame.
     *
     * Paper is the brightest thing a member photographs, so the detector thresholds a
     * downsampled luminance grid and takes the extremes of the bright region as corners.
     * That is a real detector for the case that matters — a document on a darker desk —
     * and it deliberately returns null rather than guessing when the page fills the
     * frame or the background is brighter than the paper, because a wrong auto-crop cuts
     * off a signature and the member cannot see it happening.
     *
     * @return list<array{x: float, y: float}>|null
     */
    public function detectQuad(string $bytes): ?array
    {
        $image = $this->open($bytes);

        if ($image === null) {
            return null;
        }

        [$grid, $step] = $this->luminanceGrid($image);
        imagedestroy($image);

        $cells = $this->brightCells($grid);

        if ($cells === []) {
            return null;
        }

        [$minR, $maxR, $minC, $maxC] = $this->bounds($cells);
        $width = count($grid[0]);
        $height = count($grid);

        // A page covering nearly the whole frame needs no crop, and inventing a small
        // inset would only shave pixels the member wanted kept.
        if (($maxC - $minC + 1) >= $width - 2 && ($maxR - $minR + 1) >= $height - 2) {
            return null;
        }

        // The corner of the bright region nearest each image corner, which follows the
        // page's tilt instead of forcing an axis-aligned box over it.
        $corners = [
            $this->nearest($cells, $minR, $minC, $minR, $minC),
            $this->nearest($cells, $minR, $maxC, $minR, $maxC),
            $this->nearest($cells, $maxR, $maxC, $maxR, $maxC),
            $this->nearest($cells, $maxR, $minC, $maxR, $minC),
        ];

        $quad = array_map(
            static fn (array $cell): array => [
                'x' => round(($cell[1] + 0.5) * $step[1], 1),
                'y' => round(($cell[0] + 0.5) * $step[0], 1),
            ],
            $corners,
        );

        return $this->quadIsSane($quad) ? $quad : null;
    }

    /**
     * Warp, rotate and filter one page.
     *
     * @param  list<array{x: float, y: float}>  $quad  four corners in source pixels
     * @param  array<string, mixed>  $enhance  brightness/contrast/sharpen/whitenebg
     * @return array{bytes: string, width: int, height: int, mime: string}|null
     */
    public function process(string $bytes, array $quad, int $rotation, string $filter, array $enhance = []): ?array
    {
        $source = $this->open($bytes);

        if ($source === null) {
            return null;
        }

        $edge = $this->edgeFor($filter);
        $from = [imagesx($source), imagesy($source)];
        $source = $this->cap($source, $edge);
        $quad = $this->fitQuad($quad, $from[0], $from[1], imagesx($source), imagesy($source));

        if (count($quad) !== 4 || ! $this->quadIsSane($quad)) {
            // No usable crop means the whole frame is the page. A short or collapsed
            // quad would otherwise read an unset index and warp a zero-size shape, which
            // is how a client bug turns into a member losing half a page.
            $quad = $this->fullFrame(imagesx($source), imagesy($source));
        }

        $warped = $this->warp($source, $quad, $edge);
        imagedestroy($source);

        if ($warped === null) {
            return null;
        }

        $turned = $this->rotate($warped, $rotation);
        imagedestroy($warped);

        $this->apply($turned, $filter, $enhance);

        ob_start();
        imagejpeg($turned, null, $this->jpegQuality);
        $out = (string) ob_get_clean();
        $size = [imagesx($turned), imagesy($turned)];
        imagedestroy($turned);

        return ['bytes' => $out, 'width' => $size[0], 'height' => $size[1], 'mime' => 'image/jpeg'];
    }

    /**
     * A small JPEG for the library grid.
     *
     * Separated from `process()` because a cover image needs no warp and no filter — it
     * is the page as it already looks, only cheaper to fetch. Returned bytes are what the
     * member sees in a list of fifty scans, so it is capped by height rather than edge:
     * a portrait page in a grid is judged by how much of it you can read.
     *
     * @return array{bytes: string, width: int, height: int}|null
     */
    public function thumbnail(string $bytes, int $maxHeight = 420): ?array
    {
        $image = $this->open($bytes);

        if ($image === null) {
            return null;
        }

        $height = imagesy($image);
        $width = imagesx($image);
        $maxHeight = max(80, $maxHeight);

        if ($height > $maxHeight) {
            $scaled = imagescale($image, max(1, (int) round($width * ($maxHeight / $height))), $maxHeight);

            if ($scaled instanceof GdImage) {
                imagedestroy($image);
                $image = $scaled;
            }
        }

        ob_start();
        imagejpeg($image, null, max(60, $this->jpegQuality - 6));
        $out = (string) ob_get_clean();
        $size = [imagesx($image), imagesy($image)];
        imagedestroy($image);

        return ['bytes' => $out, 'width' => $size[0], 'height' => $size[1]];
    }

    /**
     * The same pixels, capped to an edge, for something that is not a page render.
     *
     * A vision provider bills by image area and loses accuracy past a point, so text
     * extraction gets a capped copy while the stored page keeps its full resolution.
     */
    public function fitBytes(string $bytes, int $maxEdge): ?string
    {
        $image = $this->open($bytes);

        if ($image === null) {
            return null;
        }

        $image = $this->cap($image, max(200, $maxEdge));

        ob_start();
        imagejpeg($image, null, $this->jpegQuality);
        $out = (string) ob_get_clean();
        imagedestroy($image);

        return $out;
    }

    /**
     * Composite a saved signature onto a page at a normalised position.
     *
     * The ink is transparent PNG so it sits on the paper tone instead of a white box,
     * and the placement is stored as fractions of the page so the same signature lands
     * in the same corner after a re-crop changes the pixel size.
     *
     * @param  array{x: float, y: float, w: float}  $at
     */
    public function stamp(string $pageBytes, string $signaturePng, array $at, ?float $opacity = null): ?string
    {
        $page = $this->open($pageBytes);
        $ink = $this->open($signaturePng);

        if ($page === null || $ink === null) {
            return null;
        }

        $targetWidth = max(16, (int) round(min(1.0, max(0.02, (float) Arr::get($at, 'w', 0.32))) * imagesx($page)));
        $targetHeight = (int) round($targetWidth * (imagesy($ink) / max(1, imagesx($ink))));
        $left = (int) round(min(1.0, max(0.0, (float) Arr::get($at, 'x', 0.05))) * imagesx($page));
        $top = (int) round(min(1.0, max(0.0, (float) Arr::get($at, 'y', 0.7))) * imagesy($page));

        $layer = imagescale($ink, $targetWidth, max(1, $targetHeight));

        if (! $layer instanceof GdImage) {
            imagedestroy($page);
            imagedestroy($ink);

            return null;
        }

        imagealphablending($page, true);

        if ($opacity !== null && $opacity < 1.0) {
            // GD has no layer opacity, so the ink is faded by lifting its alpha before
            // the blend — which keeps the stroke soft rather than turning it grey.
            $fade = max(0, min(127, (int) round(127 * (1.0 - max(0.0, min(1.0, $opacity))))));

            for ($x = 0; $x < imagesx($layer); $x++) {
                for ($y = 0; $y < imagesy($layer); $y++) {
                    $colour = imagecolorat($layer, $x, $y);
                    $alpha = (int) (($colour >> 24) & 0x7F);

                    if ($alpha < $fade) {
                        imagesetpixel($layer, $x, $y, $colour | ($fade << 24));
                    }
                }
            }
        }

        imagecopy($page, $layer, $left, $top, 0, 0, imagesx($layer), imagesy($layer));
        imagedestroy($layer);
        imagedestroy($ink);

        ob_start();
        imagejpeg($page, null, $this->jpegQuality);
        $out = (string) ob_get_clean();
        imagedestroy($page);

        return $out;
    }

    /**
     * Tile a watermark across a page at the requested angle and opacity.
     *
     * What arrives here is a transparent tile: either the deterrent `ATUTU` mark drawn by
     * `DocScanService::watermarkTile()` or a member's own PNG. This decides where it is
     * repeated, how faded and how tilted — it does not draw glyphs, because GD's bitmap
     * font has no Myanmar shaping.
     *
     * @param  array<string, mixed>  $watermark
     */
    public function watermark(string $pageBytes, string $tilePng, array $watermark): ?string
    {
        $page = $this->open($pageBytes);
        $tile = $this->open($tilePng);

        if ($page === null || $tile === null) {
            return null;
        }

        $step = max(120, (int) round((float) Arr::get($watermark, 'spacing', 320)));
        $opacity = min(1.0, max(0.05, (float) Arr::get($watermark, 'opacity', 0.18)));
        $angle = max(-90.0, min(90.0, (float) Arr::get($watermark, 'angle', -30)));
        $width = imagesx($page);
        $height = imagesy($page);

        $tile = $this->fade($tile, $opacity);
        $tile = $this->tilt($tile, $angle);

        imagealphablending($page, true);

        // The lattice is laid on the tilt itself: each row climbs by `step * tan(angle)`
        // per column, so a member who asks for −30° gets a diagonal field of text rather
        // than upright words marching across flat rows.
        $rise = $angle == 0.0 ? 0.0 : -tan(deg2rad($angle)) * $step;
        $rows = intdiv($height + 2 * $step, max(1, $step)) + 2;

        for ($row = 0; $row < $rows; $row++) {
            $baseY = -$step + $row * $step;

            // Every other row is offset along the tilt so the tiling reads as a lattice
            // rather than columns of the same word.
            $offset = $row % 2 === 0 ? 0 : $step / 2;

            for ($x = -$step; $x < $width + $step; $x += $step) {
                $y = (int) round($baseY + (($x + $offset) / max(1, $step)) * $rise);
                $y = max(-$step, min($height + $step, $y));

                imagecopy($page, $tile, $x + (int) round($offset), $y, 0, 0, imagesx($tile), imagesy($tile));
            }
        }

        imagedestroy($tile);

        ob_start();
        imagejpeg($page, null, $this->jpegQuality);
        $out = (string) ob_get_clean();
        imagedestroy($page);

        return $out;
    }

    /**
     * Lift every pixel of a layer to at least the requested transparency.
     *
     * GD has no layer opacity, so the fade is baked into the alpha channel before the
     * blend — which keeps the mark soft rather than turning it grey.
     */
    private function fade(GdImage $layer, float $opacity): GdImage
    {
        if ($opacity >= 1.0) {
            return $layer;
        }

        $floor = max(0, min(127, (int) round(127 * (1.0 - max(0.0, min(1.0, $opacity))))));

        imagealphablending($layer, false);
        imagesavealpha($layer, true);

        for ($x = 0; $x < imagesx($layer); $x++) {
            for ($y = 0; $y < imagesy($layer); $y++) {
                $colour = imagecolorat($layer, $x, $y);
                $alpha = (int) (($colour >> 24) & 0x7F);

                if ($alpha < $floor) {
                    imagesetpixel($layer, $x, $y, $colour | ($floor << 24));
                }
            }
        }

        return $layer;
    }

    /**
     * Turn a tile to the requested angle, keeping the corners transparent.
     *
     * `imagerotate` grows the canvas and fills what the original did not cover, so the
     * fill colour is a fully transparent one and the alpha channel is switched back on
     * afterwards; without both, a rotated watermark arrives as a grey box.
     */
    private function tilt(GdImage $tile, float $angle): GdImage
    {
        if (abs($angle) < 0.5) {
            return $tile;
        }

        imagealphablending($tile, false);
        imagesavealpha($tile, true);

        $clear = imagecolorallocatealpha($tile, 0, 0, 0, 127);
        $rotated = imagerotate($tile, $angle, (int) $clear);

        if (! $rotated instanceof GdImage) {
            return $tile;
        }

        imagedestroy($tile);
        imagealphablending($rotated, false);
        imagesavealpha($rotated, true);

        return $rotated;
    }

    /**
     * @param  list<array{x: float, y: float}>  $quad
     * @return GdImage|null
     */
    /**
     * Resample the quad into an axis-aligned rectangle, strip by strip.
     *
     * @param  list<array{x: float, y: float}>  $quad
     * @return GdImage|null
     */
    private function warp(GdImage $source, array $quad, ?int $edge = null): ?GdImage
    {
        $edges = [
            $this->distance($quad[0], $quad[1]),
            $this->distance($quad[3], $quad[2]),
            $this->distance($quad[0], $quad[3]),
            $this->distance($quad[1], $quad[2]),
        ];

        $width = (int) round(max(8, (float) (($edges[0] + $edges[1]) / 2)));
        $height = (int) round(max(8, (float) (($edges[2] + $edges[3]) / 2)));

        [$width, $height] = $this->fitOutput($width, $height, $edge);

        $out = imagecreatetruecolor($width, $height);

        if ($out === false) {
            return null;
        }

        // Paper shows through wherever the quad does not cover, so an unlit white
        // background beats the black a fresh truecolour canvas starts on.
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));

        for ($strip = 0; $strip < self::STRIPS; $strip++) {
            $v0 = $strip / self::STRIPS;
            $v1 = ($strip + 1) / self::STRIPS;
            $yTop = (int) floor($v0 * $height);
            $yBottom = max($yTop + 1, (int) floor($v1 * $height));

            // The source span for this output row, interpolated along the quad's left
            // and right edges at both its top and bottom.
            $leftTop = $this->lerp($quad[0], $quad[3], $v0);
            $rightTop = $this->lerp($quad[1], $quad[2], $v0);
            $leftBottom = $this->lerp($quad[0], $quad[3], $v1);
            $rightBottom = $this->lerp($quad[1], $quad[2], $v1);

            $edges = [$leftTop, $rightTop, $leftBottom, $rightBottom];
            $xs = array_column($edges, 0);
            $ys = array_column($edges, 1);
            $srcX = min($xs);
            $srcY = min($ys);
            $srcW = max($xs) - $srcX;
            $srcH = max($ys) - $srcY;

            if ($srcW <= 0.5 || $srcH <= 0.5) {
                continue;
            }

            imagecopyresampled(
                $out,
                $source,
                0,
                $yTop,
                (int) round($srcX),
                (int) round($srcY),
                $width,
                $yBottom - $yTop,
                (int) round($srcW),
                (int) round($srcH),
            );
        }

        return $out;
    }

    /**
     * @param  GdImage  $image  consumed; the caller must not keep using it
     */
    /**
     * The longest edge a filter is allowed to work at.
     *
     * Binarising is the one filter that walks every pixel in PHP rather than in GD, and at
     * the full page cap it costs seconds instead of frames. A black-and-white text page at
     * 1000px is already past what OCR and a printer need, so the ceiling trades headroom
     * nobody uses for a request that finishes.
     */
    private function edgeFor(string $filter): int
    {
        return match ($filter) {
            DocScanPage::FILTER_BLACK_WHITE, DocScanPage::FILTER_DOC_MODE => $this->binaryEdge,
            default => $this->maxEdge,
        };
    }

    /**
     * @return list<array{x: float, y: float}>
     */
    private function fullFrame(int $width, int $height): array
    {
        return [
            ['x' => 0.0, 'y' => 0.0],
            ['x' => (float) $width, 'y' => 0.0],
            ['x' => (float) $width, 'y' => (float) $height],
            ['x' => 0.0, 'y' => (float) $height],
        ];
    }

    private function cap(GdImage $image, ?int $edge = null): GdImage
    {
        $edge = $edge ?? $this->maxEdge;
        $longest = max(imagesx($image), imagesy($image));

        if ($longest <= $edge) {
            return $image;
        }

        $scale = $edge / $longest;
        $scaled = imagescale($image, max(1, (int) round(imagesx($image) * $scale)), max(1, (int) round(imagesy($image) * $scale)));

        if ($scaled === false) {
            return $image;
        }

        imagedestroy($image);

        return $scaled;
    }

    /**
     * @return GdImage
     */
    private function rotate(GdImage $image, int $degrees): GdImage
    {
        $degrees = ((int) $degrees) % 360;

        if (! in_array($degrees, [90, 180, 270], true)) {
            return $image;
        }

        // `imagerotate` turns counter-clockwise, so a clockwise quarter turn is negated.
        // The third argument fills the corners, which a document page never exposes
        // because the rotation follows the crop rather than preceding it.
        $turned = imagerotate($image, -$degrees, 0xFFFFFF);

        return $turned instanceof GdImage ? $turned : $image;
    }

    /**
     * @param  array<string, mixed>  $enhance
     */
    private function apply(GdImage $image, string $filter, array $enhance): void
    {
        $whitePoint = (bool) Arr::get($enhance, 'white_background', in_array($filter, [
            DocScanPage::FILTER_MAGIC,
            DocScanPage::FILTER_DOC_MODE,
            DocScanPage::FILTER_BLACK_WHITE,
            DocScanPage::FILTER_GRAYSCALE,
            DocScanPage::FILTER_LIGHTEN,
        ], true));

        if ($whitePoint) {
            $this->flattenBackground($image);
        }

        match ($filter) {
            DocScanPage::FILTER_BLACK_WHITE => $this->binarise($image, $enhance),
            DocScanPage::FILTER_GRAYSCALE => $this->desaturate($image, 1.0),
            DocScanPage::FILTER_DOC_MODE => $this->binarise($image, $enhance),
            DocScanPage::FILTER_BLUEPRINT => $this->blueprint($image),
            DocScanPage::FILTER_LIGHTEN => $this->expose($image, 40, 1.12),
            DocScanPage::FILTER_DARKEN => $this->expose($image, -30, 0.92),
            DocScanPage::FILTER_COLOR => $this->crisp($image, 18, 1.06),
            DocScanPage::FILTER_MAGIC => $this->crisp($image, 26, 1.04),
            default => null,
        };

        $brightness = (int) round((float) Arr::get($enhance, 'brightness', 0));
        $contrast = (int) round((float) Arr::get($enhance, 'contrast', 0));

        if ($brightness !== 0) {
            imagefilter($image, IMG_FILTER_BRIGHTNESS, max(-100, min(100, $brightness)));
        }

        if ($contrast !== 0) {
            imagefilter($image, IMG_FILTER_CONTRAST, max(-100, min(100, -$contrast)));
        }

        if ((bool) Arr::get($enhance, 'sharpen', true) && $filter !== DocScanPage::FILTER_NONE) {
            $this->sharpen($image, (float) Arr::get($enhance, 'sharpen_amount', 0.35));
        }
    }

    /**
     * Push the paper's own white to true white.
     *
     * A photograph of a page is grey, and grey paper makes a scan look like a photo
     * rather than a copy. The lightest common tone in the histogram is taken as the
     * page's white and the whole image is scaled so that value lands on 255 — which is
     * why this reads as "auto" to a member instead of a slider they have to set.
     */
    private function flattenBackground(GdImage $image): void
    {
        $white = $this->pageWhite($image);

        if ($white >= 250) {
            return;
        }

        // IMG_FILTER_BRIGHTNESS adds, it does not scale, so the lift is a contrast pull
        // around the page's own white followed by a small brightness nudge.
        imagefilter($image, IMG_FILTER_CONTRAST, (int) round(-100 * (1 - $white / 255)));
        imagefilter($image, IMG_FILTER_BRIGHTNESS, (int) round(255 - $white));
    }

    /**
     * The brightest luminance a real patch of the page actually reaches.
     *
     * Sampled on a coarse grid rather than from a histogram: this GD build has no
     * `imagehistogram`, and a 64x64 sample of a document page is a better estimate of
     * "the paper" than the full histogram anyway, because the dark desk between the
     * margins should not be counted at all.
     */
    private function pageWhite(GdImage $image): int
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $columns = 48;
        $rows = 48;
        $stepX = max(1, intdiv($width, $columns));
        $stepY = max(1, intdiv($height, $rows));
        $samples = [];

        for ($y = 0; $y < $height; $y += $stepY) {
            for ($x = 0; $x < $width; $x += $stepX) {
                $samples[] = $this->meanLuminance(
                    $image,
                    $x,
                    $y,
                    min($width, $x + $stepX),
                    min($height, $y + $stepY),
                    max(1, intdiv($stepX, 3)),
                    max(1, intdiv($stepY, 3)),
                );
            }
        }

        if ($samples === []) {
            return 200;
        }

        rsort($samples);

        // The 2nd percentile from the bright end, so a blown highlight or a specular
        // dot on glossy paper cannot set the white point for the whole page.
        $index = max(0, (int) floor(count($samples) * 0.02));

        return max(96, min(250, (int) $samples[$index]));
    }

    /**
     * Text to pure black, paper to pure white.
     *
     * A global threshold fails the way every scanner's fails on a real photo: one half
     * of the page is in shadow and vanishes. So the cut is local — each cell of a grid
     * compares against the mean of its own neighbourhood — which is what lets a page
     * photographed under a ceiling light still come out flat.
     */
    private function binarise(GdImage $image, array $enhance): void
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $cells = max(4, (int) round((float) Arr::get($enhance, 'threshold_cells', 12)));
        $cellW = max(1, (int) ceil($width / $cells));
        $cellH = max(1, (int) ceil($height / $cells));
        $offset = (int) round((float) Arr::get($enhance, 'threshold_offset', 12));

        $grid = [];

        for ($r = 0; $r < $cells; $r++) {
            for ($c = 0; $c < $cells; $c++) {
                $grid[$r][$c] = $this->meanLuminance(
                    $image,
                    $c * $cellW,
                    $r * $cellH,
                    min($width, ($c + 1) * $cellW),
                    min($height, ($r + 1) * $cellH),
                );
            }
        }

        $this->desaturate($image);

        // The smoothed threshold is a cells×cells table resolved once, not a neighbourhood
        // average recomputed for every pixel — on a megapixel page that difference is the
        // whole cost of the filter.
        $cut = [];

        for ($r = 0; $r < $cells; $r++) {
            for ($c = 0; $c < $cells; $c++) {
                $cut[$r][$c] = $this->neighbourMean($grid, $cells, $r, $c) - $offset;
            }
        }

        for ($y = 0; $y < $height; $y++) {
            $row = $cut[min($cells - 1, intdiv($y * $cells, $height))];

            for ($x = 0; $x < $width; $x++) {
                $colour = imagecolorat($image, $x, $y);
                $grey = ($colour >> 16) & 0xFF;
                $ink = $grey < $row[min($cells - 1, intdiv($x * $cells, $width))];
                imagesetpixel($image, $x, $y, $ink ? 0x000000 : 0xFFFFFF);
            }
        }
    }

    private function desaturate(GdImage $image): void
    {
        imagefilter($image, IMG_FILTER_GRAYSCALE);
        imagefilter($image, IMG_FILTER_CONTRAST, -8);
    }

    /**
     * Flatten the page tone without touching hue.
     *
     * No saturation push here on purpose: this GD build has no `IMG_FILTER_COLOR`, and
     * the thing that actually makes a photo of paper read as a scan is the white point
     * plus contrast, which `flattenBackground` has already applied.
     */
    private function crisp(GdImage $image, int $contrast, float $gamma): void
    {
        imagefilter($image, IMG_FILTER_CONTRAST, -$contrast);

        if ($gamma != 1.0) {
            $this->gamma($image, $gamma);
        }
    }

    /**
     * A negative on glass: dark room, pale lines, blue cast.
     */
    private function blueprint(GdImage $image): void
    {
        $this->desaturate($image);
        imagefilter($image, IMG_FILTER_NEGATE);
        imagefilter($image, IMG_FILTER_CONTRAST, -20);
        $this->tint($image, 30, 70, 150, 42);
    }

    /**
     * Lay a colour over the page at partial strength.
     *
     * `imagecopymerge` blends against a flat layer, which is the portable way to tint
     * when the channel-shift filter is unavailable.
     */
    private function tint(GdImage $image, int $red, int $green, int $blue, int $percent): void
    {
        $layer = imagecreatetruecolor(imagesx($image), imagesy($image));

        if (! $layer instanceof GdImage) {
            return;
        }

        imagefill($layer, 0, 0, imagecolorallocate($layer, $red, $green, $blue));
        imagecopymerge($image, $layer, 0, 0, 0, 0, imagesx($image), imagesy($image), max(0, min(100, $percent)));
        imagedestroy($layer);
    }

    private function expose(GdImage $image, int $brightness, float $gamma): void
    {
        imagefilter($image, IMG_FILTER_BRIGHTNESS, $brightness);
        $this->gamma($image, $gamma);
    }

    /**
     * GD's contrast filter is logarithmic and clips, which crushes the mid tones a
     * document is made of. A lookup curve applied per pixel is the honest version.
     */
    private function gamma(GdImage $image, float $gamma): void
    {
        $table = [];

        for ($level = 0; $level < 256; $level++) {
            $table[$level] = (int) round(255 * (($level / 255) ** max(0.1, $gamma)));
        }

        $width = imagesx($image);
        $height = imagesy($image);

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $colour = imagecolorat($image, $x, $y);
                imagesetpixel(
                    $image,
                    $x,
                    $y,
                    ($colour & 0xFF000000)
                    | ($table[($colour >> 16) & 0xFF] << 16)
                    | ($table[($colour >> 8) & 0xFF] << 8)
                    | $table[$colour & 0xFF],
                );
            }
        }
    }

    /**
     * A light unsharp mask.
     *
     * The amount is deliberately small and the diagonal kernel is deliberate too: a full
     * Laplacian on a photograph of paper amplifies the fibre texture until it looks like
     * noise, which is the opposite of "clear and sharp".
     */
    private function sharpen(GdImage $image, float $amount): void
    {
        $weight = max(0.0, min(1.5, $amount));
        $centre = 1 + (4 * $weight);
        $side = -$weight;
        $divisor = $centre + (4 * $side);

        if (abs($divisor) < 0.001) {
            return;
        }

        @imageconvolution(
            $image,
            [[0, $side, 0], [$side, $centre, $side], [0, $side, 0]],
            $divisor,
            0,
        );
    }

    /**
     * Corner coordinates in a `{x,y}` pair, whatever shape they arrived in.
     *
     * Both `{x,y}` and `[x,y]` are accepted because the JSON a drawing canvas writes and
     * the array this class returns for a detected page are not the same shape, and a
     * silently missing key would otherwise read as a corner pinned to the origin.
     *
     * @param  array<string|int, mixed>|mixed  $point
     * @return array{x: float, y: float}
     */
    public static function point(mixed $point): array
    {
        if (! is_array($point)) {
            return ['x' => 0.0, 'y' => 0.0];
        }

        return [
            'x' => (float) ($point['x'] ?? $point[0] ?? 0),
            'y' => (float) ($point['y'] ?? $point[1] ?? 0),
        ];
    }

    /**
     * Map a quad from the space the client drew it in onto the working image.
     *
     * Two conversions happen here because both are silently wrong if skipped. Corners
     * arrive in the *original* photo's pixels while the image has already been capped for
     * the request, so scaling by the working size alone would clamp a real crop against a
     * shorter edge and cut the page. And a client that resized its preview first sends
     * 0..1 fractions — the tell is that no coordinate leaves the unit box, which cannot
     * happen for a genuine page — so those are lifted into pixels rather than warping a
     * handful of source pixels into a postage stamp.
     *
     * @param  list<mixed>  $quad
     * @return list<array{x: float, y: float}>
     */
    private function fitQuad(array $quad, int $fromWidth, int $fromHeight, int $toWidth, int $toHeight): array
    {
        $points = array_map([self::class, 'point'], array_values($quad));

        if ($points === []) {
            return [];
        }

        $fractions = true;

        foreach ($points as $point) {
            if ($point['x'] > 1.5 || $point['y'] > 1.5) {
                $fractions = false;

                break;
            }
        }

        $scaleX = $fractions ? (float) $toWidth : ($toWidth / max(1, $fromWidth));
        $scaleY = $fractions ? (float) $toHeight : ($toHeight / max(1, $fromHeight));

        return array_map(
            static function (array $p) use ($scaleX, $scaleY, $toWidth, $toHeight): array {
                return [
                    'x' => max(0.0, min((float) $toWidth, $p['x'] * $scaleX)),
                    'y' => max(0.0, min((float) $toHeight, $p['y'] * $scaleY)),
                ];
            },
            $points,
        );
    }

    /**
     * @param  list<array{x: float, y: float}>  $quad
     */
    private function quadIsSane(array $quad): bool
    {
        $areas = [
            $this->distance($quad[0], $quad[1]) * $this->distance($quad[0], $quad[3]),
            $this->distance($quad[1], $quad[2]) * $this->distance($quad[3], $quad[2]),
        ];

        return min($areas) > 400;
    }

    /**
     * @param  array{x: float, y: float}  $a
     * @param  array{x: float, y: float}  $b
     */
    private function distance(array $a, array $b): float
    {
        return sqrt((((float) $a['x'] - (float) $b['x']) ** 2) + (((float) $a['y'] - (float) $b['y']) ** 2));
    }

    /**
     * @param  array{x: float, y: float}  $a
     * @param  array{x: float, y: float}  $b
     * @return array{0: float, 1: float}
     */
    private function lerp(array $a, array $b, float $t): array
    {
        return [
            ((float) $a['x'] + (((float) $b['x'] - (float) $a['x']) * $t)),
            ((float) $a['y'] + (((float) $b['y'] - (float) $a['y']) * $t)),
        ];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function fitOutput(int $width, int $height, ?int $edge = null): array
    {
        $edge = $edge ?? $this->maxEdge;
        $longest = max($width, $height);

        if ($longest <= $edge) {
            return [$width, $height];
        }

        $scale = $edge / $longest;

        return [max(8, (int) round($width * $scale)), max(8, (int) round($height * $scale))];
    }

    /**
     * @return array{0: list<list<int>>, 1: array{0: int, 1: int}}
     */
    private function luminanceGrid(GdImage $image): array
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $cells = 64;
        $stepX = max(1, intdiv($width, $cells));
        $stepY = max(1, intdiv($height, $cells));
        $rows = (int) ceil($height / $stepY);
        $grid = [];

        for ($r = 0; $r < $rows; $r++) {
            $line = [];

            for ($c = 0, $cols = (int) ceil($width / $stepX); $c < $cols; $c++) {
                $line[] = $this->meanLuminance(
                    $image,
                    $c * $stepX,
                    $r * $stepY,
                    min($width, ($c + 1) * $stepX),
                    min($height, ($r + 1) * $stepY),
                    max(1, intdiv($stepX, 4)),
                    max(1, intdiv($stepY, 4)),
                );
            }

            $grid[] = $line;
        }

        return [$grid, [$stepY, $stepX]];
    }

    /**
     * Cells brighter than the frame's own mid range, which is the page.
     *
     * @param  list<list<int>>  $grid
     * @return array<int, array{0: int, 1: int}>
     */
    private function brightCells(array $grid): array
    {
        $flat = array_merge(...array_map('array_values', $grid));

        if ($flat === []) {
            return [];
        }

        sort($flat);
        $median = $flat[intdiv(count($flat), 2)];
        $max = end($flat);

        // Nothing to separate: the page fills the frame or the scene is flat.
        if ($max - $median < 26) {
            return [];
        }

        $cut = $median + (int) round(($max - $median) * 0.55);
        $cells = [];

        foreach ($grid as $r => $row) {
            foreach ($row as $c => $value) {
                if ($value >= $cut) {
                    $cells[] = [$r, $c];
                }
            }
        }

        return count($cells) >= 12 ? $cells : [];
    }

    /**
     * @param  array<int, array{0: int, 1: int}>  $cells
     * @return array{0: int, 1: int, 2: int, 3: int}
     */
    private function bounds(array $cells): array
    {
        $minR = $minC = PHP_INT_MAX;
        $maxR = $maxC = PHP_INT_MIN;

        foreach ($cells as [$r, $c]) {
            $minR = min($minR, $r);
            $maxR = max($maxR, $r);
            $minC = min($minC, $c);
            $maxC = max($maxC, $c);
        }

        return [$minR, $maxR, $minC, $maxC];
    }

    /**
     * @param  array<int, array{0: int, 1: int}>  $cells
     * @return array{0: int, 1: int}
     */
    private function nearest(array $cells, int $row, int $col, int $cornerRow, int $cornerCol): array
    {
        $best = [$cornerRow, $cornerCol];
        $bestDistance = PHP_FLOAT_MAX;

        foreach ($cells as [$r, $c]) {
            // Distance is measured against the corner's own position in the bounding
            // box, so a tilted page's top-left lands on the bright cell nearest the
            // top-left rather than on the box corner.
            $distance = (($r - $row) ** 2) + (($c - $col) ** 2);

            if ($distance < $bestDistance) {
                $bestDistance = $distance;
                $best = [$r, $c];
            }
        }

        return $best;
    }

    /**
     * @param  list<list<int>>  $grid
     * @return array<int, array<int, int>>
     */
    private function neighbourMean(array $grid, int $cells, int $row, int $col): float
    {
        $sum = 0;
        $count = 0;
        $radius = max(1, intdiv($cells, 3));

        for ($r = max(0, $row - $radius); $r <= min($cells - 1, $row + $radius); $r++) {
            for ($c = max(0, $col - $radius); $c <= min($cells - 1, $col + $radius); $c++) {
                $sum += $grid[$r][$c] ?? 0;
                $count++;
            }
        }

        return $count > 0 ? $sum / $count : 128;
    }

    private function meanLuminance(
        GdImage $image,
        int $x0,
        int $y0,
        int $x1,
        int $y1,
        int $strideX = 1,
        int $strideY = 1,
    ): int {
        $sum = 0;
        $count = 0;

        for ($y = $y0; $y < $y1; $y += max(1, $strideY)) {
            for ($x = $x0; $x < $x1; $x += max(1, $strideX)) {
                $colour = imagecolorat($image, $x, $y);
                $sum += (int) (((($colour >> 16) & 0xFF) * 0.299)
                    + ((($colour >> 8) & 0xFF) * 0.587)
                    + (($colour & 0xFF) * 0.114));
                $count++;
            }
        }

        return $count > 0 ? intdiv($sum, $count) : 0;
    }

    private function open(string $bytes): ?GdImage
    {
        $image = @imagecreatefromstring($bytes);

        return $image instanceof GdImage ? $image : null;
    }
}
