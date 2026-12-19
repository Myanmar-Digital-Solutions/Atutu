<?php

namespace App\Modules\DocScan\Http\Controllers;

use App\Modules\DocScan\Models\DocScanDocument;
use App\Modules\DocScan\Models\DocScanPage;
use App\Modules\DocScan\Models\DocScanReview;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * The door every authenticated scanner route walks through.
 *
 * Two rules live here because every endpoint needs them and an endpoint that forgets one
 * leaks somebody's identity document:
 *
 * — a document is visible to its owner and to a reviewer who *accepted* the invite. Anyone
 *   else gets 404 rather than 403, because confirming that document id 812 exists is itself
 *   a disclosure about a stranger's paperwork.
 *
 * — pages are bytes. A passcode-locked document withholds them from everybody, including
 *   its owner, until the code is typed; the typing is remembered per member for a short
 *   window in the cache rather than in a column, so an unattended phone stops being able to
 *   read the deed again a few minutes after it was put down.
 */
abstract class DocScanBaseController extends Controller
{
    /**
     * The document the caller is allowed to see, or a 404 that reveals nothing.
     */
    protected function document(Request $request, ?User $viewer = null): DocScanDocument
    {
        $viewer ??= $this->viewer($request);
        $id = (int) $request->route('document');

        $document = DocScanDocument::query()
            ->with(['owner', 'pages', 'reviews', 'folder'])
            ->whereKey($id)
            ->first();

        abort_if($document === null, 404, 'That scan is not in your library.');
        abort_if(! $this->canSee($document, $viewer), 404, 'That scan is not in your library.');

        return $document;
    }

    /**
     * A page of a document the caller may see.
     */
    protected function page(Request $request, ?User $viewer = null): DocScanPage
    {
        $document = $this->document($request, $viewer);
        $page = $document->pages->firstWhere('id', (int) $request->route('page'));

        abort_if($page === null, 404, 'That page is not in this scan.');

        return $page;
    }

    /**
     * Writes are the owner's, except for a reviewer invited to edit.
     */
    protected function guardWrite(DocScanDocument $document, User $viewer): void
    {
        if ((int) $document->user_id === (int) $viewer->id) {
            return;
        }

        $review = DocScanReview::query()
            ->where('document_id', $document->id)
            ->where('reviewer_id', $viewer->id)
            ->first();

        abort_if($review === null || ! $review->accepted() || ! $review->mayEdit(), 403,
            'You were invited to read this scan, not to change it.');
    }

    /**
     * Deleting is not writing. A reviewer invited to edit may correct page three, but the paper
     * leaves the library only by the hand of the member whose paper it is.
     */
    protected function guardOwner(DocScanDocument $document, User $viewer): void
    {
        abort_if((int) $document->user_id !== (int) $viewer->id, 403, 'Only the owner of this scan can delete it.');
    }

    protected function viewer(Request $request): User
    {
        $viewer = $request->user();

        abort_if($viewer === null, 401, 'A signed-in member is needed for the scanner.');

        return $viewer;
    }

    /**
     * Whether this member is in the document's own library view at all.
     */
    protected function canSee(DocScanDocument $document, User $viewer): bool
    {
        if ((int) $document->user_id === (int) $viewer->id) {
            return true;
        }

        return $document->reviews
            ->first(fn (DocScanReview $review): bool => (int) $review->reviewer_id === (int) $viewer->id
                && $review->state === DocScanReview::STATE_ACCEPTED) !== null;
    }

    /**
     * Whether the pixels may be handed over right now.
     *
     * `revealsPages()` carries the model's rule; the cache entry carries the fact that the
     * code was typed on this member's session recently. A reviewer never gets that second
     * half: unlocking is the owner's act.
     */
    protected function maySeePages(DocScanDocument $document, User $viewer): bool
    {
        if ($document->revealsPages($viewer)) {
            return true;
        }

        if (! $document->hasPasscode() || (int) $document->user_id !== (int) $viewer->id) {
            return false;
        }

        return Cache::has($this->unlockKey($document, $viewer));
    }

    protected function rememberUnlock(DocScanDocument $document, User $viewer): void
    {
        Cache::put(
            $this->unlockKey($document, $viewer),
            true,
            now()->addMinutes(max(1, (int) config('atutu.docscan.passcode.unlock_minutes', 10))),
        );
    }

    protected function forgetUnlock(DocScanDocument $document, User $viewer): void
    {
        Cache::forget($this->unlockKey($document, $viewer));
    }

    private function unlockKey(DocScanDocument $document, User $viewer): string
    {
        return 'docscan-un:'.$document->id.':'.$viewer->id;
    }
}
