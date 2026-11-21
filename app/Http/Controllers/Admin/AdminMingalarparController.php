<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Memberships\Models\MembershipPlan;
use App\Modules\Memberships\Models\MembershipSubscription;
use App\Modules\Mingalarpar\Models\MarketCategory;
use App\Modules\Mingalarpar\Models\MarketMerchant;
use App\Modules\Mingalarpar\Models\MarketOffer;
use App\Modules\Mingalarpar\Models\MarketRedemption;
use App\Modules\Mingalarpar\Models\MingalarparCard;
use App\Modules\Mingalarpar\Models\MingalarparOffer;
use App\Modules\Mingalarpar\Models\MingalarparPartner;
use App\Modules\Mingalarpar\Models\MingalarparTier;
use App\Modules\Mingalarpar\Services\MarketAdminService;
use App\Modules\Mingalarpar\Services\MarketRedemptionService;
use App\Modules\Mingalarpar\Support\MarketBillProofStorage;
use App\Modules\MiniApps\Models\Promotion;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Settings\Services\SettingsGroupEditor;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Support\BlindIndex;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminMingalarparController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $completed = MarketRedemption::query()->where('status', MarketRedemption::STATUS_COMPLETED);

        $stats = [
            'members' => MingalarparCard::query()->distinct()->count('user_id'),
            'active_cards' => MingalarparCard::query()->current()->count(),
            'expired_cards' => MingalarparCard::query()
                ->where('status', MingalarparCard::STATUS_EXPIRED)
                ->count(),
            'card_revenue' => (int) MingalarparCard::query()->sum('price_paid'),
            'plans' => MingalarparOffer::query()->where('is_active', true)->count(),
            'tiers' => MingalarparTier::query()->where('is_active', true)->count(),
            'partners' => MingalarparPartner::query()->where('is_active', true)->count(),
            'merchants' => MarketMerchant::query()->count(),
            'merchants_approved' => MarketMerchant::query()->approved()->count(),
            'merchants_pending' => MarketMerchant::query()
                ->where('status', MarketMerchant::STATUS_PENDING)
                ->count(),
            'offers_published' => MarketOffer::query()
                ->where('status', MarketOffer::STATUS_PUBLISHED)
                ->count(),
            'offers_pending' => MarketOffer::query()
                ->where('status', MarketOffer::STATUS_PENDING)
                ->count(),
            'redemptions' => MarketRedemption::query()->count(),
            'redemptions_completed' => (clone $completed)->count(),
            'redemptions_active' => MarketRedemption::query()
                ->where('status', MarketRedemption::STATUS_ACTIVE)
                ->count(),
            'savings' => (int) (clone $completed)->sum('discount_amount'),
        ];

        $series = $this->dailySeries(
            $request,
            'mingalarpar_market_redemptions',
            'created_at',
            'SUM(discount_amount)',
            14,
            fn ($query) => $query->where('status', MarketRedemption::STATUS_COMPLETED),
        );

        $topMerchants = MarketMerchant::query()
            ->withCount([
                'redemptions as completed_redemptions_count' => fn (Builder $query) => $query
                    ->where('status', MarketRedemption::STATUS_COMPLETED),
            ])
            ->orderByDesc('completed_redemptions_count')
            ->limit(6)
            ->get()
            ->map(fn (MarketMerchant $merchant) => [
                'label' => $merchant->name,
                'value' => (int) $merchant->completed_redemptions_count,
            ]);

        $recentRedemptions = MarketRedemption::query()
            ->with(['user:id,name,phone', 'merchant:id,name', 'offer:id,title'])
            ->latest('id')
            ->limit(8)
            ->get();

        $pendingMerchants = MarketMerchant::query()
            ->where('status', MarketMerchant::STATUS_PENDING)
            ->latest('id')
            ->limit(5)
            ->get();

        $recentCards = MingalarparCard::query()
            ->with(['user:id,name,phone', 'tier:id,key,name', 'offer:id,name'])
            ->latest('id')
            ->limit(8)
            ->get();

        return view('admin.mingalarpar.index', compact(
            'stats',
            'series',
            'topMerchants',
            'recentRedemptions',
            'pendingMerchants',
            'recentCards',
        ));
    }

    public function settings(Request $request, SettingsGroupEditor $editor): View
    {
        $payload = $editor->read($request, 'mingalarpar');

        return view('admin.mingalarpar.settings', [
            'groupSlug' => 'mingalarpar',
            'group' => $payload['definition'],
            'fields' => $payload['fields'],
            'values' => $payload['values'],
            'configured' => $payload['configured'],
            'secretSet' => $payload['secretSet'],
            'options' => $payload['options'],
        ]);
    }

    public function updateSettings(
        Request $request,
        SettingsGroupEditor $editor,
        AuditLogger $audit,
    ): RedirectResponse {
        $editor->save($request, 'mingalarpar', $audit);

        return redirect()
            ->route('admin.mingalarpar.settings')
            ->with('status', 'Settings saved.');
    }

    public function cards(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');

        if (! in_array($status, ['all', ...MingalarparCard::STATUSES], true)) {
            $status = 'all';
        }

        [$sortKey, $column, $direction] = $this->resolveSort($request, [
            'newest' => 'id',
            'expires' => 'expires_at',
            'redeemed' => 'last_redeemed_at',
        ], 'newest');

        $cards = MingalarparCard::query()
            ->with(['user:id,name,phone', 'tier:id,key,name,color', 'offer:id,name'])
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $query->where(fn (Builder $query) => $query
                    ->where('card_number', 'like', $like)
                    ->orWhereHas('user', fn (Builder $query) => $query
                        ->where('name', 'like', $like)
                        ->orWhere('phone', 'like', $like)));
            })
            ->orderBy($column, $direction)
            ->paginate(20)
            ->withQueryString();

        $stats = [
            'total' => MingalarparCard::query()->count(),
            'active' => MingalarparCard::query()->current()->count(),
            'expiring' => MingalarparCard::query()
                ->where('status', MingalarparCard::STATUS_ACTIVE)
                ->whereNotNull('expires_at')
                ->whereBetween('expires_at', [now(), now()->addDays(30)])
                ->count(),
            'expired' => MingalarparCard::query()
                ->where('status', MingalarparCard::STATUS_EXPIRED)
                ->count(),
            'cancelled' => MingalarparCard::query()
                ->where('status', MingalarparCard::STATUS_CANCELLED)
                ->count(),
            'revenue' => (int) MingalarparCard::query()->sum('price_paid'),
        ];

        return view('admin.mingalarpar.cards', compact('cards', 'stats', 'search', 'status', 'sortKey'));
    }

    public function members(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $membershipFilter = (string) $request->query('membership', 'all');

        if (! in_array($membershipFilter, ['all', 'with', 'without'], true)) {
            $membershipFilter = 'all';
        }

        $cardFilter = (string) $request->query('card', 'all');

        if (! in_array($cardFilter, ['all', 'active', 'lapsed'], true)) {
            $cardFilter = 'all';
        }

        $members = User::query()
            ->whereHas('mingalarparCards')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $phoneIndex = BlindIndex::phone($search);
                $nameIndex = BlindIndex::name($search);

                $query->where(function (Builder $query) use ($like, $phoneIndex, $nameIndex): void {
                    $query->whereHas(
                        'mingalarparCards',
                        fn (Builder $cards) => $cards->where('card_number', 'like', $like),
                    );

                    if ($phoneIndex !== null) {
                        $query->orWhere('phone_index', $phoneIndex);
                    }

                    if ($nameIndex !== null) {
                        $query->orWhere('name_index', $nameIndex);
                    }
                });
            })
            ->when($membershipFilter === 'with', fn (Builder $query) => $query
                ->whereHas('membershipSubscriptions', fn (Builder $subscriptions) => $subscriptions->current()))
            ->when($membershipFilter === 'without', fn (Builder $query) => $query
                ->whereDoesntHave('membershipSubscriptions', fn (Builder $subscriptions) => $subscriptions->current()))
            ->when($cardFilter === 'active', fn (Builder $query) => $query
                ->whereHas('mingalarparCards', fn (Builder $cards) => $cards->current()))
            ->when($cardFilter === 'lapsed', fn (Builder $query) => $query
                ->whereDoesntHave('mingalarparCards', fn (Builder $cards) => $cards->current()))
            ->with([
                'mingalarparCards' => fn ($query) => $query
                    ->with(['tier:id,key,name,color', 'offer:id,name'])
                    ->orderByDesc('id'),
                'membershipSubscriptions' => fn ($query) => $query
                    ->with('plan:id,name')
                    ->orderByDesc('id'),
            ])
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        $activity = MarketRedemption::query()
            ->whereIn('user_id', $members->pluck('id'))
            ->where('status', MarketRedemption::STATUS_COMPLETED)
            ->selectRaw('user_id, COUNT(*) as visits, COALESCE(SUM(discount_amount), 0) as savings')
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        $stats = [
            'members' => MingalarparCard::query()->distinct()->count('user_id'),
            'active' => MingalarparCard::query()->current()->distinct()->count('user_id'),
            'with_membership' => User::query()
                ->whereHas('mingalarparCards')
                ->whereHas('membershipSubscriptions', fn (Builder $subscriptions) => $subscriptions->current())
                ->count(),
            'savings' => (int) MarketRedemption::query()
                ->where('status', MarketRedemption::STATUS_COMPLETED)
                ->sum('discount_amount'),
        ];

        return view('admin.mingalarpar.members', compact(
            'members',
            'activity',
            'stats',
            'search',
            'membershipFilter',
            'cardFilter',
        ));
    }

    public function discounts(): View
    {
        $tiers = MingalarparTier::query()
            ->orderByDesc('rank')
            ->orderBy('id')
            ->get();

        $partners = MingalarparPartner::query()
            ->with('business:id,name')
            ->where('is_active', true)
            ->orderBy('id')
            ->limit(30)
            ->get();

        $offers = MarketOffer::query()
            ->with(['merchant:id,name', 'category:id,name'])
            ->where('status', MarketOffer::STATUS_PUBLISHED)
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        $plans = MembershipPlan::query()
            ->active()
            ->ordered()
            ->get();

        $stats = [
            'tiers' => $tiers->where('is_active', true)->count(),
            'partners' => MingalarparPartner::query()->where('is_active', true)->count(),
            'offers' => MarketOffer::query()->where('status', MarketOffer::STATUS_PUBLISHED)->count(),
            'plans' => MembershipPlan::query()->active()->count(),
        ];

        return view('admin.mingalarpar.discounts', compact('tiers', 'partners', 'offers', 'plans', 'stats'));
    }

    public function promotions(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $state = (string) $request->query('state', 'all');

        if (! in_array($state, ['all', 'active', 'scheduled', 'expired', 'inactive'], true)) {
            $state = 'all';
        }

        $merchantBusinessIds = fn () => MarketMerchant::query()
            ->whereNotNull('business_id')
            ->select('business_id');

        $now = now();

        $promotions = Promotion::query()
            ->with('business:id,name')
            ->whereIn('business_id', $merchantBusinessIds())
            ->when($state === 'active', fn (Builder $query) => $query->active())
            ->when($state === 'scheduled', fn (Builder $query) => $query
                ->where('is_active', true)
                ->where('starts_at', '>', $now))
            ->when($state === 'expired', fn (Builder $query) => $query
                ->whereNotNull('ends_at')
                ->where('ends_at', '<', $now))
            ->when($state === 'inactive', fn (Builder $query) => $query->where('is_active', false))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $query->where(fn (Builder $query) => $query
                    ->where('title', 'like', $like)
                    ->orWhere('code', 'like', $like)
                    ->orWhereHas('business', fn (Builder $business) => $business->where('name', 'like', $like)));
            })
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        $counts = [
            'total' => Promotion::query()->whereIn('business_id', $merchantBusinessIds())->count(),
            'active' => Promotion::query()->whereIn('business_id', $merchantBusinessIds())->active()->count(),
            'scheduled' => Promotion::query()->whereIn('business_id', $merchantBusinessIds())
                ->where('is_active', true)->where('starts_at', '>', $now)->count(),
            'expired' => Promotion::query()->whereIn('business_id', $merchantBusinessIds())
                ->whereNotNull('ends_at')->where('ends_at', '<', $now)->count(),
            'inactive' => Promotion::query()->whereIn('business_id', $merchantBusinessIds())
                ->where('is_active', false)->count(),
        ];

        return view('admin.mingalarpar.promotions', compact('promotions', 'search', 'state', 'counts'));
    }

    public function togglePromotion(Request $request, Promotion $promotion, AuditLogger $audit): RedirectResponse
    {
        $this->assertMingalarparPromotion($promotion);

        $promotion->forceFill(['is_active' => ! $promotion->is_active])->save();

        $audit->log('admin.mingalarpar_promotion_updated', $request->user(), $promotion, [
            'is_active' => $promotion->is_active,
        ]);

        return back()->with(
            'status',
            'Promotion "'.$promotion->title.'" '.($promotion->is_active ? 'activated' : 'paused').'.',
        );
    }

    public function destroyPromotion(Request $request, Promotion $promotion, AuditLogger $audit): RedirectResponse
    {
        $this->assertMingalarparPromotion($promotion);

        $id = $promotion->id;
        $title = $promotion->title;

        $promotion->delete();

        $audit->log('admin.mingalarpar_promotion_deleted', $request->user(), null, [
            'promotion_id' => $id,
            'title' => $title,
        ]);

        return redirect()
            ->route('admin.mingalarpar.promotions')
            ->with('status', 'Promotion "'.$title.'" deleted.');
    }

    private function assertMingalarparPromotion(Promotion $promotion): void
    {
        abort_unless(
            $promotion->business_id !== null
                && MarketMerchant::query()->where('business_id', $promotion->business_id)->exists(),
            404,
        );
    }

    public function merchants(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');

        if (! in_array($status, ['all', ...MarketMerchant::STATUSES], true)) {
            $status = 'all';
        }

        [$sortKey, $column, $direction] = $this->resolveSort($request, [
            'newest' => 'id',
            'name' => 'name',
        ], 'newest');

        $merchants = MarketMerchant::query()
            ->with('owner:id,name,phone')
            ->withCount(['offers', 'redemptions'])
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $query->where(fn (Builder $query) => $query
                    ->where('name', 'like', $like)
                    ->orWhere('slug', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('phone', 'like', $like));
            })
            ->orderBy($column, $direction)
            ->paginate(20)
            ->withQueryString();

        $stats = [
            'total' => MarketMerchant::query()->count(),
            'approved' => MarketMerchant::query()->approved()->count(),
            'pending' => MarketMerchant::query()->where('status', MarketMerchant::STATUS_PENDING)->count(),
            'suspended' => MarketMerchant::query()->where('status', MarketMerchant::STATUS_SUSPENDED)->count(),
        ];

        return view('admin.mingalarpar.merchants', compact('merchants', 'stats', 'search', 'status', 'sortKey'));
    }

    public function offers(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');
        $categoryId = (int) $request->query('category', 0);

        if (! in_array($status, ['all', ...MarketOffer::STATUSES], true)) {
            $status = 'all';
        }

        [$sortKey, $column, $direction] = $this->resolveSort($request, [
            'newest' => 'id',
            'redemptions' => 'redemptions_count',
            'ending' => 'ends_at',
        ], 'newest');

        $offers = MarketOffer::query()
            ->with(['merchant:id,name,slug,status', 'category:id,name'])
            ->withCount(['redemptions', 'favorites'])
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($categoryId > 0, fn (Builder $query) => $query->where('category_id', $categoryId))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $query->where(fn (Builder $query) => $query
                    ->search($search)
                    ->orWhereHas('merchant', fn (Builder $query) => $query->where('name', 'like', $like)));
            })
            ->orderBy($column, $direction)
            ->paginate(20)
            ->withQueryString();

        $stats = [
            'total' => MarketOffer::query()->count(),
            'published' => MarketOffer::query()->where('status', MarketOffer::STATUS_PUBLISHED)->count(),
            'pending' => MarketOffer::query()->where('status', MarketOffer::STATUS_PENDING)->count(),
            'scheduled' => MarketOffer::query()->where('status', MarketOffer::STATUS_SCHEDULED)->count(),
            'featured' => MarketOffer::query()->where('is_featured', true)->count(),
        ];

        $categories = MarketCategory::query()->ordered()->get(['id', 'name']);

        return view('admin.mingalarpar.offers', compact(
            'offers',
            'stats',
            'categories',
            'search',
            'status',
            'categoryId',
            'sortKey',
        ));
    }

    public function redemptions(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');

        if (! in_array($status, ['all', ...MarketRedemption::STATUSES], true)) {
            $status = 'all';
        }

        [$sortKey, $column, $direction] = $this->resolveSort($request, [
            'newest' => 'id',
            'savings' => 'discount_amount',
            'bill' => 'bill_amount',
        ], 'newest');

        $query = MarketRedemption::query()
            ->with(['user:id,name,phone', 'merchant:id,name', 'offer:id,title'])
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $query->where(fn (Builder $query) => $query
                    ->where('reference', 'like', $like)
                    ->orWhereHas('user', fn (Builder $query) => $query
                        ->where('name', 'like', $like)
                        ->orWhere('phone', 'like', $like))
                    ->orWhereHas('merchant', fn (Builder $query) => $query->where('name', 'like', $like))
                    ->orWhereHas('offer', fn (Builder $query) => $query->where('title', 'like', $like)));
            });

        $this->applyDateRange($query, $request, 'created_at');

        $redemptions = $query
            ->orderBy($column, $direction)
            ->paginate(20)
            ->withQueryString();

        $completed = MarketRedemption::query()->where('status', MarketRedemption::STATUS_COMPLETED);
        $savings = (int) (clone $completed)->sum('discount_amount');
        $completedCount = (clone $completed)->count();

        $stats = [
            'total' => MarketRedemption::query()->count(),
            'completed' => $completedCount,
            'active' => MarketRedemption::query()->where('status', MarketRedemption::STATUS_ACTIVE)->count(),
            'pending' => MarketRedemption::query()->where('status', MarketRedemption::STATUS_PENDING)->count(),
            'savings' => $savings,
            'average' => $completedCount > 0 ? (int) round($savings / $completedCount) : 0,
        ];

        return view('admin.mingalarpar.redemptions', compact(
            'redemptions',
            'stats',
            'search',
            'status',
            'sortKey',
        ));
    }

    public function merchant(MarketMerchant $merchant): View
    {
        $merchant->load([
            'owner:id,name,phone',
            'locations',
            'offers' => fn ($query) => $query
                ->with('category:id,name')
                ->withCount('redemptions')
                ->latest('id'),
            'staff.user:id,name,phone',
        ]);

        $completed = $merchant->redemptions()->where('status', MarketRedemption::STATUS_COMPLETED);

        $stats = [
            'offers' => $merchant->offers->count(),
            'published' => $merchant->offers
                ->where('status', MarketOffer::STATUS_PUBLISHED)
                ->count(),
            'redemptions' => $merchant->redemptions()->count(),
            'completed' => (clone $completed)->count(),
            'savings' => (int) (clone $completed)->sum('discount_amount'),
            'members' => $merchant->redemptions()->distinct()->count('user_id'),
        ];

        $recentRedemptions = $merchant->redemptions()
            ->with(['user:id,name,phone', 'offer:id,title'])
            ->latest('id')
            ->limit(10)
            ->get();

        return view('admin.mingalarpar.merchant', compact('merchant', 'stats', 'recentRedemptions'));
    }

    public function approveMerchant(
        Request $request,
        MarketMerchant $merchant,
        MarketAdminService $admin,
    ): RedirectResponse {
        $admin->approveMerchant($request->user(), $merchant);

        return back()->with('status', $merchant->name.' is approved.');
    }

    public function rejectMerchant(
        Request $request,
        MarketMerchant $merchant,
        MarketAdminService $admin,
    ): RedirectResponse {
        $validated = $request->validate([
            'note' => ['required', 'string', 'max:255'],
        ]);

        $admin->rejectMerchant($request->user(), $merchant, $validated['note']);

        return back()->with('status', $merchant->name.' was rejected.');
    }

    public function suspendMerchant(
        Request $request,
        MarketMerchant $merchant,
        MarketAdminService $admin,
    ): RedirectResponse {
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $admin->suspendMerchant($request->user(), $merchant, $validated['note'] ?? null);

        return back()->with('status', $merchant->name.' is suspended.');
    }

    public function reactivateMerchant(
        Request $request,
        MarketMerchant $merchant,
        MarketAdminService $admin,
    ): RedirectResponse {
        $admin->reactivateMerchant($request->user(), $merchant);

        return back()->with('status', $merchant->name.' is active again.');
    }

    public function offer(MarketOffer $offer): View
    {
        $offer->load(['merchant', 'category', 'media', 'locations'])
            ->loadCount(['redemptions', 'favorites', 'coupons']);

        $stats = [
            'redemptions' => (int) $offer->redemptions_count,
            'favorites' => (int) $offer->favorites_count,
            'coupons' => (int) $offer->coupons_count,
            'savings' => (int) $offer->redemptions()
                ->where('status', MarketRedemption::STATUS_COMPLETED)
                ->sum('discount_amount'),
        ];

        $recentRedemptions = $offer->redemptions()
            ->with(['user:id,name,phone'])
            ->latest('id')
            ->limit(10)
            ->get();

        return view('admin.mingalarpar.offer', compact('offer', 'stats', 'recentRedemptions'));
    }

    public function reviewOffer(
        Request $request,
        MarketOffer $offer,
        MarketAdminService $admin,
    ): RedirectResponse {
        $validated = $request->validate([
            'action' => ['required', Rule::in(['approve', 'reject', 'suspend'])],
            'note' => ['nullable', 'string', 'max:255', 'required_if:action,reject'],
        ]);

        $admin->reviewOffer(
            $request->user(),
            $offer,
            $validated['action'],
            $validated['note'] ?? null,
        );

        return back()->with('status', 'Offer '.$validated['action'].'d.');
    }

    public function featureOffer(
        Request $request,
        MarketOffer $offer,
        MarketAdminService $admin,
    ): RedirectResponse {
        $admin->featureOffer($request->user(), $offer, ! $offer->is_featured);

        return back()->with(
            'status',
            $offer->title.($offer->is_featured ? ' is featured.' : ' is no longer featured.'),
        );
    }

    public function categories(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');
        $featured = (string) $request->query('featured', 'all');
        $sort = (string) $request->query('sort', 'position');

        $categories = MarketCategory::query()
            ->with('parent:id,name')
            ->withCount(['offers', 'children'])
            ->ordered()
            ->get();

        $visible = $categories
            ->when($search !== '', fn (Collection $items) => $items->filter(
                fn (MarketCategory $category): bool => mb_stripos($category->name, $search) !== false
                    || mb_stripos($category->slug, $search) !== false
                    || mb_stripos((string) $category->description, $search) !== false,
            ))
            ->when($status !== 'all', fn (Collection $items) => $items->where('is_active', $status === 'active'))
            ->when($featured !== 'all', fn (Collection $items) => $items->where('is_featured', $featured === 'featured'));

        $visible = match ($sort) {
            'name' => $visible->sortBy(fn (MarketCategory $category): string => mb_strtolower($category->name))->values(),
            'offers' => $visible->sortBy([['offers_count', 'desc'], ['name', 'asc']])->values(),
            'newest' => $visible->sortByDesc('id')->values(),
            default => $visible->values(),
        };

        $hierarchy = $search === '' && $status === 'all' && $featured === 'all' && $sort === 'position';

        $rows = $hierarchy
            ? $this->categoryRows($visible)
            : $visible->map(fn (MarketCategory $category): array => [
                'category' => $category,
                'depth' => 0,
                'has_children' => false,
            ]);

        $boundaries = [];
        foreach ($categories->groupBy(fn (MarketCategory $category): int => $category->parent_id ?? 0) as $siblings) {
            $siblings = $siblings->values();
            $last = $siblings->count() - 1;
            foreach ($siblings as $index => $category) {
                $boundaries[$category->id] = ['first' => $index === 0, 'last' => $index === $last];
            }
        }

        $editing = null;

        if ($request->filled('edit')) {
            $editing = MarketCategory::query()->find((int) $request->query('edit'));
        }

        $stats = [
            'total' => $categories->count(),
            'active' => $categories->where('is_active', true)->count(),
            'featured' => $categories->where('is_featured', true)->count(),
            'offers' => (int) $categories->sum('offers_count'),
        ];

        $hasFilters = $search !== '' || $status !== 'all' || $featured !== 'all' || $sort !== 'position';

        return view('admin.mingalarpar.categories', compact(
            'categories',
            'visible',
            'rows',
            'boundaries',
            'editing',
            'stats',
            'hierarchy',
            'hasFilters',
            'search',
            'status',
            'featured',
            'sort',
        ));
    }

    public function toggleCategory(Request $request, MarketCategory $category): RedirectResponse
    {
        $validated = $request->validate([
            'field' => ['required', 'in:active,featured'],
        ]);

        $field = $validated['field'] === 'active' ? 'is_active' : 'is_featured';
        $category->forceFill([$field => ! $category->{$field}])->save();

        $state = match ($field) {
            'is_active' => $category->is_active ? 'visible' : 'hidden',
            default => $category->is_featured ? 'featured' : 'no longer featured',
        };

        return back()->with('status', '"'.$category->name.'" is now '.$state.'.');
    }

    public function moveCategory(
        Request $request,
        MarketCategory $category,
        MarketAdminService $admin,
    ): RedirectResponse {
        $validated = $request->validate([
            'direction' => ['required', 'in:up,down'],
        ]);

        $moved = $admin->moveCategory($category, $validated['direction']);

        return back()->with(
            'status',
            $moved
                ? '"'.$category->name.'" moved '.$validated['direction'].'.'
                : '"'.$category->name.'" is already at the '.($validated['direction'] === 'up' ? 'top' : 'bottom').'.',
        );
    }

    /**
     * @param  Collection<int, MarketCategory>  $categories
     * @return Collection<int, array{category: MarketCategory, depth: int, has_children: bool}>
     */
    private function categoryRows(Collection $categories): Collection
    {
        $byParent = $categories->groupBy(fn (MarketCategory $category): int => $category->parent_id ?? 0);
        $rows = collect();
        $seen = [];

        $walk = function (int $parentId, int $depth) use (&$walk, $byParent, $rows, &$seen): void {
            foreach ($byParent->get($parentId, collect()) as $category) {
                if (isset($seen[$category->id])) {
                    continue;
                }

                $seen[$category->id] = true;
                $children = $byParent->get($category->id, collect());

                $rows->push([
                    'category' => $category,
                    'depth' => $depth,
                    'has_children' => $children->isNotEmpty(),
                ]);

                $walk($category->id, $depth + 1);
            }
        };

        $walk(0, 0);

        return $rows;
    }

    public function storeCategory(Request $request, MarketAdminService $admin): RedirectResponse
    {
        $validated = $this->validateCategory($request);

        $category = $admin->createCategory($validated);

        return redirect()
            ->route('admin.mingalarpar.categories')
            ->with('status', 'Created "'.$category->name.'".');
    }

    public function updateCategory(
        Request $request,
        MarketCategory $category,
        MarketAdminService $admin,
    ): RedirectResponse {
        $validated = $this->validateCategory($request, $category);

        $admin->updateCategory($category, $validated);

        return redirect()
            ->route('admin.mingalarpar.categories')
            ->with('status', 'Saved "'.$category->name.'".');
    }

    public function destroyCategory(
        MarketCategory $category,
        MarketAdminService $admin,
    ): RedirectResponse {
        $name = $category->name;
        $admin->deleteCategory($category);

        return redirect()
            ->route('admin.mingalarpar.categories')
            ->with('status', 'Deleted "'.$name.'".');
    }

    public function redemption(MarketRedemption $redemption): View
    {
        $redemption->load([
            'user:id,name,phone',
            'merchant',
            'offer:id,title,slug,merchant_id',
            'location',
            'coupon',
            'validator:id,name',
            'billReviewer:id,name',
            'events.actor:id,name',
        ]);

        $proofUrl = app(MarketBillProofStorage::class)->url($redemption->bill_proof_path);

        return view('admin.mingalarpar.redemption', compact('redemption', 'proofUrl'));
    }

    public function approveRedemptionBill(
        Request $request,
        MarketRedemption $redemption,
        MarketRedemptionService $redemptions,
    ): RedirectResponse {
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $redemptions->approveBill($request->user(), $redemption, $validated['note'] ?? null);

        return back()->with('status', 'Bill approved and savings credited.');
    }

    public function rejectRedemptionBill(
        Request $request,
        MarketRedemption $redemption,
        MarketRedemptionService $redemptions,
    ): RedirectResponse {
        $validated = $request->validate([
            'note' => ['required', 'string', 'max:255'],
        ]);

        $redemptions->rejectBill($request->user(), $redemption, (string) $validated['note']);

        return back()->with('status', 'Bill rejected. The coupon is available again.');
    }

    public function exportRedemptions(Request $request): StreamedResponse
    {
        $status = (string) $request->query('status', 'all');
        $search = trim((string) $request->query('q'));

        $query = MarketRedemption::query()
            ->with(['user:id,name,phone', 'merchant:id,name', 'offer:id,title'])
            ->when(in_array($status, MarketRedemption::STATUSES, true),
                fn (Builder $query) => $query->where('status', $status))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $query->where(fn (Builder $query) => $query
                    ->where('reference', 'like', $like)
                    ->orWhereHas('user', fn (Builder $query) => $query
                        ->where('name', 'like', $like)
                        ->orWhere('phone', 'like', $like))
                    ->orWhereHas('merchant', fn (Builder $query) => $query->where('name', 'like', $like))
                    ->orWhereHas('offer', fn (Builder $query) => $query->where('title', 'like', $like)));
            });

        $this->applyDateRange($query, $request, 'created_at');

        $rows = (function () use ($query): \Generator {
            foreach ($query->with(['user:id,name,phone', 'merchant:id,name', 'offer:id,title'])->lazy(500) as $redemption) {
                yield [
                    $redemption->reference,
                    $redemption->user?->displayName(),
                    $redemption->user?->phone,
                    $redemption->merchant?->name,
                    $redemption->offer?->title,
                    $redemption->status,
                    (int) $redemption->bill_amount,
                    (int) $redemption->discount_amount,
                    $redemption->currency,
                    $redemption->created_at?->toDateTimeString(),
                ];
            }
        })();

        return $this->csvDownload(
            'mingalarpar-redemptions-'.now()->format('Ymd-His').'.csv',
            ['Reference', 'Member', 'Phone', 'Merchant', 'Offer', 'Status', 'Bill', 'Discount', 'Currency', 'Created'],
            $rows,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function validateCategory(Request $request, ?MarketCategory $category = null): array
    {
        return $request->validate([
            'parent_id' => ['nullable', 'integer', 'exists:mingalarpar_market_categories,id'],
            'name' => [$category === null ? 'required' : 'sometimes', 'string', 'max:120'],
            'slug' => [
                'sometimes',
                'nullable',
                'string',
                'max:140',
                'alpha_dash',
                Rule::unique('mingalarpar_market_categories', 'slug')->ignore($category?->id),
            ],
            'description' => ['nullable', 'string', 'max:500'],
            'icon' => ['nullable', 'string', 'max:80'],
            'image_url' => ['nullable', 'url', 'max:500'],
            'position' => ['nullable', 'integer', 'min:0'],
            'is_featured' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);
    }
}
