<?php

namespace App\Modules\Suite\Models;

use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The line between a tag and the record wearing it.
 */
class Tagging extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'suite_taggings';

    protected $fillable = [
        'workspace_id',
        'tag_id',
        'subject_type',
        'subject_id',
        'tagged_by_member_id',
    ];

    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function tag(): BelongsTo
    {
        return $this->belongsTo(Tag::class, 'tag_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'tagged_by_member_id');
    }
}
