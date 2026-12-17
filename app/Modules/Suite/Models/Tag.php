<?php

namespace App\Modules\Suite\Models;

use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A word the workspace chose for itself: `urgent-vpn`, `shan-state`, `reseller`.
 *
 * Tags are per workspace and optionally per app, so a label means one thing to
 * one shop, and a Desk tag cannot clutter a Books filter.
 */
class Tag extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'suite_tags';

    protected $fillable = [
        'workspace_id',
        'app',
        'name',
        'slug',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function taggings(): HasMany
    {
        return $this->hasMany(Tagging::class, 'tag_id');
    }

    /**
     * The slug is how a tag is spelled in a URL and in the uniqueness check, so
     * "Shan State" and "shan-state" are one tag, not two that drift.
     */
    public static function slugFor(string $name): string
    {
        $slug = Str::slug($name);

        // A Burmese-language tag slugs to nothing, so keep its own script rather
        // than hand back an empty string that would collide with every other one.
        if ($slug === '') {
            $slug = Str::lower(trim((string) preg_replace('/\s+/u', '-', $name), '-'));
        }

        return Str::substr($slug, 0, 80);
    }
}
