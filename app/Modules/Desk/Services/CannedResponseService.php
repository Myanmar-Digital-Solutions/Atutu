<?php

namespace App\Modules\Desk\Services;

use App\Modules\Desk\Models\CannedResponse;
use App\Modules\Desk\Models\Thread;
use App\Modules\Desk\Models\Ticket;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

/**
 * The answers a desk writes once and the agent who is typing calls up.
 *
 * A template is not a form letter: it holds `{{customer}}` and `{{ticket}}` where
 * the sentence needs the ticket in front of it, and those are filled as the answer
 * is sent, so one template serves every requester. The body is stored exactly as
 * written — the tokens survive on the record, which is what lets the shop fix the
 * template rather than retype two hundred replies.
 */
class CannedResponseService
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function save(
        SuiteWorkspace $workspace,
        array $attributes,
        ?CannedResponse $response = null,
        ?SuiteMember $actor = null,
    ): CannedResponse {
        $fields = $this->fields($workspace, $attributes, $response);

        if ($response !== null) {
            $response->forceFill($fields)->save();

            return $response->fresh();
        }

        $fields['workspace_id'] = $workspace->id;
        $fields['created_by'] = $actor?->id;

        return $this->insert($fields);
    }

    public function remove(CannedResponse $response): void
    {
        $response->delete();
    }

    /**
     * Whose answer this is: the workspace's, or nobody else's.
     */
    public function find(SuiteWorkspace $workspace, mixed $id): ?CannedResponse
    {
        $key = (int) ($id ?? 0);

        return $key <= 0
            ? null
            : CannedResponse::query()->where('workspace_id', $workspace->id)->whereKey($key)->first();
    }

    /**
     * The reply an agent sent, told back as the sentence the customer read.
     *
     * @return array{body: string, response: ?CannedResponse}
     */
    public function expand(SuiteWorkspace $workspace, Ticket $ticket, mixed $responseId, ?SuiteMember $author): array
    {
        $response = $this->find($workspace, $responseId);

        if ($response === null) {
            throw ValidationException::withMessages([
                'canned_response_id' => ['No saved answer with that id in this workspace.'],
            ]);
        }

        $response->increment('uses');

        return [
            'body' => CannedResponse::render($response->body, $this->tokens($ticket, $author)),
            'response' => $response->fresh(),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function tokens(Ticket $ticket, ?SuiteMember $author): array
    {
        return [
            'customer' => (string) ($ticket->party?->name ?? ''),
            'agent' => (string) ($author?->user?->name ?? ''),
            'business' => (string) ($ticket->workspace?->name ?? ''),
            'ticket' => (string) $ticket->number,
            'subject' => (string) $ticket->subject,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function fields(SuiteWorkspace $workspace, array $attributes, ?CannedResponse $response): array
    {
        $title = trim((string) ($this->taken($attributes, 'title', null) ?? $response?->title ?? ''));

        if ($title === '' || mb_strlen($title) > 120) {
            throw ValidationException::withMessages(['title' => ['Name the answer, up to 120 characters.']]);
        }

        // A stated null is the agent taking the shortcut away; only an absent key
        // keeps the code already on file.
        $code = $this->taken($attributes, 'code', $response?->code);
        $code = $code === null ? null : mb_strtoupper(trim((string) $code));

        if ($code !== null && $code === '') {
            $code = null;
        }

        if ($code !== null && (mb_strlen($code) > 24 || preg_match('/^[A-Z0-9][A-Z0-9_-]*$/', $code) !== 1)) {
            throw ValidationException::withMessages([
                'code' => ['A shortcut is up to 24 letters, digits, dashes or underscores, starting with a letter or digit.'],
            ]);
        }

        if ($code !== null && CannedResponse::query()
            ->where('workspace_id', $workspace->id)
            ->where('code', $code)
            ->when($response !== null, fn ($query) => $query->whereKeyNot($response->id))
            ->exists()
        ) {
            throw ValidationException::withMessages([
                'code' => ['Another saved answer is already called '.$code.'.'],
            ]);
        }

        $kind = (string) ($this->taken($attributes, 'kind', null) ?? $response?->kind ?? Thread::KIND_REPLY);

        if (! in_array($kind, Thread::KINDS, true)) {
            throw ValidationException::withMessages(['kind' => ['A saved answer is either a reply or a note.']]);
        }

        $body = trim((string) ($this->taken($attributes, 'body', null) ?? $response?->body ?? ''));

        if ($body === '' || mb_strlen($body) > 10000) {
            throw ValidationException::withMessages(['body' => ['Write the answer, up to 10000 characters.']]);
        }

        return [
            'title' => $title,
            'code' => $code,
            'kind' => $kind,
            'body' => $body,
        ];
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function insert(array $fields): CannedResponse
    {
        try {
            return CannedResponse::query()->create($fields)->fresh();
        } catch (QueryException $exception) {
            // Two agents saving the same shortcut in the same second: the unique
            // index decides, and the loser is told which word is taken.
            if (! self::isDuplicateKey($exception)) {
                throw $exception;
            }

            throw ValidationException::withMessages([
                'code' => ['Another saved answer is already called '.$fields['code'].'.'],
            ]);
        }
    }

    /**
     * Whether the caller spoke about this field at all.
     */
    private function taken(array $attributes, string $key, mixed $fallback): mixed
    {
        return array_key_exists($key, $attributes) ? $attributes[$key] : $fallback;
    }

    private static function isDuplicateKey(QueryException $exception): bool
    {
        $message = $exception->getMessage();

        return str_contains($message, 'UNIQUE constraint failed')
            || str_contains($message, 'Duplicate entry')
            || str_contains($message, 'SQLSTATE[23000]');
    }
}
