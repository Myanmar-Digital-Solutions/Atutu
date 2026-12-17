<?php

namespace App\Modules\Suite\Models;

use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A list someone set up once instead of retyping every morning.
 *
 * The view stores the question, never the answer: it holds filters and a sort,
 * and the rows come from the live table each time it is opened. A saved view
 * that stored ids would be a report of last week.
 */
class SavedView extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'suite_views';

    protected $fillable = [
        'workspace_id',
        'app',
        'subject_type',
        'name',
        'filters',
        'sort_by',
        'sort_dir',
        'is_shared',
        'owner_member_id',
    ];

    protected function casts(): array
    {
        return [
            'filters' => 'array',
            'is_shared' => 'boolean',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'owner_member_id');
    }

    /**
     * A private view is the owner's; a shared one belongs to the workspace.
     */
    public function visibleTo(SuiteMember $member): bool
    {
        return $this->is_shared
            || (int) $this->owner_member_id === (int) $member->id
            || $member->atLeast(SuiteMember::ROLE_MANAGER);
    }
}
