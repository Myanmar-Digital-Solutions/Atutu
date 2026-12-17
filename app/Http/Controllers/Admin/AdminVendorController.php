<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductReview;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Support\SellerDocumentStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminVendorController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $filters = $this->resolveFilters($request);
        $search = $filters['search'];
        $status = $filters['status'];
        $verified = $filters['verified'];
        $link = $filters['link'];
        $payout = $filters['payout'];

        [$sort] = $this->resolveSort($request, [
            'newest' => 'id',
            'oldest' => 'id',
            'name' => 'name',
            'products' => 'products_count',
            'orders' => 'orders_count',
            'revenue' => 'gross_sales',
            'payout' => 'pending_payout',
        ], 'newest');

        $vendors = $this->filteredVendors($request, $filters)
            ->with('businesses:id,name')
            ->when($sort === 'oldest', fn (Builder $q) => $q->orderBy('id'))
            ->when($sort === 'name', fn (Builder $q) => $q->orderBy('name'))
            ->when($sort === 'products', fn (Builder $q) => $q->orderByDesc('products_count'))
            ->when($sort === 'orders', fn (Builder $q) => $q->orderByDesc('orders_count'))
            ->when($sort === 'revenue', fn (Builder $q) => $q->orderByDesc('gross_sales'))
            ->when($sort === 'payout', fn (Builder $q) => $q->orderByDesc('pending_payout'))
            ->when($sort === 'newest', fn (Builder $q) => $q->orderByDesc('id'))
            ->paginate(100)
            ->withQueryString();

        $totals = [
            'all' => Vendor::query()->count(),
            'active' => Vendor::query()->where('status', Vendor::STATUS_ACTIVE)->count(),
            'pending' => Vendor::query()->where('status', Vendor::STATUS_PENDING)->count(),
            'rejected' => Vendor::query()->where('status', Vendor::STATUS_REJECTED)->count(),
            'suspended' => Vendor::query()->where('status', Vendor::STATUS_SUSPENDED)->count(),
            'verified' => Vendor::query()->where('is_verified', true)->count(),
            'products' => Product::query()->whereNotNull('vendor_id')->count(),
            'orders' => OrderItem::query()->whereNotNull('vendor_id')->distinct()->count('order_id'),
            'gross' => (int) OrderItem::query()->whereNotNull('vendor_id')->sum('line_total'),
            'commission' => (int) OrderItem::query()->whereNotNull('vendor_id')->sum('commission_amount'),
            'earnings' => (int) OrderItem::query()
                ->whereNotNull('vendor_id')
                ->whereIn('payout_status', [OrderItem::PAYOUT_PENDING, OrderItem::PAYOUT_CREDITED])
                ->sum('vendor_amount'),
            'pending_payout' => (int) OrderItem::query()
                ->whereNotNull('vendor_id')
                ->where('payout_status', OrderItem::PAYOUT_PENDING)
                ->sum('vendor_amount'),
        ];

        $series = $this->dailySeries($request, 'vendors', 'created_at', 'COUNT(*)', 14);

        return view('admin.shop.vendors.index', compact(
            'vendors',
            'search',
            'status',
            'verified',
            'link',
            'payout',
            'sort',
            'totals',
            'series',
        ));
    }

    public function exportList(Request $request, AuditLogger $audit): StreamedResponse
    {
        $filters = $this->resolveFilters($request);

        $rows = $this->filteredVendors($request, $filters)
            ->with('businesses:id,name')
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (Vendor $vendor) => [
                $vendor->id,
                $vendor->name,
                $vendor->slug,
                $vendor->user?->displayName(),
                $vendor->user_id,
                $vendor->status,
                $vendor->is_verified ? 'yes' : 'no',
                $vendor->effectiveCommissionRate(),
                $vendor->payout_method,
                (int) $vendor->products_count,
                (int) $vendor->orders_count,
                (int) $vendor->gross_sales,
                (int) $vendor->pending_payout,
                $vendor->businesses->pluck('id')->implode('|'),
                optional($vendor->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.vendors_exported', $request->user(), null, $filters);

        return $this->csvDownload(
            'atutu-vendors-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Name', 'Slug', 'Owner', 'Owner ID', 'Status', 'Verified', 'Commission %', 'Payout method', 'Products', 'Orders', 'Gross sales', 'Pending payout', 'Business IDs', 'Created'],
            $rows,
        );
    }

    private function filteredVendors(Request $request, array $filters): Builder
    {
        $search = $filters['search'];

        $query = Vendor::query()
            ->with('user')
            ->withCount('products')
            ->withCount(['orderItems as orders_count' => fn (Builder $query) => $query->select(DB::raw('count(distinct order_id)'))])
            ->withSum('orderItems as gross_sales', 'line_total')
            ->withSum(
                ['orderItems as pending_payout' => fn (Builder $query) => $query->where('payout_status', OrderItem::PAYOUT_PENDING)],
                'vendor_amount',
            )
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('slug', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhereHas('user', fn (Builder $query) => $query->matchingSearch($search));
                });
            })
            ->when($filters['status'] !== 'all', fn (Builder $query) => $query->where('status', $filters['status']))
            ->when($filters['verified'] === 'verified', fn (Builder $query) => $query->where('is_verified', true))
            ->when($filters['verified'] === 'unverified', fn (Builder $query) => $query->where('is_verified', false))
            ->when($filters['link'] === 'linked', fn (Builder $query) => $query->whereHas('businesses'))
            ->when($filters['link'] === 'unlinked', fn (Builder $query) => $query->whereDoesntHave('businesses'))
            ->when($filters['payout'] !== 'all', fn (Builder $query) => $query->where('payout_method', $filters['payout']));

        return $this->applyDateRange($query, $request, 'created_at');
    }

    /**
     * @return array{search: string, status: string, verified: string, link: string, payout: string}
     */
    private function resolveFilters(Request $request): array
    {
        $filters = [
            'search' => trim((string) $request->query('q')),
            'status' => (string) $request->query('status', 'all'),
            'verified' => (string) $request->query('verified', 'all'),
            'link' => (string) $request->query('link', 'all'),
            'payout' => (string) $request->query('payout', 'all'),
        ];

        if (! in_array($filters['status'], ['all', ...Vendor::STATUSES], true)) {
            $filters['status'] = 'all';
        }

        if (! in_array($filters['verified'], ['all', 'verified', 'unverified'], true)) {
            $filters['verified'] = 'all';
        }

        if (! in_array($filters['link'], ['all', 'linked', 'unlinked'], true)) {
            $filters['link'] = 'all';
        }

        if (! in_array($filters['payout'], ['all', ...Vendor::PAYOUT_METHODS], true)) {
            $filters['payout'] = 'all';
        }

        return $filters;
    }

    public function show(Vendor $vendor): View
    {
        $vendor->load(['user', 'user.wallet', 'businesses']);

        $products = $vendor->products()
            ->with('category')
            ->orderByDesc('id')
            ->paginate(100, ['*'], 'products_page');

        $orders = Order::query()
            ->whereHas('items', fn ($query) => $query->where('vendor_id', $vendor->id))
            ->with(['user', 'items' => fn ($query) => $query->where('vendor_id', $vendor->id)])
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        $stats = [
            'orders' => OrderItem::query()
                ->where('vendor_id', $vendor->id)
                ->distinct()
                ->count('order_id'),
            'sold' => (int) OrderItem::query()->where('vendor_id', $vendor->id)->sum('quantity'),
            'gross' => (int) OrderItem::query()->where('vendor_id', $vendor->id)->sum('line_total'),
            'commission' => (int) OrderItem::query()->where('vendor_id', $vendor->id)->sum('commission_amount'),
            'earnings' => (int) OrderItem::query()
                ->where('vendor_id', $vendor->id)
                ->whereIn('payout_status', [OrderItem::PAYOUT_PENDING, OrderItem::PAYOUT_CREDITED])
                ->sum('vendor_amount'),
        ];

        $payouts = [
            'pending' => (int) OrderItem::query()->where('vendor_id', $vendor->id)->where('payout_status', OrderItem::PAYOUT_PENDING)->sum('vendor_amount'),
            'credited' => (int) OrderItem::query()->where('vendor_id', $vendor->id)->where('payout_status', OrderItem::PAYOUT_CREDITED)->sum('vendor_amount'),
            'reversed' => (int) OrderItem::query()->where('vendor_id', $vendor->id)->where('payout_status', OrderItem::PAYOUT_REVERSED)->sum('vendor_amount'),
        ];

        $topProducts = OrderItem::query()
            ->where('vendor_id', $vendor->id)
            ->selectRaw('product_id, name, SUM(quantity) as units, SUM(line_total) as gross, SUM(vendor_amount) as earnings')
            ->groupBy('product_id', 'name')
            ->orderByDesc('gross')
            ->take(8)
            ->get();

        $reviews = ProductReview::query()
            ->whereHas('product', fn (Builder $query) => $query->where('vendor_id', $vendor->id))
            ->with(['user', 'product'])
            ->latest('id')
            ->take(8)
            ->get();

        // NRC images live on the private disk; admins get a short-lived URL.
        $nrcUrl = app(SellerDocumentStorage::class)->temporaryUrl($vendor->nrc_image_path);

        return view('admin.shop.vendors.show', compact(
            'vendor',
            'products',
            'orders',
            'stats',
            'payouts',
            'topProducts',
            'reviews',
            'nrcUrl',
        ));
    }

    public function edit(Vendor $vendor): View
    {
        $vendor->load('user');

        return view('admin.shop.vendors.edit', compact('vendor'));
    }

    public function update(Request $request, Vendor $vendor, AuditLogger $audit): RedirectResponse
    {
        $this->normalizeSocials($request);

        $providerPayout = implode(',', [
            Vendor::PAYOUT_KBZPAY,
            Vendor::PAYOUT_WAVEPAY,
            Vendor::PAYOUT_BANK,
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'logo_url' => ['nullable', 'url', 'max:500'],
            'phone' => ['nullable', 'string', 'max:40'],
            'viber' => ['nullable', 'string', 'max:40'],
            'telegram' => ['nullable', 'string', 'max:120'],
            'facebook' => ['nullable', 'url', 'max:255'],
            'instagram' => ['nullable', 'url', 'max:255'],
            'tiktok' => ['nullable', 'url', 'max:255'],
            'website' => ['nullable', 'url', 'max:255'],
            'nrc_number' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:120'],
            'payout_method' => ['nullable', Rule::in(Vendor::PAYOUT_METHODS)],
            'payout_account_name' => ['nullable', 'string', 'max:120', 'required_if:payout_method,'.$providerPayout],
            'payout_account_number' => ['nullable', 'string', 'max:60', 'required_if:payout_method,'.$providerPayout],
            'shipping_fee' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'free_shipping_threshold' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'delivery_note' => ['nullable', 'string', 'max:255'],
        ]);

        $vendor->fill($validated);

        // Wallet payouts settle through the Atutu wallet; provider account
        // details would be stale and should not linger in storage.
        if (in_array($vendor->payout_method, [null, Vendor::PAYOUT_WALLET], true)) {
            $vendor->payout_account_name = null;
            $vendor->payout_account_number = null;
        }

        $vendor->save();

        $audit->log('admin.vendor_updated', $request->user(), $vendor, [
            'name' => $vendor->name,
        ]);

        return redirect()
            ->route('admin.vendors.show', $vendor)
            ->with('status', 'Shop "'.$vendor->name.'" was updated.');
    }

    public function searchBusinesses(Request $request, Vendor $vendor): JsonResponse
    {
        $search = trim((string) $request->query('q'));

        if ($search === '') {
            return response()->json(['results' => []]);
        }

        $results = Business::query()
            ->active()
            ->whereNotIn('businesses.id', $vendor->businesses()->pluck('businesses.id'))
            ->where(function (Builder $query) use ($search): void {
                $query->where('name', 'like', "%{$search}%")
                    ->orWhere('slug', 'like', "%{$search}%");
            })
            ->withCount('vendors')
            ->orderByRaw('CASE WHEN name LIKE ? THEN 0 ELSE 1 END', [$search.'%'])
            ->orderBy('name')
            ->limit(20)
            ->get(['businesses.id', 'businesses.name', 'businesses.slug']);

        return response()->json([
            'results' => $results->map(fn (Business $business): array => [
                'id' => $business->id,
                'name' => $business->name,
                'slug' => $business->slug,
                'vendors_count' => (int) $business->vendors_count,
            ])->values(),
        ]);
    }

    public function approve(Request $request, Vendor $vendor, AuditLogger $audit, NotificationService $notifications): RedirectResponse
    {
        if ($vendor->isActive()) {
            return back()->with('status', 'Shop "'.$vendor->name.'" is already active.');
        }

        if (! $vendor->hasPaidRegistrationFee()) {
            return back()->withErrors(['status' => 'This shop has not paid the registration fee yet.']);
        }

        $vendor->forceFill([
            'status' => Vendor::STATUS_ACTIVE,
            'approved_at' => now(),
            'rejected_at' => null,
            'application_note' => null,
        ])->save();

        $audit->log('admin.vendor_approved', $request->user(), $vendor);

        $notifications->notify(
            $vendor->user,
            'vendor.approved',
            'Your shop is approved',
            'Your seller application was approved. You can start listing products now.',
            ['vendor_id' => $vendor->id],
        );

        return back()->with('status', 'Shop "'.$vendor->name.'" is now approved and live.');
    }

    public function reject(Request $request, Vendor $vendor, AuditLogger $audit, NotificationService $notifications): RedirectResponse
    {
        $validated = $request->validate([
            'application_note' => ['required', 'string', 'max:500'],
        ]);

        $vendor->forceFill([
            'status' => Vendor::STATUS_REJECTED,
            'rejected_at' => now(),
            'approved_at' => null,
            'application_note' => $validated['application_note'],
        ])->save();

        $audit->log('admin.vendor_rejected', $request->user(), $vendor, [
            'note' => $validated['application_note'],
        ]);

        $notifications->notify(
            $vendor->user,
            'vendor.rejected',
            'Your seller application needs changes',
            $validated['application_note'],
            ['vendor_id' => $vendor->id],
        );

        return back()->with('status', 'Shop "'.$vendor->name.'" was rejected and the seller was notified.');
    }

    public function updateStatus(
        Request $request,
        Vendor $vendor,
        AuditLogger $audit,
        NotificationService $notifications,
    ): RedirectResponse {
        $validated = $request->validate([
            'status' => ['required', Rule::in(Vendor::STATUSES)],
        ]);

        $vendor->forceFill([
            'status' => $validated['status'],
            'approved_at' => $validated['status'] === Vendor::STATUS_ACTIVE ? ($vendor->approved_at ?? now()) : $vendor->approved_at,
            'rejected_at' => $validated['status'] === Vendor::STATUS_REJECTED ? now() : null,
        ])->save();

        $audit->log('admin.vendor_status_updated', $request->user(), $vendor, [
            'status' => $vendor->status,
        ]);

        $this->notifyStatusChange($vendor, $notifications);

        return back()->with('status', 'Shop "'.$vendor->name.'" is now '.$vendor->status.'.');
    }

    public function bulk(Request $request, AuditLogger $audit, NotificationService $notifications): RedirectResponse
    {
        $validated = $request->validate([
            'action' => ['required', Rule::in(['activate', 'suspend', 'verify', 'unverify'])],
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer', 'exists:vendors,id'],
        ]);

        $affected = 0;

        foreach (Vendor::query()->with('user')->whereKey($this->selectedIds($request))->get() as $vendor) {
            switch ($validated['action']) {
                case 'verify':
                    $vendor->forceFill(['is_verified' => true])->save();
                    $audit->log('admin.vendor_verified', $request->user(), $vendor);
                    break;
                case 'unverify':
                    $vendor->forceFill(['is_verified' => false])->save();
                    $audit->log('admin.vendor_unverified', $request->user(), $vendor);
                    break;
                case 'activate':
                case 'suspend':
                    $activate = $validated['action'] === 'activate';
                    $vendor->forceFill([
                        'status' => $activate ? Vendor::STATUS_ACTIVE : Vendor::STATUS_SUSPENDED,
                        'approved_at' => $activate ? ($vendor->approved_at ?? now()) : $vendor->approved_at,
                    ])->save();
                    $audit->log('admin.vendor_status_updated', $request->user(), $vendor, [
                        'status' => $vendor->status,
                    ]);
                    $this->notifyStatusChange($vendor, $notifications);
                    break;
            }

            $affected++;
        }

        $label = match ($validated['action']) {
            'activate' => 'Activated',
            'suspend' => 'Suspended',
            'verify' => 'Verified',
            'unverify' => 'Removed verification from',
        };

        return back()->with('status', $label.' '.$affected.' shop(s).');
    }

    public function toggleVerification(Request $request, Vendor $vendor, AuditLogger $audit): RedirectResponse
    {
        $verified = ! (bool) $vendor->is_verified;

        $vendor->forceFill([
            'is_verified' => $verified,
            'artist_verified_at' => $verified ? now() : null,
        ])->save();

        $audit->log(
            $verified ? 'admin.vendor_verified' : 'admin.vendor_unverified',
            $request->user(),
            $vendor,
        );

        return back()->with(
            'status',
            $verified
                ? 'Shop "'.$vendor->name.'" now has a verified badge.'
                : 'Verification badge removed from "'.$vendor->name.'".',
        );
    }

    private function normalizeSocials(Request $request): void
    {
        $patched = [];

        foreach (['facebook', 'instagram', 'tiktok', 'website'] as $field) {
            $value = $request->input($field);

            if (! is_string($value) || trim($value) === '') {
                continue;
            }

            $trimmed = trim($value);

            if (! Str::startsWith(strtolower($trimmed), ['http://', 'https://'])) {
                $patched[$field] = 'https://'.ltrim($trimmed, '/');
            }
        }

        if ($patched !== []) {
            $request->merge($patched);
        }
    }

    private function notifyStatusChange(Vendor $vendor, NotificationService $notifications): void
    {
        if ($vendor->user === null) {
            return;
        }

        $body = match ($vendor->status) {
            Vendor::STATUS_ACTIVE => 'Your products are visible in the shop again.',
            Vendor::STATUS_PENDING => 'Your application is waiting for review.',
            Vendor::STATUS_REJECTED => 'Your application was rejected. Update it and resubmit.',
            default => 'Your products are hidden from the shop while the suspension is active.',
        };

        $notifications->notify(
            $vendor->user,
            'vendor.status',
            'Your shop is now '.$vendor->status,
            $body,
            ['vendor_id' => $vendor->id, 'status' => $vendor->status],
        );
    }

    public function updateCommission(Request $request, Vendor $vendor, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'commission_rate' => ['nullable', 'integer', 'min:0', 'max:100'],
        ]);

        $vendor->forceFill(['commission_rate' => $validated['commission_rate'] ?? null])->save();

        $audit->log('admin.vendor_commission_updated', $request->user(), $vendor, [
            'commission_rate' => $vendor->commission_rate,
        ]);

        $rate = $vendor->effectiveCommissionRate();
        $message = $vendor->hasCommissionOverride()
            ? 'Commission for "'.$vendor->name.'" is now '.$rate.'%.'
            : '"'.$vendor->name.'" now uses the platform fee of '.$rate.'%.';

        return back()->with('status', $message);
    }

    public function linkBusiness(Request $request, Vendor $vendor, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'business_ids' => ['required', 'array', 'min:1', 'max:50'],
            'business_ids.*' => ['integer', 'exists:businesses,id'],
        ]);

        $businesses = Business::query()
            ->active()
            ->whereKey($validated['business_ids'])
            ->orderBy('name')
            ->get();

        if ($businesses->count() !== count(array_unique($validated['business_ids']))) {
            return back()->withErrors(['business_ids' => 'Choose active businesses only.']);
        }

        $existing = $vendor->businesses()->pluck('businesses.id')->all();
        $new = $businesses->reject(fn (Business $business): bool => in_array($business->id, $existing, true));

        $vendor->businesses()->syncWithoutDetaching($businesses->pluck('id')->all());

        foreach ($new as $business) {
            $audit->log('admin.vendor_business_linked', $request->user(), $vendor, [
                'business_id' => $business->id,
                'business_slug' => $business->slug,
            ]);
        }

        if ($new->isEmpty()) {
            return back()->with('status', 'Those businesses are already linked to "'.$vendor->name.'".');
        }

        return back()->with(
            'status',
            $new->count().' business link(s) added to "'.$vendor->name.'": '.$new->pluck('name')->implode(', ').'.'
        );
    }

    public function unlinkBusiness(Request $request, Vendor $vendor, Business $business, AuditLogger $audit): RedirectResponse
    {
        if (! $vendor->businesses()->whereKey($business->id)->exists()) {
            return back()->withErrors(['business_ids' => 'This shop is not linked to that business.']);
        }

        $vendor->businesses()->detach($business->id);

        $audit->log('admin.vendor_business_unlinked', $request->user(), $vendor, [
            'business_id' => $business->id,
            'business_slug' => $business->slug,
        ]);

        return back()->with('status', 'Shop "'.$vendor->name.'" is no longer linked to "'.$business->name.'".');
    }
}
