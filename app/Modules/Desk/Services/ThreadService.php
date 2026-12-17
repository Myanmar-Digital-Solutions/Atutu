<?php

namespace App\Modules\Desk\Services;

use App\Modules\Desk\Models\Thread;
use App\Modules\Desk\Models\Ticket;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Validation\ValidationException;

/**
 * The conversation a ticket keeps.
 *
 * A reply is what the customer may read and it starts the response clock; a
 * note is what the team says to itself and the customer never sees one. The
 * first reply is recorded on the ticket, because how long a customer waited is
 * a number the merchant will ask for.
 */
class ThreadService
{
    public function add(SuiteWorkspace $workspace, Ticket $ticket, array $attributes, ?SuiteMember $author = null): Thread
    {
        $kind = (string) ($attributes['kind'] ?? Thread::KIND_REPLY);

        if (! in_array($kind, Thread::KINDS, true)) {
            throw ValidationException::withMessages(['kind' => ['A thread entry is a reply or a note.']]);
        }

        $body = trim((string) ($attributes['body'] ?? ''));

        if ($body === '' || mb_strlen($body) > 10000) {
            throw ValidationException::withMessages(['body' => ['Write something, up to 10000 characters.']]);
        }

        if ($ticket->isClosed()) {
            throw ValidationException::withMessages(['ticket' => ['That ticket is closed. Reopen it first.']]);
        }

        return BusinessSchema::transaction(function () use ($workspace, $ticket, $kind, $body, $author): Thread {
            $thread = Thread::query()->create([
                'workspace_id' => $workspace->id,
                'ticket_id' => $ticket->id,
                'kind' => $kind,
                'author_member_id' => $author?->id,
                'body' => $body,
            ]);

            if ($kind === Thread::KIND_REPLY && $ticket->first_response_at === null) {
                $ticket->forceFill(['first_response_at' => now()])->save();
            }

            return $thread->fresh()->load('author.user');
        });
    }
}
