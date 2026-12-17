<?php

namespace App\Modules\Desk\Http\Controllers;

use App\Modules\Accounting\Models\Party;
use App\Modules\Accounting\Services\PartyService;
use App\Modules\Desk\Models\Thread;
use App\Modules\Desk\Models\Ticket;
use App\Modules\Desk\Services\TicketService;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Suite\Support\SuitePortal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The form a customer fills in without a seat, and the page they come back to.
 *
 * A stranger is allowed one thing: to start a ticket. Everything a ticket means
 * inside the workspace — its queue, its urgency, who owns it — stays the team's,
 * which is why `priority` is not a field on this form. The reference the form
 * hands back is only half a credential; the other half is the address the
 * writer gave, so a guessed reference opens nothing.
 */
class DeskPortalController extends DeskController
{
    public function __construct(
        private readonly TicketService $tickets,
        private readonly PartyService $parties,
    ) {}

    public function store(Request $request): JsonResponse
    {
        SuitePortal::rejectBots($request);

        $workspace = SuitePortal::workspace($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:160'],
            'email' => ['required', 'email:rfc', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40'],
            'company' => ['nullable', 'string', 'max:160'],
            'subject' => ['required', 'string', 'min:3', 'max:200'],
            'body' => ['required', 'string', 'min:3', 'max:5000'],
        ]);

        $ticket = BusinessSchema::transaction(fn (): Ticket => $this->tickets->save(
            $workspace,
            [
                'subject' => $validated['subject'],
                'description' => $validated['body'],
                'party_id' => $this->contact($workspace, $validated)->id,
                'channel' => Ticket::CHANNEL_PORTAL,
            ],
            null,
            null,
        ));

        return response()->json([
            'received' => true,
            'reference' => $ticket->number,
            'subject' => $ticket->subject,
            'status' => $ticket->status,
            'opened_at' => $ticket->created_at?->toIso8601String(),
            'note' => 'Quote the reference with the address you wrote from to follow this ticket.',
        ], 201);
    }

    /**
     * Where is my ticket — answered only to the address that filed it.
     *
     * The `{workspace}` segment belongs to the door rather than to this method,
     * so the reference is read off the route instead of a positional argument.
     */
    public function show(Request $request): JsonResponse
    {
        $row = $this->claimed($request);

        return response()->json([
            'ticket' => $this->present($row),
            'replies' => $row->threads()
                ->where('kind', Thread::KIND_REPLY)
                ->orderBy('id')
                ->get()
                ->map(static fn (Thread $thread): array => [
                    'id' => (int) $thread->id,
                    'body' => $thread->body,
                    'written_at' => $thread->created_at?->toIso8601String(),
                ])
                ->values()
                ->all(),
        ]);
    }

    /**
     * The customer's verdict on the answer, from the same page they read it on.
     *
     * The credential is the same half-and-half one — reference and address — so a
     * stranger cannot grade a ticket that is not theirs, and a ticket still being
     * worked has nothing to grade yet.
     */
    public function rate(Request $request): JsonResponse
    {
        SuitePortal::rejectBots($request);

        $row = $this->claimed($request);

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'between:'.Ticket::SATISFACTION_MIN.','.Ticket::SATISFACTION_MAX],
            'comment' => ['nullable', 'string', 'max:500'],
        ]);

        $rated = $this->tickets->rate($row, $validated);

        return response()->json([
            'recorded' => true,
            'reference' => $rated->number,
            'rating' => (int) $rated->satisfaction_rating,
            'note' => 'Thank you — the desk reads this with the ticket it is about.',
        ]);
    }

    /**
     * The ticket this reference and address together entitle the caller to see.
     *
     * The `{workspace}` segment belongs to the door rather than to this method,
     * so the reference is read off the route instead of a positional argument.
     */
    private function claimed(Request $request): Ticket
    {
        $workspace = SuitePortal::workspace($request);

        $validated = $request->validate([
            'email' => ['required', 'email:rfc', 'max:160'],
        ]);

        $row = Ticket::query()
            ->with('party')
            ->where('workspace_id', $workspace->id)
            ->where('number', (string) $request->route('ticket'))
            ->first();

        // A wrong reference and a wrong address give the same answer, so this page
        // cannot be used to ask whether a reference exists.
        abort_if(
            $row === null || ! self::sameAddress((string) $row->party?->email, (string) $validated['email']),
            404,
            'No ticket answers to that reference and address.',
        );

        return $row;
    }

    /**
     * The writer becomes a contact of this workspace, or is found among them.
     *
     * One address is one person: the suite keeps a single contact book, so the
     * ticket a customer files on the web points at the same row their invoice
     * does rather than starting a second one.
     *
     * @param  array<string, mixed>  $validated
     */
    private function contact(SuiteWorkspace $workspace, array $validated): Party
    {
        $email = mb_strtolower(trim((string) $validated['email']));

        // The address itself is ciphertext, so the lookup goes by the index kept
        // beside it.
        $held = Party::query()
            ->where('workspace_id', $workspace->id)
            ->active()
            ->byEmail($email)
            ->orderBy('id')
            ->first();

        return $held ?? $this->parties->save($workspace, [
            'name' => $validated['name'],
            'email' => $email,
            'phone' => $validated['phone'] ?? null,
            'company' => $validated['company'] ?? null,
            'notes' => 'Wrote in through the help portal.',
        ], null, null);
    }

    /**
     * What the customer was told, without the workspace's own working life.
     *
     * @return array<string, mixed>
     */
    private function present(Ticket $ticket): array
    {
        return [
            'reference' => $ticket->number,
            'subject' => $ticket->subject,
            'status' => $ticket->status,
            'opened_at' => $ticket->created_at?->toIso8601String(),
            'answered_at' => $ticket->first_response_at?->toIso8601String(),
            'resolved_at' => $ticket->resolved_at?->toIso8601String(),
            'resolution' => in_array($ticket->status, [Ticket::STATUS_RESOLVED, Ticket::STATUS_CLOSED], true)
                ? $ticket->resolution
                : null,
            // So the page can ask the question once and not again.
            'rated_at' => $ticket->satisfaction_at?->toIso8601String(),
        ];
    }

    /**
     * Addresses are compared as the mail system reads them: one spelling, no case.
     */
    private static function sameAddress(string $held, string $asked): bool
    {
        $held = mb_strtolower(trim($held));

        return $held !== '' && hash_equals($held, mb_strtolower(trim($asked)));
    }
}
