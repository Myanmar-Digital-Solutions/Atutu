<?php

namespace App\Modules\Desk\Models;

use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An answer the desk wrote once and reuses.
 *
 * The body is a shape rather than a fixed sentence: `{{customer}}` and friends are
 * filled in from the ticket at the moment the answer is sent, so one template serves
 * every requester. The `uses` tally is not decoration — it is how a shop finds out
 * which answers carry the desk and which are worth rewriting.
 */
class CannedResponse extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'desk_canned_responses';

    protected $fillable = [
        'workspace_id',
        'title',
        'code',
        'body',
        'kind',
        'uses',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'uses' => 'integer',
        ];
    }

    /**
     * The words a template may ask for. Anything else in double braces is left
     * exactly as written, so an answer quoting a template language survives.
     */
    public const TOKENS = [
        'customer',
        'agent',
        'business',
        'ticket',
        'subject',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'created_by');
    }

    /**
     * @param  array<string, string>  $values
     */
    public static function render(string $body, array $values): string
    {
        return preg_replace_callback(
            '/\{\{\s*([a-z_]+)\s*\}\}/i',
            static fn (array $match): string => $values[mb_strtolower($match[1])] ?? $match[0],
            $body,
        ) ?? $body;
    }

    public function scopeSearch(Builder $query, ?string $like): Builder
    {
        return $like === null
            ? $query
            : $query->where(static fn ($q) => $q
                ->where('title', 'like', $like)
                ->orWhere('code', 'like', $like)
                ->orWhere('body', 'like', $like));
    }
}
