<?php

namespace App\Modules\DocScan\Support;

use App\Modules\Integrations\Ai\Contracts\AiClient;
use App\Modules\Integrations\Ai\Contracts\AiVisionClient;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What the words on a page are, via whichever AI provider this deployment configured.
 *
 * There is no OCR engine in this project — no tesseract, no cloud-specific SDK — so the
 * reading is done by the same vision gateway the market-price scanner uses. That is an
 * honest trade rather than a shortcut: a vision model reads a handwritten Burmese bill
 * better than tesseract ever did, but it costs a request and it will happily describe a
 * page it cannot see. Both of those shape this class.
 *
 * So the outcome is always one of four states, and only the first two carry text:
 * `ok` and `empty` come from a model that actually looked, `unavailable` means this
 * deployment has no vision-capable provider (a normal configuration, not an error), and
 * `failed` means the provider was reached and could not deliver. Nothing here invents a
 * transcription, and nothing here tells the member their page has text when the model
 * never ran — because a scan whose OCR silently returned an empty string reads as
 * "your document is blank", which is the one wrong answer a scanner must not give.
 */
class OcrService
{
    public const OK = 'ok';

    public const EMPTY = 'empty';

    public const UNAVAILABLE = 'unavailable';

    public const FAILED = 'failed';

    /** Boxes beyond this are noise; a page of prose does not have a thousand blocks. */
    private const MAX_BLOCKS = 400;

    /** A model that returns a novel has misread the task, so the text is cut, not stored whole. */
    private const MAX_CHARS = 60000;

    /** @var array<string, string> */
    private const LANGUAGES = [
        'my' => 'Burmese (Myanmar)',
        'en' => 'English',
        'my+en' => 'Burmese (Myanmar) and English',
    ];

    public function __construct(private readonly AiClient $ai) {}

    /**
     * Whether anyone can extract text at all right now.
     *
     * @return array{available: bool, reason: string|null}
     */
    public function availability(): array
    {
        if (! (bool) config('atutu.docscan.ocr_enabled', true)) {
            return ['available' => false, 'reason' => 'Text extraction is switched off in this deployment.'];
        }

        if (! $this->vision() instanceof AiVisionClient) {
            return ['available' => false, 'reason' => 'The AI provider in Settings > Integrations cannot read images. Choose a vision-capable one to enable text extraction.'];
        }

        return ['available' => true, 'reason' => null];
    }

    /**
     * Read one page.
     *
     * Blocks are returned in the page's own 0..1 space so the viewer can highlight a
     * word the member tapped without knowing the pixel size the model was shown. Pass the
     * page's pixel size and a model that answers in pixels instead of fractions is
     * converted correctly rather than assumed square.
     *
     * @return array{status: string, text: string, blocks: list<array{text: string, x: float, y: float, w: float, h: float, confidence: float}>, confidence: float|null, language: string, reason: string|null, engine: string}
     */
    public function read(string $bytes, string $mime = 'image/jpeg', ?string $lang = null, ?int $width = null, ?int $height = null): array
    {
        $language = $this->language($lang);

        $availability = $this->availability();

        if (! $availability['available']) {
            return $this->result(self::UNAVAILABLE, '', [], null, $language, $availability['reason']);
        }

        /** @var AiVisionClient $vision */
        $vision = $this->vision();

        try {
            $answer = $vision->generateJsonFromImage($this->prompt($language), $bytes, $mime);
        } catch (Throwable $error) {
            Log::warning('DocScan text extraction failed', [
                'driver' => $this->ai->driverName(),
                'error' => $error->getMessage(),
            ]);

            return $this->result(
                self::FAILED, '', [], null, $language,
                'Text extraction could not reach the service just now. Try again in a moment.'
            );
        }

        $blocks = $this->blocks(Arr::get($answer, 'blocks', []), $width, $height);
        $text = $this->text($answer, $blocks);

        if ($text === '') {
            // A refusal and an empty page look the same in the payload, so the model's own
            // note decides which message the member reads.
            $note = trim((string) Arr::get($answer, 'note', ''));

            return $this->result(
                self::EMPTY, '', [], null, $language,
                $note === '' ? null : mb_substr($note, 0, 400)
            );
        }

        return $this->result(
            self::OK, $text, $blocks, $this->confidence($blocks), $language, null
        );
    }

    public function languages(): array
    {
        return array_keys(self::LANGUAGES);
    }

    /**
     * @return list<string>
     */
    public static function languageKeys(): array
    {
        return array_keys(self::LANGUAGES);
    }

    public function labelFor(?string $lang): string
    {
        return self::LANGUAGES[$this->language($lang)] ?? $this->language($lang);
    }

    private function language(?string $lang): string
    {
        $value = strtolower(trim((string) $lang));

        return isset(self::LANGUAGES[$value]) ? $value : (string) config('atutu.docscan.ocr_lang', 'my+en');
    }

    private function vision(): ?AiVisionClient
    {
        return $this->ai instanceof AiVisionClient && $this->ai->supportsVision() ? $this->ai : null;
    }

    private function prompt(string $language): string
    {
        $names = self::LANGUAGES[$language];

        return <<<PROMPT
        Transcribe the text printed or handwritten on this document image.
        The document is in {$names}. Preserve the original script exactly — do not translate, transliterate, or tidy spelling.
        Report every text block with its position as a fraction of the image width and height (0 to 1), where x,y is the top-left corner.

        Answer with JSON only, shaped exactly like:
        {"language":"my","blocks":[{"text":"line as written","x":0.08,"y":0.12,"w":0.6,"h":0.03,"confidence":0.9}],"full_text":"all blocks joined by newlines in reading order","note":"short reason if the image is unreadable, else empty string"}

        Rules: transcribe only characters you can actually see. If the page has no text, return an empty blocks array, an empty full_text, and say why in note. Never guess a number, a name, or an ID from context.
        PROMPT;
    }

    /**
     * Model output, forced into the shape the viewer reads.
     *
     * @param  mixed  $raw
     * @return list<array{text: string, x: float, y: float, w: float, h: float, confidence: float}>
     */
    private function blocks(mixed $raw, ?int $pageWidth, ?int $pageHeight): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $blocks = [];

        foreach (array_slice(array_values($raw), 0, self::MAX_BLOCKS) as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $text = rtrim((string) ($entry['text'] ?? ''));

            if ($text === '') {
                continue;
            }

            // A box is only useful if it is a box: anything outside 0..1 is a model
            // reporting pixels, so it is converted against the page it was looking at.
            [$x, $y, $w, $h] = $this->box($entry, $pageWidth, $pageHeight);

            $blocks[] = [
                'text' => $text,
                'x' => $x,
                'y' => $y,
                'w' => $w,
                'h' => $h,
                'confidence' => round(min(1.0, max(0.0, (float) ($entry['confidence'] ?? 0.75))), 2),
            ];
        }

        return $blocks;
    }

    /**
     * A box in fractions, whatever units the model chose.
     *
     * @param  array<string, mixed>  $entry
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    private function box(array $entry, ?int $pageWidth, ?int $pageHeight): array
    {
        $x = (float) ($entry['x'] ?? 0);
        $y = (float) ($entry['y'] ?? 0);
        $w = (float) ($entry['w'] ?? $entry['width'] ?? 0);
        $h = (float) ($entry['h'] ?? $entry['height'] ?? 0);

        if (max($x + $w, $y + $h) > 1.5) {
            // Pixels. With the page size this is arithmetic; without it the only honest
            // move is to assume a square frame, which keeps the box on the page instead
            // of dropping the reading over a unit the caller never gave.
            $sx = $pageWidth !== null && $pageWidth > 0 ? (float) $pageWidth : max(1.0, $x + $w);
            $sy = $pageHeight !== null && $pageHeight > 0 ? (float) $pageHeight : max(1.0, $y + $h);
            $x /= $sx;
            $y /= $sy;
            $w /= $sx;
            $h /= $sy;
        }

        return [
            max(0.0, min(1.0, $x)),
            max(0.0, min(1.0, $y)),
            max(0.0, min(1.0, $w)),
            max(0.0, min(1.0, $h)),
        ];
    }

    /**
     * @param  list<array{text: string, x: float, y: float, w: float, h: float, confidence: float}>  $blocks
     */
    private function text(array $answer, array $blocks): string
    {
        $whole = trim((string) Arr::get($answer, 'full_text', ''));

        if ($whole === '') {
            $whole = implode("\n", array_column($blocks, 'text'));
        }

        return mb_substr($whole, 0, self::MAX_CHARS);
    }

    /**
     * @param  list<array{text: string, x: float, y: float, w: float, h: float, confidence: float}>  $blocks
     */
    private function confidence(array $blocks): ?float
    {
        if ($blocks === []) {
            return null;
        }

        $weighted = 0.0;
        $area = 0.0;

        foreach ($blocks as $block) {
            $weight = max(0.0001, $block['w'] * $block['h']);
            $weighted += $block['confidence'] * $weight;
            $area += $weight;
        }

        return $area > 0 ? round($weighted / $area, 2) : null;
    }

    /**
     * @param  list<array{text: string, x: float, y: float, w: float, h: float, confidence: float}>  $blocks
     * @return array{status: string, text: string, blocks: list<array{text: string, x: float, y: float, w: float, h: float, confidence: float}>, confidence: float|null, language: string, reason: string|null, engine: string}
     */
    private function result(string $status, string $text, array $blocks, ?float $confidence, string $language, ?string $reason): array
    {
        return [
            'status' => $status,
            'text' => $text,
            'blocks' => $blocks,
            'confidence' => $confidence,
            'language' => $language,
            'reason' => $reason,
            'engine' => $status === self::UNAVAILABLE ? 'none' : $this->ai->driverName(),
        ];
    }
}
