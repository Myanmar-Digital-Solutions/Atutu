<?php

namespace App\Modules\HelpCenter\Models;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A shelf in the help centre: questions of one kind live together.
 *
 * Categories are ordered by hand; a category is public when its articles are
 * meant for customers, private when they are written for the team.
 */
class Category extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'help_categories';

    /** @var list<string> */
    protected $fillable = [
        'workspace_id',
        'name',
        'slug',
        'description',
        'position',
        'is_public',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'is_public' => 'boolean',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function articles(): HasMany
    {
        return $this->hasMany(Article::class, 'category_id');
    }
}
