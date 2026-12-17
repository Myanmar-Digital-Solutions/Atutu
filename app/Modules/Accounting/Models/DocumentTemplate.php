<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The wording a document is sent out in.
 *
 * A template holds nothing a document already answers for itself: no number, no
 * total, no contact. What it holds is the part a merchant retypes every time —
 * the greeting, the note, the terms, the line at the bottom — and the way the
 * printed page is arranged.
 */
class DocumentTemplate extends Model
{
    public const KIND_ANY = 'any';

    public const LAYOUT_CLASSIC = 'classic';

    public const LAYOUT_MODERN = 'modern';

    public const LAYOUT_MINIMAL = 'minimal';

    public const LAYOUTS = [self::LAYOUT_CLASSIC, self::LAYOUT_MODERN, self::LAYOUT_MINIMAL];

    public const PAPER_SIZES = ['a4', 'letter'];

    public const MERGE_FIELDS = [
        'company',
        'contact_name',
        'number',
        'kind',
        'issue_date',
        'due_date',
        'total',
        'balance',
        'reference',
        'notes',
    ];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'accounting_document_templates';

    protected $fillable = [
        'workspace_id',
        'name',
        'kind',
        'subject',
        'greeting',
        'body',
        'terms',
        'footer',
        'layout',
        'paper_size',
        'is_default',
        'is_active',
        'reminder_subject',
        'reminder_body',
        'remind_before',
        'remind_every',
        'reminders_max',
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'remind_before' => 'integer',
            'remind_every' => 'integer',
            'reminders_max' => 'integer',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(DocumentEvent::class, 'template_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class, 'template_id');
    }

    /**
     * A template serves a kind, or every kind. `any` exists because a small shop
     * writes one letter and puts it on the invoice and the estimate alike.
     */
    public function serves(string $kind): bool
    {
        return $this->kind === self::KIND_ANY || $this->kind === $kind;
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeForKind(Builder $query, string $kind): Builder
    {
        return $query->active()->whereIn('kind', [$kind, self::KIND_ANY]);
    }
}
