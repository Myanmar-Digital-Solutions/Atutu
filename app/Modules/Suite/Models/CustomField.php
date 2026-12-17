<?php

namespace App\Modules\Suite\Models;

use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A column a shop wished the app had.
 *
 * Values live in their own table rather than in a JSON blob on the record: a
 * report or a filter has to ask "which deals have region = Shan", and that is a
 * question about a column, not about a document.
 */
class CustomField extends Model
{
    public const TYPE_TEXT = 'text';

    public const TYPE_TEXTAREA = 'textarea';

    public const TYPE_NUMBER = 'number';

    public const TYPE_MONEY = 'money';

    public const TYPE_DATE = 'date';

    public const TYPE_BOOL = 'bool';

    public const TYPE_SELECT = 'select';

    public const TYPE_EMAIL = 'email';

    public const TYPE_URL = 'url';

    public const TYPE_PHONE = 'phone';

    public const TYPES = [
        self::TYPE_TEXT,
        self::TYPE_TEXTAREA,
        self::TYPE_NUMBER,
        self::TYPE_MONEY,
        self::TYPE_DATE,
        self::TYPE_BOOL,
        self::TYPE_SELECT,
        self::TYPE_EMAIL,
        self::TYPE_URL,
        self::TYPE_PHONE,
    ];

    /** Longest stored answer; the type decides the shape, this decides the size. */
    public const MAX_VALUE_LENGTH = 2000;

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'suite_custom_fields';

    protected $fillable = [
        'workspace_id',
        'app',
        'subject_type',
        'key',
        'label',
        'type',
        'options',
        'is_required',
        'is_active',
        'position',
    ];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'is_required' => 'boolean',
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function values(): HasMany
    {
        return $this->hasMany(CustomValue::class, 'custom_field_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * A select is only a select if the answer is one of its choices; a blank is
     * always allowed unless the field itself is required.
     */
    public function accepts(?string $value): bool
    {
        if ($value === null || $value === '') {
            return ! $this->is_required;
        }

        if (mb_strlen($value) > self::MAX_VALUE_LENGTH) {
            return false;
        }

        return match ($this->type) {
            self::TYPE_SELECT => in_array($value, array_map(
                static fn ($option): string => (string) (is_array($option) ? ($option['value'] ?? $option['label'] ?? '') : $option),
                (array) $this->options,
            ), true),
            self::TYPE_BOOL => in_array(strtolower($value), ['1', '0', 'true', 'false', 'yes', 'no'], true),
            self::TYPE_NUMBER, self::TYPE_MONEY => is_numeric($value),
            self::TYPE_DATE => strtotime($value) !== false,
            default => true,
        };
    }

    /**
     * @return list<string>
     */
    public function choices(): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn ($option): string => (string) (is_array($option) ? ($option['label'] ?? $option['value'] ?? '') : (string) $option),
            (array) $this->options,
        ), static fn (string $label): bool => $label !== '')));
    }
}
