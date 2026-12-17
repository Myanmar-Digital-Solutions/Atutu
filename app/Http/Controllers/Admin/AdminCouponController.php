<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Coupon;
use App\Modules\Shop\Models\CouponRedemption;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ShopCategory;
use App\Modules\Shop\Models\Vendor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminCouponController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');
        $scope = (string) $request->query('scope', 'all');
        $issuer = (string) $request->query('issuer', 'all');

        if (! in_array($status, ['all', 'active', 'inactive', 'expired', 'upcoming'], true)) {
            $status = 'all';
        }

        if (! in_array($scope, ['all', ...Coupon::SCOPES], true)) {
            $scope = 'all';
        }

        if (! in_array($issuer, ['all', ...Coupon::ISSUERS], true)) {
            $issuer = 'all';
        }

        [$sort] = $this->resolveSort($request, [
            'newest' => 'id',
            'oldest' => 'id',
            'code' => 'code',
            'used' => 'used_count',
            'expiring' => 'ends_at',
        ], 'newest');

        $coupons = $this->filteredCoupons($request, $search, $status, $scope, $issuer)
            ->when($sort === 'oldest', fn (Builder $q) => $q->orderBy('id'))
            ->when($sort === 'code', fn (Builder $q) => $q->orderBy('code'))
            ->when($sort === 'used', fn (Builder $q) => $q->orderByDesc('used_count'))
            ->when($sort === 'expiring', fn (Builder $q) => $q->orderBy('ends_at'))
            ->when($sort === 'newest', fn (Builder $q) => $q->orderByDesc('id'))
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'all' => Coupon::query()->count(),
            'active' => Coupon::query()->active()->count(),
            'paused' => Coupon::query()->where('is_active', false)->count(),
            'expired' => Coupon::query()->whereNotNull('ends_at')->where('ends_at', '<', now())->count(),
            'upcoming' => Coupon::query()->whereNotNull('starts_at')->where('starts_at', '>', now())->count(),
            'expiring_7d' => Coupon::query()->where('is_active', true)->whereNotNull('ends_at')
                ->whereBetween('ends_at', [now(), now()->addDays(7)])->count(),
            'redemptions' => (int) CouponRedemption::query()->count(),
            'discount_given' => (int) CouponRedemption::query()->sum('discount_amount'),
            'platform_issued' => Coupon::query()->where('issuer', Coupon::ISSUER_PLATFORM)->count(),
            'vendor_issued' => Coupon::query()->where('issuer', Coupon::ISSUER_VENDOR)->count(),
        ];

        $scopeBreakdown = Coupon::query()
            ->selectRaw('applies_to, COUNT(*) as total')
            ->groupBy('applies_to')
            ->pluck('total', 'applies_to')
            ->map(fn ($total, $key) => ['label' => ucfirst((string) $key), 'value' => (int) $total])
            ->values();

        $series = $this->dailySeries($request, 'coupon_redemptions', 'created_at', 'COUNT(*)', 14);

        return view('admin.promotions.coupons.index', compact(
            'coupons',
            'search',
            'status',
            'scope',
            'issuer',
            'sort',
            'stats',
            'scopeBreakdown',
            'series',
        ));
    }

    public function exportList(Request $request, AuditLogger $audit): StreamedResponse
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');
        $scope = (string) $request->query('scope', 'all');
        $issuer = (string) $request->query('issuer', 'all');

        $rows = $this->filteredCoupons($request, $search, $status, $scope, $issuer)
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (Coupon $coupon) => [
                $coupon->id,
                $coupon->code,
                $coupon->name,
                $coupon->issuer,
                $coupon->type,
                $coupon->value,
                $coupon->applies_to,
                $coupon->min_subtotal,
                $coupon->used_count,
                $coupon->usage_limit,
                $coupon->is_active ? 'active' : 'paused',
                optional($coupon->starts_at)->toDateTimeString(),
                optional($coupon->ends_at)->toDateTimeString(),
                optional($coupon->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.coupons_exported', $request->user(), null, [
            'search' => $search,
            'status' => $status,
            'issuer' => $issuer,
        ]);

        return $this->csvDownload(
            'atutu-coupons-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Code', 'Name', 'Issuer', 'Type', 'Value', 'Scope', 'Min spend', 'Used', 'Limit', 'Status', 'Starts', 'Ends', 'Created'],
            $rows,
        );
    }

    public function show(Coupon $coupon): View
    {
        $coupon->load(['category', 'product', 'vendor', 'creator']);

        $redemptions = $coupon->redemptions()
            ->with(['user', 'order'])
            ->latest('id')
            ->paginate(100);

        return view('admin.promotions.coupons.show', [
            'coupon' => $coupon,
            'redemptions' => $redemptions,
            'stats' => [
                'redemptions' => $coupon->redemptions()->count(),
                'discount_given' => (int) $coupon->redemptions()->sum('discount_amount'),
                'unique_users' => (int) $coupon->redemptions()->distinct()->count('user_id'),
                'remaining' => $coupon->usage_limit === null
                    ? null
                    : max(0, (int) $coupon->usage_limit - (int) $coupon->used_count),
            ],
        ]);
    }

    public function toggle(Request $request, Coupon $coupon, AuditLogger $audit): RedirectResponse
    {
        $coupon->forceFill(['is_active' => ! $coupon->is_active])->save();

        $audit->log('admin.coupon_toggled', $request->user(), $coupon, [
            'code' => $coupon->code,
            'is_active' => $coupon->is_active,
        ]);

        return back()->with('status', 'Coupon "'.$coupon->code.'" is now '.($coupon->is_active ? 'active' : 'paused').'.');
    }

    /**
     * @return Builder<Coupon>
     */
    private function filteredCoupons(
        Request $request,
        string $search,
        string $status,
        string $scope,
        string $issuer = 'all',
    ): Builder {
        $query = Coupon::query()
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('code', 'like', '%'.$search.'%')
                        ->orWhere('name', 'like', '%'.$search.'%');
                });
            })
            ->when($status === 'active', fn (Builder $query) => $query->active())
            ->when($status === 'inactive', fn (Builder $query) => $query->where('is_active', false))
            ->when($status === 'expired', fn (Builder $query) => $query
                ->whereNotNull('ends_at')
                ->where('ends_at', '<', now()))
            ->when($status === 'upcoming', fn (Builder $query) => $query
                ->whereNotNull('starts_at')
                ->where('starts_at', '>', now()))
            ->when($scope !== 'all', fn (Builder $query) => $query->where('applies_to', $scope))
            ->when($issuer !== 'all', fn (Builder $query) => $query->where('issuer', $issuer));

        return $this->applyDateRange($query, $request, 'created_at');
    }

    public function create(Request $request): View
    {
        $vendorId = $request->integer('vendor_id') ?: null;

        return view('admin.promotions.coupons.form', [
            'coupon' => new Coupon([
                'issuer' => $vendorId === null ? Coupon::ISSUER_PLATFORM : Coupon::ISSUER_VENDOR,
                'type' => Coupon::TYPE_PERCENT,
                'value' => 10,
                'min_subtotal' => 0,
                'per_user_limit' => 1,
                'members_only' => false,
                'applies_to' => $vendorId === null ? Coupon::APPLIES_ALL : Coupon::APPLIES_VENDOR,
                'vendor_id' => $vendorId,
                'is_active' => true,
            ]),
            'categories' => ShopCategory::query()->orderBy('name')->get(),
            'products' => Product::query()->orderBy('name')->limit(200)->get(['id', 'name']),
            'vendors' => Vendor::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request, AuditLogger $audit): RedirectResponse
    {
        $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);

        $coupon = Coupon::query()->create($this->validated($request) + [
            'created_by' => $request->user()->id,
        ]);

        $audit->log('admin.coupon_created', $request->user(), $coupon, [
            'code' => $coupon->code,
            'value' => $coupon->value,
            'issuer' => $coupon->issuer,
        ]);

        return redirect()
            ->route('admin.coupons.index')
            ->with('status', 'Coupon "'.$coupon->code.'" created.');
    }

    public function edit(Coupon $coupon): View
    {
        return view('admin.promotions.coupons.form', [
            'coupon' => $coupon,
            'categories' => ShopCategory::query()->orderBy('name')->get(),
            'products' => Product::query()->orderBy('name')->limit(200)->get(['id', 'name']),
            'vendors' => Vendor::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function update(Request $request, Coupon $coupon, AuditLogger $audit): RedirectResponse
    {
        $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);

        $coupon->fill($this->validated($request, $coupon))->save();

        $audit->log('admin.coupon_updated', $request->user(), $coupon, [
            'code' => $coupon->code,
            'value' => $coupon->value,
        ]);

        return redirect()
            ->route('admin.coupons.index')
            ->with('status', 'Coupon "'.$coupon->code.'" updated.');
    }

    public function destroy(Request $request, Coupon $coupon, AuditLogger $audit): RedirectResponse
    {
        if ($coupon->redemptions()->exists() || (int) $coupon->used_count > 0) {
            $coupon->forceFill(['is_active' => false])->save();

            $audit->log('admin.coupon_paused_instead_of_deleted', $request->user(), $coupon, [
                'code' => $coupon->code,
                'used_count' => $coupon->used_count,
            ]);

            return back()->with(
                'status',
                'Coupon "'.$coupon->code.'" has redemption history, so it was paused instead of deleted.',
            );
        }

        $audit->log('admin.coupon_deleted', $request->user(), $coupon, ['code' => $coupon->code]);

        $coupon->delete();

        return back()->with('status', 'Coupon "'.$coupon->code.'" removed.');
    }

    public function duplicate(Request $request, Coupon $coupon, AuditLogger $audit): RedirectResponse
    {
        $copy = $coupon->replicate();
        $copy->code = $this->copyCode($coupon->code);
        $copy->name = Str::limit($coupon->name.' (copy)', 120, '');
        $copy->used_count = 0;
        $copy->is_active = false;
        $copy->created_by = $request->user()->id;
        $copy->save();

        $audit->log('admin.coupon_duplicated', $request->user(), $copy, [
            'source_code' => $coupon->code,
            'code' => $copy->code,
        ]);

        return redirect()
            ->route('admin.coupons.edit', $copy)
            ->with('status', 'Coupon "'.$coupon->code.'" duplicated as "'.$copy->code.'". It starts paused.');
    }

    public function bulk(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'exists:coupons,id'],
            'action' => ['required', Rule::in(['activate', 'pause'])],
        ]);

        $count = Coupon::query()
            ->whereIn('id', $validated['ids'])
            ->update(['is_active' => $validated['action'] === 'activate']);

        $audit->log('admin.coupons_bulk_updated', $request->user(), null, [
            'ids' => $validated['ids'],
            'action' => $validated['action'],
            'count' => $count,
        ]);

        return back()->with('status', number_format($count).' coupon(s) '.$validated['action'].'d.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Coupon $coupon = null): array
    {
        $isNew = $coupon === null;

        // Vendor-issued coupons always discount that seller's catalog, so the
        // scope selector is forced before validation runs.
        if ($request->input('issuer') === Coupon::ISSUER_VENDOR) {
            $request->merge(['applies_to' => Coupon::APPLIES_VENDOR]);
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40', Rule::unique('coupons', 'code')->ignore($coupon?->id)],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'issuer' => ['nullable', Rule::in(Coupon::ISSUERS)],
            'type' => ['required', Rule::in(Coupon::TYPES)],
            'value' => ['required', 'integer', 'min:1', $request->input('type') === Coupon::TYPE_PERCENT ? 'max:100' : 'max:100000000'],
            'min_subtotal' => ['nullable', 'integer', 'min:0'],
            'max_discount' => ['nullable', 'integer', 'min:1'],
            'usage_limit' => ['nullable', 'integer', 'min:1'],
            'per_user_limit' => ['required', 'integer', 'min:1', 'max:100'],
            'members_only' => ['nullable', 'boolean'],
            'applies_to' => ['required', Rule::in(Coupon::SCOPES)],
            'shop_category_id' => ['nullable', 'integer', 'exists:shop_categories,id', 'required_if:applies_to,category'],
            'product_id' => ['nullable', 'integer', 'exists:products,id', 'required_if:applies_to,product'],
            'vendor_id' => ['nullable', 'integer', 'exists:vendors,id', 'required_if:applies_to,vendor', 'required_if:issuer,vendor'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $validated['issuer'] = $validated['issuer']
            ?? ($coupon?->issuer ?? Coupon::ISSUER_PLATFORM);

        if ($validated['issuer'] === Coupon::ISSUER_VENDOR) {
            $validated['applies_to'] = Coupon::APPLIES_VENDOR;
        }

        if ($coupon !== null
            && ($validated['usage_limit'] ?? null) !== null
            && (int) $validated['usage_limit'] < (int) $coupon->used_count) {
            throw ValidationException::withMessages([
                'usage_limit' => ['The usage limit cannot be lower than the '.number_format($coupon->used_count).' redemptions already made.'],
            ]);
        }

        $validated['min_subtotal'] = (int) ($validated['min_subtotal'] ?? 0);
        $validated['per_user_limit'] = (int) $validated['per_user_limit'];
        $validated['members_only'] = (bool) ($validated['members_only'] ?? false);
        $validated['is_active'] = $isNew
            ? (bool) ($validated['is_active'] ?? true)
            : (bool) ($validated['is_active'] ?? false);
        $validated['shop_category_id'] = $validated['applies_to'] === Coupon::APPLIES_CATEGORY
            ? $validated['shop_category_id'] : null;
        $validated['product_id'] = $validated['applies_to'] === Coupon::APPLIES_PRODUCT
            ? $validated['product_id'] : null;
        $validated['vendor_id'] = $validated['applies_to'] === Coupon::APPLIES_VENDOR
            ? $validated['vendor_id'] : null;

        return $validated;
    }

    private function copyCode(string $code): string
    {
        $base = Str::limit($code, 32, '');
        $candidate = $base.'-COPY';
        $suffix = 2;

        while (Coupon::query()->where('code', $candidate)->exists()) {
            $candidate = Str::limit($base, 34, '').'-'.$suffix++;
        }

        return $candidate;
    }
}
