<?php

namespace App\Modules\DocScan\Http\Controllers;

use App\Modules\DocScan\Http\Resources\DocScanCommentResource;
use App\Modules\DocScan\Http\Resources\DocScanDocumentResource;
use App\Modules\DocScan\Http\Resources\DocScanReviewResource;
use App\Modules\DocScan\Http\Resources\DocScanShareResource;
use App\Modules\DocScan\Models\DocScanComment;
use App\Modules\DocScan\Models\DocScanDocument;
use App\Modules\DocScan\Models\DocScanReview;
use App\Modules\DocScan\Models\DocScanShare;
use App\Modules\DocScan\Support\DocScanQuotas;
use App\Modules\DocScan\Support\DocScanShareService;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Getting a scan to somebody else: a link, a colleague, or a note on page three.
 *
 * Three doors with three different trust levels, which is why they are three endpoints and not
 * one `share` call with a mode. A link is anonymous and revocable and can be forwarded past the
 * member who sent it; an invitation names a member and survives reloads; a comment is what a
 * reviewer leaves behind and is the one thing both of them can produce.
 */
class DocScanCollaborateController extends DocScanBaseController
{
    public function __construct(
        private readonly DocScanShareService $shares,
        private readonly DocScanQuotas $quotas,
    ) {}

    /* ---------------------------------------------------------------- public links */

    /**
     * GET /docscan/documents/{document}/shares
     */
    public function links(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);

        return response()->json([
            'data' => $document->shares()->with('creator')->latest('id')->get()
                ->map(fn (DocScanShare $share): array => (new DocScanShareResource($share))->toArray($request))
                ->values()
                ->all(),
        ]);
    }

    /**
     * POST /docscan/documents/{document}/shares
     *
     * A passcode and a public link are opposite statements about the same document, so the
     * locked one cannot mint the open one. Turning the passcode off is two taps; explaining to
     * a member why their locked deed was readable by URL is not.
     */
    public function createLink(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);
        $this->guardShare($document, $viewer);

        abort_if($document->hasPasscode(), 422, 'Remove the passcode before sharing this scan by link, or invite a member instead.');

        $data = $request->validate([
            'mode' => ['nullable', 'string'],
            'password' => ['nullable', 'string', 'max:72'],
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'max_uses' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'allow_download' => ['nullable', 'boolean'],
            'allow_comment' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);

        $share = $this->shares->link($document, $viewer, $data);

        return response()->json([
            'data' => (new DocScanShareResource($share))->toArray($request),
        ], 201);
    }

    /**
     * DELETE /docscan/shares/{share}
     *
     * Revocation is not deletion: the row stays so the owner can still see how many times the
     * link was opened after the phone was lost.
     */
    public function revokeLink(Request $request, DocScanShare $share): JsonResponse
    {
        $viewer = $this->viewer($request);
        $this->guardShare($share->document, $viewer);

        return response()->json(['data' => (new DocScanShareResource($this->shares->revoke($share)))->toArray($request)]);
    }

    /* ---------------------------------------------------------------- colleagues */

    /**
     * GET /docscan/documents/{document}/reviewers
     */
    public function reviewers(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);

        return response()->json([
            'data' => $document->reviews()->with('reviewer')->latest('id')->get()
                ->map(fn (DocScanReview $review): array => (new DocScanReviewResource($review))->toArray($request))
                ->values()
                ->all(),
            'limit' => $this->collaboratorCeiling($document),
        ]);
    }

    /**
     * GET /docscan/reviews/mine
     *
     * The invitations addressed to the member asking, which no other door reaches: the
     * library's `scope=review` filter only shows scans already accepted, so a pending seat
     * would otherwise be a seat nobody can take or refuse. Each row carries the scan it
     * points at, in the shape the library already knows, so an invite can be opened without
     * a second request — and the passcode on it stays the owner's secret.
     */
    public function mine(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $rows = DocScanReview::query()
            ->where('reviewer_id', $viewer->id)
            ->with(['document.owner', 'inviter'])
            ->latest('id')
            ->limit(50)
            ->get();

        return response()->json([
            'data' => $rows
                ->filter(fn (DocScanReview $review): bool => $review->document !== null)
                ->map(fn (DocScanReview $review): array => [
                    'review' => (new DocScanReviewResource($review))->toArray($request),
                    'document' => (new DocScanDocumentResource(
                        $review->document,
                        ! $this->maySeePages($review->document, $viewer),
                        false,
                    ))->toArray($request),
                ])
                ->values()
                ->all(),
        ]);
    }

    /**
     * POST /docscan/documents/{document}/reviewers
     *
     * Inviting by phone number, because that is how a member thinks of a colleague, and the
     * two handles Atutu accounts actually have are a phone number and an id.
     */
    public function invite(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);
        $this->guardShare($document, $viewer);

        $data = $request->validate([
            'user_id' => ['nullable', 'integer', 'min:1'],
            'phone' => ['nullable', 'string', 'max:24'],
            'role' => ['nullable', 'string'],
        ]);

        abort_if(! isset($data['user_id']) && ! isset($data['phone']), 422, 'Give a phone number or a member id to invite.');

        $review = $this->shares->invite($document, $viewer, $data);

        return response()->json([
            'data' => (new DocScanReviewResource($review->load('reviewer')))->toArray($request),
        ], 201);
    }

    /**
     * PATCH /docscan/reviews/{review}
     *
     * The invited member's own answer. Only they may set it: an owner accepting on somebody's
     * behalf would be granting access that person never agreed to.
     */
    public function respond(Request $request, DocScanReview $review): JsonResponse
    {
        $viewer = $this->viewer($request);

        abort_if((int) $review->reviewer_id !== (int) $viewer->id, 403, 'Only the member invited can answer an invitation.');

        $data = $request->validate(['accept' => ['required', 'boolean']]);

        return response()->json([
            'data' => (new DocScanReviewResource($this->shares->respond($review, $data['accept'])))->toArray($request),
        ]);
    }

    /**
     * DELETE /docscan/reviews/{review}
     *
     * The owner withdraws an invite; the reviewer leaves. Both are the same row disappearing,
     * and neither needs a second endpoint to say so.
     */
    public function removeReviewer(Request $request, DocScanReview $review): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $review->document;

        abort_if(
            (int) $document->user_id !== (int) $viewer->id && (int) $review->reviewer_id !== (int) $viewer->id,
            403,
            'Only the owner of the scan, or the member invited, can end this.',
        );

        $id = (int) $review->id;
        $this->shares->removeReviewer($review);

        return response()->json(['deleted' => true, 'id' => $id]);
    }

    /* ---------------------------------------------------------------- comments */

    /**
     * GET /docscan/documents/{document}/comments
     */
    public function comments(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);

        return response()->json([
            'data' => DocScanComment::query()->where('document_id', $document->id)
                ->with('author')
                ->orderBy('created_at')
                ->get()
                ->map(fn (DocScanComment $comment): array => (new DocScanCommentResource($comment))->toArray($request))
                ->values()
                ->all(),
            'may_comment' => $this->shares->mayComment($document, $viewer),
        ]);
    }

    /**
     * POST /docscan/documents/{document}/comments
     */
    public function addComment(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);

        abort_if(! $this->shares->mayComment($document, $viewer), 403, 'You were not invited to comment on this scan.');

        $data = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
            'page_id' => ['nullable', 'integer', 'min:1'],
            'anchor' => ['nullable'],
        ]);

        $comment = $this->shares->comment($document, $viewer, [
            'body' => $data['body'],
            'page_id' => $data['page_id'] ?? null,
            'anchor' => $this->point($request),
        ]);

        return response()->json(['data' => (new DocScanCommentResource($comment->load('author')))->toArray($request)], 201);
    }

    /**
     * DELETE /docscan/comments/{comment}
     *
     * The author deletes their own note; the owner deletes anything on their document, because
     * a colleague can end up with the last word on a paper otherwise.
     */
    public function removeComment(Request $request, DocScanComment $comment): JsonResponse
    {
        $viewer = $this->viewer($request);

        abort_if(
            (int) $comment->author_id !== (int) $viewer->id
            && (int) $comment->document->user_id !== (int) $viewer->id,
            403,
            'That note is not yours to remove.',
        );

        $id = (int) $comment->id;
        $this->shares->deleteComment($comment);

        return response()->json(['deleted' => true, 'id' => $id]);
    }

    /**
     * Sharing is the owner's act; an editor may leave notes but not hand the document to
     * strangers.
     */
    private function guardShare(DocScanDocument $document, User $viewer): void
    {
        abort_if((int) $document->user_id !== (int) $viewer->id, 403, 'Only the owner of this scan can share it.');
    }

    private function collaboratorCeiling(DocScanDocument $document): int
    {
        return (int) ($this->quotas->limits($document->owner)['collaborators_per_document'] ?? 0);
    }

    /**
     * @return array{x: float, y: float}|null
     */
    private function point(Request $request): ?array
    {
        $anchor = $request->input('anchor');

        if (is_string($anchor)) {
            $anchor = json_decode($anchor, true);
        }

        return is_array($anchor) ? $anchor : null;
    }
}
