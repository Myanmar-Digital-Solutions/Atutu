<?php

namespace App\Modules\Desk\Models;

use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry in the conversation a ticket keeps.
 *
 * A reply is what the customer may read; a note is what the team says to
 * itself. The two never mix: a note leaking to a customer is a trust that
 * cannot be re-earned.
 */
class Thread extends Model
{
    public const KIND_REPLY = 'reply';

    public const KIND_NOTE = 'note';

    public const KINDS = [
        self::KIND_REPLY,
        self::KIND_NOTE,
    ];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'desk_threads';

    protected $fillable = [
        'workspace_id',
        'ticket_id',
        'kind',
        'author_member_id',
        'body',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'ticket_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'author_member_id');
    }
}
