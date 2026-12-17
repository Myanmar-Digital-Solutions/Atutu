<?php

namespace App\Modules\Assistant\Models;

use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use App\Modules\Suite\Models\SuiteMember;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One seat's running conversation with the built-in guide.
 *
 * A thread is scoped to the workspace and to the person who asked, because the
 * answers carry figures that seat is allowed to see; a colleague on another seat
 * gets their own transcript rather than a shared one that would have to be
 * filtered every time it is read.
 */
class AssistantThread extends Model
{
    use BelongsToWorkspace;

    protected $table = 'assistant_threads';

    protected $fillable = ['member_id', 'title'];

    public function turns(): HasMany
    {
        return $this->hasMany(AssistantTurn::class, 'thread_id')->orderBy('id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'member_id');
    }

    /**
     * The first question is the only title the guide has to offer.
     */
    public static function titleFor(string $question): string
    {
        return mb_substr(trim($question), 0, 90);
    }
}
