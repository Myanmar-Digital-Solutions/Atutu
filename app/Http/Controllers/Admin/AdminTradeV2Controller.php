<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Models\TradeAuditEvent;
use App\Modules\Trade\Models\TradeCategory;
use App\Modules\Trade\Models\TradeDispute;
use App\Modules\Trade\Models\TradeEscrowHold;
use App\Modules\Trade\Models\TradeG2gAgreement;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeProduct;
use App\Modules\Trade\Models\TradeTender;
use App\Modules\Trade\Models\TradeTenderBid;
use App\Modules\Trade\Models\TradeVerification;
use App\Modules\Trade\Services\CatalogService;
use App\Modules\Trade\Services\DisputeService;
use App\Modules\Trade\Services\EscrowService;
use App\Modules\Trade\Services\VerificationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminTradeV2Controller extends Controller
{
    use InteractsWithAdminPanel;

    public function __construct(
        private readonly VerificationService $verifications,
        private readonly CatalogService $catalog,
        private readonly EscrowService $escrow,
        private readonly DisputeService $disputes,
    ) {}

    public function verifications(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', TradeVerification::STATUS_PENDING);
        $level = (string) $request->query('level', 'all');

        if (! in_array($status, [...TradeVerification::STATUSES, 'all'], true)) {
            $status = TradeVerification::STATUS_PENDING;
        }

        if (! in_array($level, TradeVerification::LEVELS, true)) {
            $level = 'all';
        }

        $verifications = TradeVerification::query()
            ->with(['organization', 'submitter', 'reviewer'])
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($level !== 'all', fn (Builder $query) => $query->where('level', $level))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
                $query->where(fn (Builder $inner) => $inner
                    ->where('level', 'like', $term)
                    ->orWhereHas('organization', fn (Builder $org) => $org->where('name', 'like', $term)));
            })
            ->orderByRaw($status === 'all' ? 'id DESC' : "CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('submitted_at')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'pending' => TradeVerification::query()->pending()->count(),
            'approved' => TradeVerification::query()->where('status', TradeVerification::STATUS_APPROVED)->count(),
            'rejected' => TradeVerification::query()->where('status', TradeVerification::STATUS_REJECTED)->count(),
            'organizations' => TradeOrganization::query()->count(),
            'verified_organizations' => TradeOrganization::query()
                ->where('verification_status', TradeOrganization::VERIFICATION_VERIFIED)
                ->count(),
        ];

        $reminderDays = max(1, (int) config('atutu.trades.verification.reminder_days', 30));

        $stats['expiring_organizations'] = TradeOrganization::query()
            ->where('verification_status', TradeOrganization::VERIFICATION_VERIFIED)
            ->whereNotNull('verification_expires_at')
            ->where('verification_expires_at', '<=', now()->addDays($reminderDays))
            ->count();

        $stats['expired_organizations'] = TradeOrganization::query()
            ->where('verification_status', TradeOrganization::VERIFICATION_EXPIRED)
            ->count();

        $expiring = TradeOrganization::query()
            ->withCount(['verifications as pending_verifications_count' => fn (Builder $query) => $query->pending()])
            ->where('verification_status', TradeOrganization::VERIFICATION_VERIFIED)
            ->whereNotNull('verification_expires_at')
            ->where('verification_expires_at', '<=', now()->addDays($reminderDays))
            ->orderBy('verification_expires_at')
            ->limit(10)
            ->get();

        return view('admin.trades.verifications', compact(
            'verifications',
            'search',
            'status',
            'level',
            'stats',
            'expiring',
            'reminderDays',
        ));
    }

    public function sweepVerifications(Request $request, AuditLogger $audit): RedirectResponse
    {
        $result = $this->verifications->sweep();

        $audit->log('admin.trade_verification_sweep', $request->user(), null, $result);

        return back()->with(
            'status',
            'Reminded '.$result['reminded'].' and expired '.$result['expired'].' verification(s).',
        );
    }

    public function approveVerification(Request $request, TradeVerification $verification, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $this->verifications->approve($request->user(), $verification, $validated['note'] ?? null);

        $audit->log('admin.trade_verification_approved', $request->user(), $verification, [
            'organization_id' => $verification->organization_id,
        ]);

        return back()->with('status', 'Verification #'.$verification->id.' approved.');
    }

    public function rejectVerification(Request $request, TradeVerification $verification, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $this->verifications->reject($request->user(), $verification, $validated['reason']);

        $audit->log('admin.trade_verification_rejected', $request->user(), $verification, [
            'organization_id' => $verification->organization_id,
            'reason' => $validated['reason'],
        ]);

        return back()->with('status', 'Verification #'.$verification->id.' rejected.');
    }

    public function products(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');
        $channel = (string) $request->query('channel', 'all');
        $featured = (string) $request->query('featured', 'all');

        if (! in_array($status, [...TradeProduct::STATUSES, 'all'], true)) {
            $status = 'all';
        }

        if (! in_array($channel, TradeProduct::CHANNELS, true)) {
            $channel = 'all';
        }

        [$sort] = $this->resolveSort($request, [
            'newest' => 'id',
            'oldest' => 'id',
            'views' => 'views_count',
            'price' => 'price_min',
        ], 'newest');

        $products = TradeProduct::query()
            ->with(['organization', 'categoryRef', 'tiers'])
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($channel !== 'all', fn (Builder $query) => $query->whereIn('channel', [$channel, TradeProduct::CHANNEL_BOTH]))
            ->when($featured === 'featured', fn (Builder $query) => $query->where('is_featured', true))
            ->when($featured === 'standard', fn (Builder $query) => $query->where('is_featured', false))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
                $query->where(fn (Builder $inner) => $inner
                    ->where('title', 'like', $term)
                    ->orWhere('slug', 'like', $term)
                    ->orWhereHas('organization', fn (Builder $org) => $org->where('name', 'like', $term)));
            })
            ->when($sort === 'oldest', fn (Builder $query) => $query->orderBy('id'))
            ->when($sort === 'views', fn (Builder $query) => $query->orderByDesc('views_count'))
            ->when($sort === 'price', fn (Builder $query) => $query->orderByRaw('price_min IS NULL')->orderByDesc('price_min'))
            ->when($sort === 'newest', fn (Builder $query) => $query->orderByDesc('id'))
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'total' => TradeProduct::query()->count(),
            'active' => TradeProduct::query()->where('status', TradeProduct::STATUS_ACTIVE)->count(),
            'draft' => TradeProduct::query()->where('status', TradeProduct::STATUS_DRAFT)->count(),
            'paused' => TradeProduct::query()->where('status', TradeProduct::STATUS_PAUSED)->count(),
            'archived' => TradeProduct::query()->where('status', TradeProduct::STATUS_ARCHIVED)->count(),
            'featured' => TradeProduct::query()->where('is_featured', true)->count(),
        ];

        return view('admin.trades.products', compact('products', 'search', 'status', 'channel', 'featured', 'sort', 'stats'));
    }

    public function updateProductStatus(Request $request, TradeProduct $product, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(TradeProduct::STATUSES)],
        ]);

        $this->catalog->moderate($request->user(), $product, $validated['status']);

        $audit->log('admin.trade_product_moderated', $request->user(), $product, [
            'status' => $product->status,
        ]);

        return back()->with('status', 'Product #'.$product->id.' is now '.$product->status.'.');
    }

    public function toggleProductFeatured(Request $request, TradeProduct $product, AuditLogger $audit): RedirectResponse
    {
        $this->catalog->setFeatured($request->user(), $product, ! $product->is_featured);

        $audit->log('admin.trade_product_featured', $request->user(), $product, [
            'is_featured' => $product->is_featured,
        ]);

        return back()->with('status', 'Product #'.$product->id.' '.($product->is_featured ? 'featured' : 'unfeatured').'.');
    }

    public function categories(Request $request): View
    {
        $categories = TradeCategory::query()
            ->with('parent')
            ->withCount('products')
            ->orderBy('position')
            ->orderBy('name_en')
            ->get();

        $parents = $categories->whereNull('parent_id')->values();

        return view('admin.trades.categories', compact('categories', 'parents'));
    }

    public function storeCategory(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $this->categoryRules($request);
        $category = $this->catalog->createCategory($request->user(), $validated);

        $audit->log('admin.trade_category_created', $request->user(), $category, [
            'slug' => $category->slug,
        ]);

        return back()->with('status', 'Category "'.$category->name_en.'" created.');
    }

    public function updateCategory(Request $request, TradeCategory $category, AuditLogger $audit): RedirectResponse
    {
        $validated = $this->categoryRules($request, $category);

        $this->catalog->updateCategory($request->user(), $category, $validated);

        $audit->log('admin.trade_category_updated', $request->user(), $category, [
            'slug' => $category->slug,
        ]);

        return back()->with('status', 'Category "'.$category->name_en.'" updated.');
    }

    public function toggleCategory(Request $request, TradeCategory $category, AuditLogger $audit): RedirectResponse
    {
        $this->catalog->toggleCategory($request->user(), $category);

        $audit->log('admin.trade_category_toggled', $request->user(), $category, [
            'is_active' => $category->is_active,
        ]);

        return back()->with('status', 'Category "'.$category->name_en.'" '.($category->is_active ? 'activated' : 'deactivated').'.');
    }

    public function tenders(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');

        if (! in_array($status, [...TradeTender::STATUSES, 'all'], true)) {
            $status = 'all';
        }

        $tenders = TradeTender::query()
            ->with(['agency', 'awardedBid.supplierOrg'])
            ->withCount(['lots', 'bids'])
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
                $query->where(fn (Builder $inner) => $inner
                    ->where('number', 'like', $term)
                    ->orWhere('title', 'like', $term)
                    ->orWhereHas('agency', fn (Builder $agency) => $agency->where('name', 'like', $term)));
            })
            ->orderByRaw("CASE WHEN status IN ('published', 'closed', 'evaluating') THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'open' => TradeTender::query()
                ->whereIn('status', [
                    TradeTender::STATUS_PUBLISHED,
                    TradeTender::STATUS_CLOSED,
                    TradeTender::STATUS_EVALUATING,
                ])
                ->count(),
            'awarded' => TradeTender::query()->where('status', TradeTender::STATUS_AWARDED)->count(),
            'failed' => TradeTender::query()
                ->whereIn('status', [TradeTender::STATUS_FAILED, TradeTender::STATUS_CANCELLED])
                ->count(),
            'bids' => TradeTenderBid::query()->count(),
            'agreements' => TradeG2gAgreement::query()->where('status', TradeG2gAgreement::STATUS_ACTIVE)->count(),
        ];

        $agreements = TradeG2gAgreement::query()
            ->with(['buyerAgency', 'sellerAgency'])
            ->latest('id')
            ->limit(10)
            ->get();

        return view('admin.trades.tenders', compact('tenders', 'search', 'status', 'stats', 'agreements'));
    }

    public function audit(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $subjectType = (string) $request->query('subject_type', 'all');

        $subjectTypes = TradeAuditEvent::query()
            ->select('subject_type')
            ->distinct()
            ->orderBy('subject_type')
            ->pluck('subject_type');

        if ($subjectType !== 'all' && ! $subjectTypes->contains($subjectType)) {
            $subjectType = 'all';
        }

        $events = $this->filteredAuditEvents($search, $subjectType)
            ->with(['actor', 'organization'])
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'total' => TradeAuditEvent::query()->count(),
            'today' => TradeAuditEvent::query()->whereDate('created_at', now()->toDateString())->count(),
            'system' => TradeAuditEvent::query()->whereNull('actor_user_id')->count(),
        ];

        return view('admin.trades.audit', compact('events', 'search', 'subjectType', 'subjectTypes', 'stats'));
    }

    public function exportAudit(Request $request, AuditLogger $audit): StreamedResponse
    {
        $search = trim((string) $request->query('q'));
        $subjectType = (string) $request->query('subject_type', 'all');

        $rows = $this->filteredAuditEvents($search, $subjectType)
            ->with(['actor', 'organization'])
            ->orderBy('id')
            ->cursor()
            ->map(fn (TradeAuditEvent $event) => [
                $event->id,
                optional($event->created_at)->toDateTimeString(),
                class_basename($event->subject_type),
                (int) $event->subject_id,
                $event->action,
                $event->actor?->displayName(),
                $event->actor_role,
                $event->from_status,
                $event->to_status,
                $event->reason,
                $event->organization?->name,
                $event->hash,
            ]);

        $audit->log('admin.trade_audit_exported', $request->user(), null, [
            'search' => $search,
            'subject_type' => $subjectType,
        ]);

        return $this->csvDownload(
            'atutu-trade-audit-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Created', 'Subject', 'Subject ID', 'Action', 'Actor', 'Role', 'From', 'To', 'Reason', 'Organization', 'Hash'],
            $rows,
        );
    }

    private function filteredAuditEvents(string $search, string $subjectType): Builder
    {
        return TradeAuditEvent::query()
            ->when($subjectType !== 'all', fn (Builder $query) => $query->where('subject_type', $subjectType))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
                $query->where(fn (Builder $inner) => $inner
                    ->where('action', 'like', $term)
                    ->orWhere('reason', 'like', $term)
                    ->orWhere('subject_type', 'like', $term));
            });
    }

    public function escrow(Request $request): View
    {
        $status = (string) $request->query('status', 'all');
        $search = trim((string) $request->query('q'));

        if (! in_array($status, [...TradeEscrowHold::STATUSES, 'all'], true)) {
            $status = 'all';
        }

        $holds = TradeEscrowHold::query()
            ->with(['order.buyerOrg', 'order.sellerOrg'])
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
                $query->where(fn (Builder $inner) => $inner
                    ->whereHas('order', fn (Builder $order) => $order->where('number', 'like', $term))
                    ->orWhereHas('order.buyerOrg', fn (Builder $org) => $org->where('name', 'like', $term))
                    ->orWhereHas('order.sellerOrg', fn (Builder $org) => $org->where('name', 'like', $term)));
            })
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'held' => (int) TradeEscrowHold::query()
                ->whereIn('status', [
                    TradeEscrowHold::STATUS_FUNDED,
                    TradeEscrowHold::STATUS_PARTIALLY_RELEASED,
                    TradeEscrowHold::STATUS_FROZEN,
                ])
                ->selectRaw('COALESCE(SUM(amount - released_amount - refunded_amount), 0) as total')
                ->value('total'),
            'released' => (int) TradeEscrowHold::query()->sum('released_amount'),
            'refunded' => (int) TradeEscrowHold::query()->sum('refunded_amount'),
            'frozen' => TradeEscrowHold::query()->where('status', TradeEscrowHold::STATUS_FROZEN)->count(),
        ];

        return view('admin.trades.escrow', compact('holds', 'search', 'status', 'stats'));
    }

    public function releaseOrderEscrow(Request $request, TradeOrder $order, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'amount' => ['nullable', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $this->escrow->release($request->user(), $order, $validated['amount'] ?? null);

        $audit->log('admin.trade_escrow_released', $request->user(), $order, [
            'amount' => $validated['amount'] ?? null,
            'reason' => $validated['reason'] ?? null,
        ]);

        return back()->with('status', 'Escrow released for order '.$order->number.'.');
    }

    public function refundOrderEscrow(Request $request, TradeOrder $order, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'amount' => ['nullable', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $this->escrow->refund(
            $request->user(),
            $order,
            $validated['amount'] ?? null,
            false,
            $validated['reason'] ?? 'Admin refund',
        );

        $audit->log('admin.trade_escrow_refunded', $request->user(), $order, [
            'amount' => $validated['amount'] ?? null,
            'reason' => $validated['reason'] ?? null,
        ]);

        return back()->with('status', 'Escrow refunded for order '.$order->number.'.');
    }

    public function disputes(Request $request): View
    {
        $status = (string) $request->query('status', 'open');
        $search = trim((string) $request->query('q'));

        if (! in_array($status, [...TradeDispute::STATUSES, 'open', 'all'], true)) {
            $status = 'open';
        }

        $disputes = TradeDispute::query()
            ->with(['order.buyerOrg', 'order.sellerOrg', 'openedBy', 'evidence'])
            ->when($status === 'open', fn (Builder $query) => $query->whereIn('status', TradeDispute::OPEN_STATUSES))
            ->when($status !== 'open' && $status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
                $query->where(fn (Builder $inner) => $inner
                    ->whereHas('order', fn (Builder $order) => $order->where('number', 'like', $term))
                    ->orWhere('reason_code', 'like', $term)
                    ->orWhere('description', 'like', $term));
            })
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'open' => TradeDispute::query()->whereIn('status', TradeDispute::OPEN_STATUSES)->count(),
            'resolved' => TradeDispute::query()
                ->whereIn('status', [
                    TradeDispute::STATUS_RESOLVED_REFUND,
                    TradeDispute::STATUS_RESOLVED_RELEASE,
                    TradeDispute::STATUS_RESOLVED_SPLIT,
                ])
                ->count(),
            'claimed' => (int) TradeDispute::query()
                ->whereIn('status', TradeDispute::OPEN_STATUSES)
                ->sum('claimed_amount'),
        ];

        return view('admin.trades.disputes', compact('disputes', 'search', 'status', 'stats'));
    }

    public function resolveDispute(Request $request, TradeDispute $dispute, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'resolution' => ['required', Rule::in(TradeDispute::RESOLUTIONS)],
            'refund_amount' => ['nullable', 'integer', 'min:1'],
            'resolution_note' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->disputes->resolve($request->user(), $dispute, $validated);

        $audit->log('admin.trade_dispute_resolved', $request->user(), $dispute, [
            'resolution' => $validated['resolution'],
            'refund_amount' => $validated['refund_amount'] ?? null,
            'order_id' => $dispute->order_id,
        ]);

        return back()->with('status', 'Dispute #'.$dispute->id.' resolved.');
    }

    /**
     * @return array<string, mixed>
     */
    private function categoryRules(Request $request, ?TradeCategory $category = null): array
    {
        $parentRule = Rule::exists('trade_categories', 'id');

        if ($category !== null) {
            $parentRule = $parentRule->whereNot('id', $category->id);
        }

        return $request->validate([
            'parent_id' => ['nullable', 'integer', $parentRule],
            'slug' => ['nullable', 'string', 'max:80', 'alpha_dash'],
            'name_en' => ['required', 'string', 'max:120'],
            'name_my' => ['nullable', 'string', 'max:120'],
            'icon' => ['nullable', 'string', 'max:80'],
            'applies_to' => ['nullable', Rule::in(['all', 'b2b', 'b2c'])],
            'position' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'is_active' => ['nullable', 'boolean'],
        ]);
    }
}
