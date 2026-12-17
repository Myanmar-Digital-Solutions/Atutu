<?php

namespace App\Modules\Assistant\Models;

use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use App\Modules\Suite\Models\SuiteMember;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One question and the answer the guide gave for it.
 *
 * The payload is the structured answer — title, figures, the rule behind them,
 * the destinations it pointed at — and not rendered text, so a later reader sees
 * yesterday's numbers in today's shell. Doors in particular are re-resolved when
 * a transcript is rendered: a plan that lapsed or a seat that changed role must
 * not leave a clickable link behind.
 */
class AssistantTurn extends Model
{
    use BelongsToWorkspace;

    public const KIND_TASK = 'task';

    public const KIND_DEFINITION = 'definition';

    public const KIND_DATA = 'data';

    public const KIND_CAPABILITIES = 'capabilities';

    protected $table = 'assistant_turns';

    protected $fillable = ['thread_id', 'member_id', 'question', 'kind', 'entry_key', 'payload'];

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }

    public function thread(): BelongsTo
    {
        return $this->belongsTo(AssistantThread::class, 'thread_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'member_id');
    }
}
