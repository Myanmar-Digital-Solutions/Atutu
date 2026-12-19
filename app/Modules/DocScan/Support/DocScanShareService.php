<?php

namespace App\Modules\DocScan\Support;

use App\Modules\DocScan\Models\DocScanComment;
use App\Modules\DocScan\Models\DocScanDocument;
use App\Modules\DocScan\Models\DocScanReview;
use App\Modules\DocScan\Models\DocScanShare;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Who may see a scan, and through what.
 *
 * Two doors, deliberately different. A share link is anonymous and revocable and carries
 * its own password — the thing you paste into a messenger, which is why it is unguessable,
 * time-boxed and use-capped. A review names a person: it puts the document inside their own
 * library and lets them leave a comment pinned to a spot on page three.
 *
 * A link never inherits the document's passcode. CamScanner sells "password protected
 * document link" as a separate feature for the same reason — the member forwarding a scan
 * to a bank cannot know whether the bank will type a code, so the link's own password is
 * what guards that copy, and the doc's passcode still guards the original.
 */
class DocScanShareService
{
    public function __construct(
        private readonly DocScanQuotas $quotas,
        private readonly DocScanNotifier $notifier,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function link(DocScanDocument $document, User $creator, array $input = []): DocScanShare
    {
        $limits = $this->quotas->limits($document->owner);
        $ceiling = (int) ($limits['share_links_per_document'] ?: 1);

        if ($document->activeShares()->count() >= $ceiling) {
            throw ValidationException::withMessages([
                'share' => 'This document already has '.$ceiling.' live '.$this->quotas->ceilingName('share_links_per_document').'. Revoke one first.',
            ]);
        }

        $password = trim((string) ($input['password'] ?? ''));

        if ($password !== '' && ! $limits['passcode']) {
            throw ValidationException::withMessages([
                'password' => 'Password-protected links are part of the premium scanner.',
            ]);
        }

        $defaultDays = (int) config('atutu.docscan.share.default_days', 14);
        $maxDays = (int) config('atutu.docscan.share.max_days', 180);
        $days = (int) ($input['days'] ?? $defaultDays);

        return DocScanShare::create([
            'document_id' => $document->id,
            'created_by' => $creator->id,
            // The token is the whole authentication for an anonymous reader, so it is
            // generated at the length the unique index allows and never derived from
            // anything guessable about the document.
            'token' => $this->token(),
            'mode' => in_array($input['mode'] ?? '', DocScanShare::MODES, true) ? (string) $input['mode'] : DocScanShare::MODE_VIEW,
            'password_hash' => $password !== '' ? Hash::make($password) : null,
            'allow_download' => (bool) ($input['allow_download'] ?? true),
            'allow_comment' => (bool) ($input['allow_comment'] ?? false),
            'expires_at' => now()->addDays(max(1, min($maxDays, $days))),
            'max_uses' => (int) ($input['max_uses'] ?? 0) > 0 ? (int) $input['max_uses'] : null,
            'note' => Str::limit(trim((string) ($input['note'] ?? '')), 200, '') ?: null,
        ]);
    }

    public function revoke(DocScanShare $share): DocScanShare
    {
        $share->forceFill(['revoked_at' => $share->revoked_at ?? now()])->save();

        return $share;
    }

    /**
     * The share a reader is allowed through, or the reason they are not.
     *
     * @throws ValidationException when the door is shut
     */
    public function open(string $token, ?string $password = null): DocScanShare
    {
        $share = DocScanShare::query()->with('document.owner')->where('token', $token)->first();

        if ($share === null) {
            throw ValidationException::withMessages(['link' => 'This link does not exist any more.']);
        }

        if (! $share->isOpen()) {
            throw ValidationException::withMessages(['link' => $share->closedReason()]);
        }

        if ($share->requiresPassword() && ! $share->checkPassword($password)) {
            $tries = (int) $share->uses + 1;
            $max = (int) config('atutu.docscan.share.max_password_attempts', 5);

            // A wrong password burns one of the link's uses, so a brute force against a
            // public URL dies on the use cap rather than running forever. Nothing is
            // stored about the attempt itself: the link is the only record.
            $share->forceFill([
                'uses' => $tries,
                'max_uses' => $tries >= $max ? $tries : $share->max_uses,
                'last_seen_at' => now(),
            ])->save();

            throw ValidationException::withMessages([
                'password' => $tries >= $max
                    ? 'Too many tries. This link is closed.'
                    : 'That password is not right.',
            ]);
        }

        return $share;
    }

    /**
     * One read counted, so the owner can see whether a link was actually used.
     */
    public function touched(DocScanShare $share): void
    {
        $share->forceFill(['uses' => (int) $share->uses + 1, 'last_seen_at' => now()])->save();
    }

    /* ---------------------------------------------------------------- reviewable */

    /**
     * Invite a member by phone number or user id — the same two handles Atutu knows people by.
     *
     * @param  array<string, mixed>  $input
     */
    public function invite(DocScanDocument $document, User $inviter, array $input): DocScanReview
    {
        $role = in_array($input['role'] ?? '', DocScanReview::ROLES, true) ? (string) $input['role'] : DocScanReview::ROLE_COMMENT;
        $reviewer = $this->findUser($document, $inviter, $input);

        $review = DocScanReview::query()->firstOrNew([
            'document_id' => $document->id,
            'reviewer_id' => $reviewer->id,
        ]);

        $review->forceFill([
            'invited_by' => $inviter->id,
            'role' => $role,
            // Someone already accepted keeps their standing; a re-invite changes the role
            // without silently revoking access they were granted.
            'state' => $review->exists && $review->state === DocScanReview::STATE_ACCEPTED
                ? DocScanReview::STATE_ACCEPTED
                : DocScanReview::STATE_INVITED,
        ])->save();

        $this->notifier->invited($document, $inviter, $review);

        return $review;
    }

    public function respond(DocScanReview $review, bool $accept): DocScanReview
    {
        $review->forceFill([
            'state' => $accept ? DocScanReview::STATE_ACCEPTED : DocScanReview::STATE_DECLINED,
            'responded_at' => now(),
        ])->save();

        return $review;
    }

    public function removeReviewer(DocScanReview $review): void
    {
        $review->delete();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function findUser(DocScanDocument $document, User $inviter, array $input): User
    {
        $limits = $this->quotas->limits($document->owner);
        $ceiling = (int) ($limits['collaborators_per_document'] ?: 1);

        // Anyone already invited or reviewing occupies a seat, so re-invisting an existing
        // reviewer never fails on the cap — otherwise a role change would look like a
        // member being thrown out of a document they are already in.
        $holding = $document->reviews()->whereNot('state', DocScanReview::STATE_DECLINED)->count();

        if (! $document->reviews()->where('reviewer_id', $inviter->id)->exists() && $holding >= $ceiling) {
            throw ValidationException::withMessages([
                'reviewer' => 'One document takes up to '.$ceiling.' '.$this->quotas->ceilingName('collaborators_per_document').'.',
            ]);
        }

        $id = (int) ($input['user_id'] ?? 0);
        $phone = trim((string) ($input['phone'] ?? ''));

        // `phone` is an EncryptedPhone column, so an equality test against it compares
        // ciphertext and finds nobody; the blind index is the only way to look a member up
        // from the number a caller types.
        $reviewer = $id > 0
            ? User::query()->whereKey($id)->first()
            : ($phone !== '' ? User::query()->byPhone($phone)->first() : null);

        if ($reviewer === null) {
            throw ValidationException::withMessages([
                'reviewer' => 'No Atutu member was found to invite. They need an account to comment on a scan.',
            ]);
        }

        if ($reviewer->id === $document->user_id) {
            throw ValidationException::withMessages(['reviewer' => 'That document is already yours.']);
        }

        return $reviewer;
    }

    /* ------------------------------------------------------------------ comments */

    /**
     * A comment, optionally pinned to a point on a page in that page's 0..1 space.
     *
     * @param  array<string, mixed>  $input
     */
    public function comment(DocScanDocument $document, User $author, array $input): DocScanComment
    {
        $body = trim((string) ($input['body'] ?? ''));

        if ($body === '') {
            throw ValidationException::withMessages(['body' => 'Write something first.']);
        }

        $page = isset($input['page_id']) && $input['page_id']
            ? $document->pages()->whereKey($input['page_id'])->firstOrFail()
            : null;

        $comment = DocScanComment::create([
            'document_id' => $document->id,
            'page_id' => $page?->id,
            'author_id' => $author->id,
            'body' => Str::limit($body, 2000, ''),
            'anchor' => $this->anchor($input['anchor'] ?? null),
        ]);

        $this->notifier->commented($document, $author, $comment);

        return $comment;
    }

    public function deleteComment(DocScanComment $comment): void
    {
        $comment->delete();
    }

    /**
     * @param  array{role: string, accepted: bool}  $access
     */
    public function mayComment(DocScanDocument $document, User $viewer): bool
    {
        if ($document->user_id === $viewer->id) {
            return true;
        }

        $review = $document->reviews()->where('reviewer_id', $viewer->id)->first();

        return $review?->mayComment() ?? false;
    }

    private function token(): string
    {
        // `token_bytes` is a count of random bytes, and the column is 40 characters, so the
        // hex form is clamped to what the unique index can actually hold. This string is the
        // whole authentication for an anonymous reader: half of it would be 72 bits.
        $bytes = min(20, max(8, (int) config('atutu.docscan.share.token_bytes', 18)));

        do {
            $token = Str::upper(bin2hex(random_bytes($bytes)));
        } while (DocScanShare::query()->where('token', $token)->exists());

        return $token;
    }

    /**
     * @return array{x: float, y: float}|null
     */
    private function anchor(mixed $anchor): ?array
    {
        if (! is_array($anchor)) {
            return null;
        }

        return [
            'x' => round(min(1.0, max(0.0, (float) ($anchor['x'] ?? 0))), 4),
            'y' => round(min(1.0, max(0.0, (float) ($anchor['y'] ?? 0))), 4),
        ];
    }
}
