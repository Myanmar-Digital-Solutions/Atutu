<?php

namespace App\Modules\EBooks\Models;

use App\Modules\Shop\Models\Product;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How a member likes their page set. The global row (no product) is what every book opens
 * with; a row carrying a product is the exception a reader makes for one dense title —
 * Myanmar text at 18px is comfortable for a novel and hopeless for a cartoon.
 *
 * Sizes are stored in whole numbers, not CSS strings, so the web reader and the phone agree
 * on what "large" means without either one parsing the other's stylesheet.
 */
class EBookReaderSetting extends Model
{
    public const THEMES = ['light', 'sepia', 'night', 'system'];

    public const FONTS = ['myanmar', 'serif', 'sans', 'mono'];

    public const PAGE_TURNS = ['tap', 'swipe'];

    public const MIN_FONT_SIZE = 12;

    public const MAX_FONT_SIZE = 44;

    protected $table = 'ebook_reader_settings';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'product_id',
        'theme',
        'font_family',
        'font_size',
        'line_height',
        'margin',
        'page_turn',
        'show_page_numbers',
        'keep_awake',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'font_size' => 'integer',
            'line_height' => 'integer',
            'margin' => 'integer',
            'show_page_numbers' => 'boolean',
            'keep_awake' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'theme' => 'system',
            'font_family' => 'myanmar',
            'font_size' => 18,
            'line_height' => 150,
            'margin' => 16,
            'page_turn' => 'tap',
            'show_page_numbers' => true,
            'keep_awake' => false,
        ];
    }

    /**
     * Clamped rather than rejected: a slider that sends 151 is a rounding artifact, not a
     * validation failure worth an error toast in the middle of reading.
     *
     * `$base` says whose page set an omitted knob falls back to. A per-title write passes the
     * settings the reader is actually using so choosing sepia for one dense cartoon cannot
     * quietly reset their font size and page-turn gesture for that book.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $base
     * @return array<string, mixed>
     */
    public static function clamp(array $input, ?array $base = null): array
    {
        $defaults = $base === null ? self::defaults() : array_merge(self::defaults(), array_intersect_key($base, self::defaults()));

        return [
            'theme' => in_array($input['theme'] ?? '', self::THEMES, true) ? $input['theme'] : $defaults['theme'],
            'font_family' => in_array($input['font_family'] ?? '', self::FONTS, true) ? $input['font_family'] : $defaults['font_family'],
            'font_size' => (int) min(self::MAX_FONT_SIZE, max(self::MIN_FONT_SIZE, (int) ($input['font_size'] ?? $defaults['font_size']))),
            'line_height' => (int) min(260, max(100, (int) ($input['line_height'] ?? $defaults['line_height']))),
            'margin' => (int) min(64, max(0, (int) ($input['margin'] ?? $defaults['margin']))),
            'page_turn' => in_array($input['page_turn'] ?? '', self::PAGE_TURNS, true) ? $input['page_turn'] : $defaults['page_turn'],
            'show_page_numbers' => (bool) ($input['show_page_numbers'] ?? $defaults['show_page_numbers']),
            'keep_awake' => (bool) ($input['keep_awake'] ?? $defaults['keep_awake']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return [
            'product_id' => $this->product_id === null ? null : (int) $this->product_id,
            'theme' => $this->theme,
            'font_family' => $this->font_family,
            'font_size' => (int) $this->font_size,
            'line_height' => (int) $this->line_height,
            'margin' => (int) $this->margin,
            'page_turn' => $this->page_turn,
            'show_page_numbers' => (bool) $this->show_page_numbers,
            'keep_awake' => (bool) $this->keep_awake,
            'updated_at' => optional($this->updated_at)->toIso8601String(),
        ];
    }
}
