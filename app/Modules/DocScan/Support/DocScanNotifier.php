<?php

namespace App\Modules\DocScan\Support;

use App\Modules\DocScan\Models\DocScanComment;
use App\Modules\DocScan\Models\DocScanDocument;
use App\Modules\DocScan\Models\DocScanReview;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Telling the people who were invited, and the person a note landed on.
 *
 * An invitation that never arrives is the failure mode of every "collaborate" feature: the
 * colleague has no reason to open the scanner, so the paper sits unreviewed and both members
 * blame the app. These go through the platform's notification service rather than the module's
 * own inbox, so an invite lands beside a payment receipt with the same push token behind it.
 */
final class DocScanNotifier
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function invited(DocScanDocument $document, User $inviter, DocScanReview $review): void
    {
        $this->notifications->notifyMany(
            [$review->reviewer_id],
            'docscan.review_invited',
            $inviter->name.' shared a scan with you',
            Str::limit($document->title, 120),
            ['document_id' => (int) $document->id],
            'docscan:document:'.$document->id.':invite:'.$review->reviewer_id.':'.$review->updated_at?->timestamp,
        );
    }

    /**
     * The owner hears about a note on their paper, and so does anyone else invited to review
     * it — never the author, who already knows what they typed.
     */
    public function commented(DocScanDocument $document, User $author, DocScanComment $comment): void
    {
        $targets = Collection::make([$document->user_id])
            ->merge(DocScanReview::query()
                ->where('document_id', $document->id)
                ->where('state', DocScanReview::STATE_ACCEPTED)
                ->pluck('reviewer_id'))
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0 && $id !== (int) $author->id)
            ->unique()
            ->values()
            ->all();

        if ($targets === []) {
            return;
        }

        $this->notifications->notifyMany(
            $targets,
            'docscan.commented',
            $author->name.' commented on '.$document->title,
            Str::limit((string) $comment->body, 120),
            ['document_id' => (int) $document->id, 'comment_id' => (int) $comment->id],
            'docscan:comment:'.$comment->id,
        );
    }
}
