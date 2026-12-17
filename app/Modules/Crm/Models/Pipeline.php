<?php

namespace App\Modules\Crm\Models;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The route a deal travels, and the stages that make it up.
 *
 * A workspace starts with one default pipeline; a second is for a business that
 * genuinely sells two ways, not for tidying up the first.
 */
class Pipeline extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'crm_pipelines';

    protected $fillable = [
        'workspace_id',
        'name',
        'description',
        'is_default',
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function stages(): HasMany
    {
        return $this->hasMany(Stage::class, 'pipeline_id')->orderBy('position');
    }

    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class, 'pipeline_id');
    }
}
