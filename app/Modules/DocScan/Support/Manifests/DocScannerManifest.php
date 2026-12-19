<?php

namespace App\Modules\DocScan\Support\Manifests;

use App\Modules\DocScan\Models\DocScanDocument;
use App\Modules\DocScan\Models\DocScanReview;
use App\Modules\MiniApps\Support\Bundle\BundleTier;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * The document scanner: a phone camera turned into a clean page of paper.
 *
 * One tile, six doors — the library, the capture sheet, the editor, the reading room for
 * extracted text, the signature pad and the share sheet. The design claim worth naming is that
 * the page a member sees on the handset is the page that leaves the phone: geometry travels to
 * the server with the untouched photo, so the crop they agreed to is the crop that is stored.
 *
 * Native rather than a downloadable bundle because the work is camera-bound — edge detection,
 * perspective warp and ink drawn with a finger all happen on the device, and a bundle cannot
 * hold a shutter.
 *
 * @see \App\Modules\DocScan\Http\Controllers\DocScanDocumentController
 */
final class DocScannerManifest extends AbstractMiniAppModule
{
    protected string $slug = 'doc-scanner';

    protected string $name = 'Scanner';

    protected string $description = 'Scan, crop, sign and search paper — PDF export, passcode locks and share links.';

    protected string $icon = 'scanner';

    protected string $color = '#0EA5E9';

    protected int $position = 51;

    protected string $module = 'DocScan';

    protected string $delivery = BundleTier::NATIVE;

    /**
     * A scan is handed to a colleague by posting its card into a conversation the member already
     * belongs to, which is Chat's door rather than a scanner one. Notifications go through the
     * platform's own service from the server, so no broker licence is claimed for them.
     */
    public function consumes(): array
    {
        return ['chat.share'];
    }

    /**
     * Two questions other apps may ask about the member's own paper: is it there, and what does
     * it say.
     *
     * @return list<string>
     */
    public function provides(): array
    {
        return ['doc-scanner.find', 'doc-scanner.text'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'doc-scanner', label: 'Scanner'),
            'documents' => MiniAppLink::make('documents', 'doc-scanner', label: 'Library', defaults: ['tab' => 'library']),
            'document' => MiniAppLink::make('document', 'doc-scanner', ['document_id'], 'Scan', ['tab' => 'library']),
            'capture' => MiniAppLink::make('capture', 'doc-scanner', ['document_id'], 'Camera', ['tab' => 'capture']),
            'page' => MiniAppLink::make('page', 'doc-scanner', ['document_id', 'page_id'], 'Page editor', ['tab' => 'library']),
            'text' => MiniAppLink::make('text', 'doc-scanner', ['document_id'], 'Extracted text', ['tab' => 'text']),
            'signatures' => MiniAppLink::make('signatures', 'doc-scanner', label: 'Signatures', defaults: ['tab' => 'signatures']),
            'shares' => MiniAppLink::make('shares', 'doc-scanner', ['document_id'], 'Sharing', ['tab' => 'shares']),
            'folder' => MiniAppLink::make('folder', 'doc-scanner', ['folder_id'], 'Folder', ['tab' => 'library']),
            'link' => MiniAppLink::make('link', 'doc-scanner', ['token'], 'Shared scan'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::for('docscan.review_invited', 'doc-scanner.document', ['document_id']),
            NotificationRoute::for('docscan.commented', 'doc-scanner.document', ['document_id']),
        ];
    }

    public function entities(): array
    {
        return ['docscan.document'];
    }

    public function relatedApps(): array
    {
        return ['cloud-storage', 'bills', 'wallet', 'jobs', 'chat'];
    }

    /**
     * The two lines worth drawing under a scanner tile: paper the member still has to read,
     * and an invitation sitting unanswered — because a colleague waiting on a yes is the one
     * number that changes what happens to a document.
     *
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $waiting = DocScanDocument::query()
            ->where('user_id', $user->id)
            ->where('status', DocScanDocument::STATUS_READY)
            ->where('ocr_status', DocScanDocument::OCR_NONE)
            ->where('page_count', '>', 0)
            ->count();

        if ($waiting > 0) {
            return $this->entry($waiting.' scan'.($waiting === 1 ? '' : 's').' to read', StatusTone::INFO, $waiting);
        }

        $invites = DocScanReview::query()
            ->where('reviewer_id', $user->id)
            ->where('state', DocScanReview::STATE_INVITED)
            ->count();

        return $invites > 0
            ? $this->entry($invites.' invite'.($invites === 1 ? '' : 's').' waiting on you', StatusTone::ACTIVE, $invites)
            : null;
    }
}
