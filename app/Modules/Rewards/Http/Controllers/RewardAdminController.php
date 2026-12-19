<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Http\Controllers;

use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Rewards\Models\RewardCityCashAccount;
use App\Modules\Rewards\Models\RewardCityCashLedger;
use App\Modules\Rewards\Models\RewardEarning;
use App\Modules\Rewards\Models\RewardGift;
use App\Modules\Rewards\Models\RewardMemberCard;
use App\Modules\Rewards\Models\RewardMerchant;
use App\Modules\Rewards\Models\RewardOutlet;
use App\Modules\Rewards\Models\RewardPointBatch;
use App\Modules\Rewards\Models\RewardTelcoTopup;
use App\Modules\Rewards\Models\RewardVoucher;
use App\Modules\Rewards\Services\RewardCityCashService;
use App\Modules\Rewards\Services\RewardMemberCardService;
use App\Modules\Rewards\Services\RewardPointsService;
use App\Modules\Rewards\Services\RewardTelcoService;
use App\Modules\Rewards\Services\RewardVoucherService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The staff side of the programme: record an in-store purchase against a card,
 * issue or cancel vouchers, adjust City Cash, and close the books on points that
 * expired or on top-ups the operator never delivered.
 */
class RewardAdminController extends Controller
{
    public function __construct(
        private readonly RewardPointsService $points,
        private readonly RewardCityCashService $cityCash,
        private readonly RewardVoucherService $vouchers,
        private readonly RewardMemberCardService $cards,
        private readonly RewardTelcoService $telco,
        private readonly AuditLogger $audit,
    ) {}

    public function summary(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $expiringThisMonth = (int) RewardPointBatch::query()
            ->where('status', RewardPointBatch::STATUS_OPEN)
            ->where('points', '>', 0)
            ->whereBetween('expires_at', [now(), now()->endOfMonth()])
            ->sum('points');

        return response()->json([
            'data' => [
                'points' => [
                    'balance' => (int) LoyaltyAccount::query()->sum('points_balance'),
                    'outstanding' => (int) RewardPointBatch::query()
                        ->where('status', RewardPointBatch::STATUS_OPEN)
                        ->where('points', '>', 0)
                        ->sum('points'),
                    'expiring_this_month' => $expiringThisMonth,
                    'expired_lifetime' => (int) RewardPointBatch::query()
                        ->where('status', RewardPointBatch::STATUS_EXPIRED)
                        ->sum('original_points'),
                ],
                'earnings' => [
                    'count' => RewardEarning::query()->count(),
                    'points' => (int) RewardEarning::query()->sum('points'),
                    'amount' => (int) RewardEarning::query()->sum('amount'),
                ],
                'vouchers' => [
                    'issued' => RewardVoucher::query()->where('status', RewardVoucher::STATUS_ISSUED)->count(),
                    'redeemed' => RewardVoucher::query()->where('status', RewardVoucher::STATUS_REDEEMED)->count(),
                    'expired' => RewardVoucher::query()->where('status', RewardVoucher::STATUS_EXPIRED)->count(),
                    'cancelled' => RewardVoucher::query()->where('status', RewardVoucher::STATUS_CANCELLED)->count(),
                ],
                'city_cash' => [
                    'liability' => (int) RewardCityCashAccount::query()->sum('balance'),
                    'credits' => (int) RewardCityCashLedger::query()->credits()->sum('amount'),
                    'debits' => (int) RewardCityCashLedger::query()->debits()->sum('amount'),
                ],
                'topups' => [
                    'pending' => RewardTelcoTopup::query()->where('status', RewardTelcoTopup::STATUS_PENDING)->count(),
                    'delivered' => RewardTelcoTopup::query()->where('status', RewardTelcoTopup::STATUS_DELIVERED)->count(),
                    'failed' => RewardTelcoTopup::query()->where('status', RewardTelcoTopup::STATUS_FAILED)->count(),
                ],
                'members' => [
                    'active_cards' => RewardMemberCard::query()->where('status', RewardMemberCard::STATUS_ACTIVE)->count(),
                    'members_with_points' => LoyaltyAccount::query()
                        ->where('points_balance', '>', 0)
                        ->count(),
                ],
                'catalogue' => [
                    'merchants' => RewardMerchant::query()->where('is_active', true)->count(),
                    'outlets' => RewardOutlet::query()->where('is_active', true)->count(),
                    'gifts' => RewardGift::query()->where('is_active', true)->count(),
                ],
            ],
        ]);
    }

    /**
     * Record an in-store purchase. The receipt reference is unique per member, so
     * a double-submitted form cannot mint points twice.
     */
    public function storeEarning(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'user_id' => ['nullable', 'integer', 'min:1'],
            'card_number' => ['nullable', 'string', 'max:24'],
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'merchant' => ['nullable', 'string', 'max:60'],
            'outlet_id' => ['nullable', 'integer', 'min:1'],
            'reference' => ['required', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:255'],
            'earned_at' => ['nullable', 'date'],
        ]);

        $member = $this->resolveMember($request, $validated);

        if (! isset($validated['merchant'])) {
            throw ValidationException::withMessages(['merchant' => ['Choose the brand the purchase was made at.']]);
        }

        $merchant = RewardMerchant::query()->where('slug', $validated['merchant'])->where('is_active', true)->first();

        if ($merchant === null) {
            throw ValidationException::withMessages(['merchant' => ['That brand is not in the programme.']]);
        }

        $outlet = isset($validated['outlet_id'])
            ? RewardOutlet::query()->where('id', $validated['outlet_id'])->where('merchant_id', $merchant->id)->first()
            : null;

        $earning = $this->points->recordEarning(
            $member,
            (int) $validated['amount'],
            trim($validated['reference']),
            $merchant,
            $outlet,
            $request->user(),
            $validated['note'] ?? null,
        );

        $this->audit->log('admin.reward_earning_recorded', $request->user(), $earning, [
            'member_id' => $member->id,
            'amount' => $earning->amount,
            'points' => $earning->points,
            'reference' => $earning->source_reference,
        ]);

        return response()->json([
            'data' => $this->earningPayload($earning->load(['merchant:id,slug,name,name_my', 'outlet:id,name'])),
            'message' => number_format((int) $earning->points).' points added.',
            'meta' => ['points_balance' => $this->points->balance($member)],
        ]);
    }

    public function earnings(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'merchant' => ['nullable', 'string', 'max:60'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'before_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $limit = (int) ($validated['limit'] ?? 30);

        $earnings = RewardEarning::query()
            ->with(['merchant:id,slug,name', 'outlet:id,name', 'user:id,name'])
            ->when(isset($validated['merchant']), fn (Builder $query) => $query->whereHas('merchant', fn (Builder $inner) => $inner->where('slug', $validated['merchant'])))
            ->when(isset($validated['before_id']), fn (Builder $query) => $query->where('id', '<', (int) $validated['before_id']))
            ->latest('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $earnings->count() > $limit;
        $page = $earnings->take($limit);

        return response()->json([
            'data' => $page->map(fn (RewardEarning $earning) => $this->earningPayload($earning))->values()->all(),
            'next_before_id' => $hasMore && $page->isNotEmpty() ? (int) $page->last()->id : null,
        ]);
    }

    public function merchants(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $merchants = RewardMerchant::query()
            ->withCount(['outlets' => fn (Builder $query) => $query->where('is_active', true)])
            ->orderBy('position')
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => $merchants->map(fn (RewardMerchant $merchant) => $this->merchantPayload($merchant))->values()->all(),
        ]);
    }

    public function storeMerchant(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'slug' => ['required', 'string', 'max:60', 'alpha_dash', Rule::unique('reward_merchants', 'slug')],
            'name' => ['required', 'string', 'max:120'],
            'name_my' => ['nullable', 'string', 'max:160'],
            'kind' => ['nullable', Rule::in(RewardMerchant::KINDS)],
            'summary' => ['nullable', 'string', 'max:500'],
            'summary_my' => ['nullable', 'string', 'max:500'],
            'earn_amount' => ['nullable', 'integer', 'min:1'],
            'points_per_amount' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'discount_percent' => ['nullable', 'integer', 'min:0', 'max:100'],
            'redeem_enabled' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'position' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'logo_path' => ['nullable', 'string', 'max:320'],
        ]);

        $merchant = RewardMerchant::query()->create([
            'slug' => $validated['slug'],
            'name' => $validated['name'],
            'name_my' => $validated['name_my'] ?? null,
            'kind' => $validated['kind'] ?? RewardMerchant::KIND_OTHER,
            'summary' => $validated['summary'] ?? null,
            'summary_my' => $validated['summary_my'] ?? null,
            'earn_amount' => $validated['earn_amount'] ?? null,
            'points_per_amount' => $validated['points_per_amount'] ?? null,
            'discount_percent' => $validated['discount_percent'] ?? null,
            'redeem_enabled' => (bool) ($validated['redeem_enabled'] ?? true),
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'position' => (int) ($validated['position'] ?? 0),
            'logo_path' => $validated['logo_path'] ?? null,
        ]);

        $this->audit->log('admin.reward_merchant_created', $request->user(), $merchant, $validated);

        return response()->json(['data' => $this->merchantPayload($merchant)]);
    }

    public function updateMerchant(Request $request, RewardMerchant $merchant): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'name_my' => ['nullable', 'string', 'max:160'],
            'kind' => ['nullable', Rule::in(RewardMerchant::KINDS)],
            'summary' => ['nullable', 'string', 'max:500'],
            'summary_my' => ['nullable', 'string', 'max:500'],
            'earn_amount' => ['nullable', 'integer', 'min:1'],
            'points_per_amount' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'discount_percent' => ['nullable', 'integer', 'min:0', 'max:100'],
            'redeem_enabled' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'position' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'logo_path' => ['nullable', 'string', 'max:320'],
        ]);

        $merchant->fill($validated)->save();

        $this->audit->log('admin.reward_merchant_updated', $request->user(), $merchant, $validated);

        return response()->json([
            'data' => $this->merchantPayload($merchant->refresh()->loadCount(['outlets' => fn (Builder $query) => $query->where('is_active', true)])),
        ]);
    }

    public function outlets(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $outlets = RewardOutlet::query()
            ->with('merchant:id,slug,name')
            ->when($request->filled('merchant'), fn (Builder $query) => $query->whereHas('merchant', fn (Builder $inner) => $inner->where('slug', (string) $request->query('merchant'))))
            ->orderBy('position')
            ->orderBy('name')
            ->limit(500)
            ->get();

        return response()->json([
            'data' => $outlets->map(fn (RewardOutlet $outlet) => $this->outletPayload($outlet))->values()->all(),
        ]);
    }

    public function storeOutlet(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'merchant' => ['required', 'string', 'max:60'],
            'name' => ['required', 'string', 'max:160'],
            'name_my' => ['nullable', 'string', 'max:200'],
            'city' => ['nullable', 'string', 'max:80'],
            'address' => ['nullable', 'string', 'max:320'],
            'phone' => ['nullable', 'string', 'max:40'],
            'is_active' => ['nullable', 'boolean'],
            'position' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);

        $merchant = RewardMerchant::query()->where('slug', $validated['merchant'])->first();

        if ($merchant === null) {
            throw ValidationException::withMessages(['merchant' => ['That brand is not in the programme.']]);
        }

        $outlet = RewardOutlet::query()->create([
            'merchant_id' => $merchant->id,
            'name' => $validated['name'],
            'name_my' => $validated['name_my'] ?? null,
            'city' => $validated['city'] ?? null,
            'address' => $validated['address'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'position' => (int) ($validated['position'] ?? 0),
        ]);

        $this->audit->log('admin.reward_outlet_created', $request->user(), $outlet, $validated);

        return response()->json(['data' => $this->outletPayload($outlet->load('merchant:id,slug,name'))]);
    }

    public function updateOutlet(Request $request, RewardOutlet $outlet): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:160'],
            'name_my' => ['nullable', 'string', 'max:200'],
            'city' => ['nullable', 'string', 'max:80'],
            'address' => ['nullable', 'string', 'max:320'],
            'phone' => ['nullable', 'string', 'max:40'],
            'is_active' => ['nullable', 'boolean'],
            'position' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);

        $outlet->fill($validated)->save();

        $this->audit->log('admin.reward_outlet_updated', $request->user(), $outlet, $validated);

        return response()->json(['data' => $this->outletPayload($outlet->load('merchant:id,slug,name'))]);
    }

    public function vouchers(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['all', ...RewardVoucher::STATUSES])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'before_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $limit = (int) ($validated['limit'] ?? 30);

        $vouchers = RewardVoucher::query()
            ->with(['merchant:id,slug,name', 'outlet:id,name', 'user:id,name'])
            ->when(isset($validated['status']) && $validated['status'] !== 'all', fn (Builder $query) => $query->where('status', $validated['status']))
            ->when($request->filled('q'), fn (Builder $query) => $query->where('code', 'like', '%'.trim((string) $request->query('q')).'%'))
            ->when(isset($validated['before_id']), fn (Builder $query) => $query->where('id', '<', (int) $validated['before_id']))
            ->latest('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $vouchers->count() > $limit;
        $page = $vouchers->take($limit);

        return response()->json([
            'data' => $page->map(fn (RewardVoucher $voucher) => $this->vouchers->payload($voucher) + [
                'member' => $voucher->user !== null ? ['id' => (int) $voucher->user->id, 'name' => $voucher->user->name] : null,
            ])->values()->all(),
            'next_before_id' => $hasMore && $page->isNotEmpty() ? (int) $page->last()->id : null,
        ]);
    }

    public function storeVoucher(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'user_id' => ['nullable', 'integer', 'min:1'],
            'merchant' => ['nullable', 'string', 'max:60'],
            'outlet_id' => ['nullable', 'integer', 'min:1'],
            'kind' => ['nullable', Rule::in(RewardVoucher::KINDS)],
            'title' => ['required', 'string', 'max:160'],
            'title_my' => ['nullable', 'string', 'max:200'],
            'body' => ['nullable', 'string', 'max:500'],
            'value_amount' => ['nullable', 'integer', 'min:0'],
            'value_points' => ['nullable', 'integer', 'min:0'],
            'points_cost' => ['nullable', 'integer', 'min:0'],
            'min_spend' => ['nullable', 'integer', 'min:0'],
            'expires_at' => ['nullable', 'date'],
            'issued_by' => ['nullable', Rule::in(RewardVoucher::ISSUERS)],
        ]);

        $user = isset($validated['user_id']) ? User::query()->find($validated['user_id']) : null;

        if (isset($validated['user_id']) && $user === null) {
            throw ValidationException::withMessages(['user_id' => ['That member does not exist.']]);
        }

        $merchant = isset($validated['merchant'])
            ? RewardMerchant::query()->where('slug', $validated['merchant'])->first()
            : null;

        if (isset($validated['merchant']) && $merchant === null) {
            throw ValidationException::withMessages(['merchant' => ['That brand is not in the programme.']]);
        }

        $outlet = isset($validated['outlet_id'])
            ? RewardOutlet::query()->where('id', $validated['outlet_id'])->first()
            : null;

        $voucher = $this->vouchers->issue(
            $user,
            $validated,
            $merchant,
            $outlet,
            (string) ($validated['issued_by'] ?? RewardVoucher::ISSUER_ADMIN),
            'admin:'.$request->user()?->id,
        );

        $this->audit->log('admin.reward_voucher_issued', $request->user(), $voucher, [
            'member_id' => $voucher->user_id,
            'kind' => $voucher->kind,
            'value_amount' => $voucher->value_amount,
            'value_points' => $voucher->value_points,
        ]);

        return response()->json(['data' => $this->vouchers->payload($voucher)]);
    }

    public function cancelVoucher(Request $request, RewardVoucher $voucher): JsonResponse
    {
        $this->authorizeAdmin($request);

        $cancelled = $this->vouchers->cancel($voucher);

        $this->audit->log('admin.reward_voucher_cancelled', $request->user(), $cancelled);

        return response()->json(['data' => $this->vouchers->payload($cancelled)]);
    }

    public function adjustCityCash(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'user_id' => ['nullable', 'integer', 'min:1'],
            'card_number' => ['nullable', 'string', 'max:24'],
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'direction' => ['required', Rule::in([RewardCityCashLedger::DIRECTION_CREDIT, RewardCityCashLedger::DIRECTION_DEBIT])],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $member = $this->resolveMember($request, $validated);

        $ledger = $validated['direction'] === RewardCityCashLedger::DIRECTION_CREDIT
            ? $this->cityCash->credit(
                $member,
                (int) $validated['amount'],
                RewardCityCashLedger::REASON_ADMIN_GRANT,
                null,
                null,
                $validated['note'] ?? null,
            )
            : $this->cityCash->debit(
                $member,
                (int) $validated['amount'],
                RewardCityCashLedger::REASON_ADMIN_DEDUCT,
                null,
                null,
                $validated['note'] ?? null,
            );

        $this->audit->log('admin.reward_city_cash_adjusted', $request->user(), $ledger, [
            'member_id' => $member->id,
            'amount' => $ledger->amount,
            'direction' => $ledger->direction,
        ]);

        return response()->json([
            'data' => $this->cityCash->ledgerPayload($ledger),
            'message' => number_format((int) $ledger->amount).' '.$this->cityCash->currency().' adjusted.',
            'meta' => ['balance' => $this->cityCash->balance($member)],
        ]);
    }

    public function topups(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['all', ...RewardTelcoTopup::STATUSES])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'before_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $limit = (int) ($validated['limit'] ?? 30);

        $topups = RewardTelcoTopup::query()
            ->with(['operator:id,slug,name', 'user:id,name'])
            ->when(isset($validated['status']) && $validated['status'] !== 'all', fn (Builder $query) => $query->where('status', $validated['status']))
            ->when(isset($validated['before_id']), fn (Builder $query) => $query->where('id', '<', (int) $validated['before_id']))
            ->latest('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $topups->count() > $limit;
        $page = $topups->take($limit);

        return response()->json([
            'data' => $page->map(fn (RewardTelcoTopup $topup) => [
                'id' => (int) $topup->id,
                'member' => $topup->user !== null ? ['id' => (int) $topup->user->id, 'name' => $topup->user->name] : null,
                'operator' => $topup->operator?->name,
                'phone' => $topup->phone,
                'amount' => (int) $topup->amount,
                'status' => $topup->status,
                'created_at' => $topup->created_at?->toIso8601String(),
            ])->values()->all(),
            'next_before_id' => $hasMore && $page->isNotEmpty() ? (int) $page->last()->id : null,
        ]);
    }

    public function deliverTopup(Request $request, RewardTelcoTopup $topup): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate(['reference' => ['nullable', 'string', 'max:80']]);

        $delivered = $this->telco->markDelivered($topup, $validated['reference'] ?? null);

        $this->audit->log('admin.reward_topup_delivered', $request->user(), $delivered);

        return response()->json([
            'data' => ['id' => (int) $delivered->id, 'status' => $delivered->status, 'delivery_reference' => $delivered->delivery_reference],
        ]);
    }

    public function failTopup(Request $request, RewardTelcoTopup $topup): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:200']]);

        $member = $topup->user;

        if ($member === null) {
            throw ValidationException::withMessages(['topup' => ['The member for this top-up is gone.']]);
        }

        $failed = $this->telco->markFailed($topup, $member, $validated['reason'] ?? null);

        $this->audit->log('admin.reward_topup_failed', $request->user(), $failed);

        return response()->json([
            'data' => ['id' => (int) $failed->id, 'status' => $failed->status, 'city_cash_balance' => $this->cityCash->balance($member)],
        ]);
    }

    /**
     * Run the expiry close now instead of waiting for the scheduled run.
     */
    public function runExpiry(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $points = $this->points->expireOverdue();
        $vouchers = $this->vouchers->expireOverdue();

        $this->audit->log('admin.reward_expiry_run', $request->user(), null, $points + ['vouchers' => $vouchers]);

        return response()->json([
            'data' => $points + ['vouchers_expired' => $vouchers],
            'message' => number_format($points['points']).' points expired across '.$points['members'].' members.',
        ]);
    }

    public function gifts(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $gifts = RewardGift::query()->orderBy('position')->orderBy('name')->get();

        return response()->json([
            'data' => $gifts->map(fn (RewardGift $gift) => $gift->only([
                'id', 'slug', 'name', 'name_my', 'kind', 'description', 'price_amount', 'price_points', 'min_amount', 'is_active', 'position',
            ]))->values()->all(),
        ]);
    }

    public function storeGift(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'slug' => ['required', 'string', 'max:60', 'alpha_dash', Rule::unique('reward_gifts', 'slug')],
            'name' => ['required', 'string', 'max:160'],
            'name_my' => ['nullable', 'string', 'max:200'],
            'kind' => ['nullable', Rule::in(RewardGift::KINDS)],
            'description' => ['nullable', 'string', 'max:500'],
            'description_my' => ['nullable', 'string', 'max:500'],
            'price_amount' => ['nullable', 'integer', 'min:0'],
            'price_points' => ['nullable', 'integer', 'min:0'],
            'min_amount' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'position' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);

        $gift = RewardGift::query()->create([
            'slug' => $validated['slug'],
            'name' => $validated['name'],
            'name_my' => $validated['name_my'] ?? null,
            'kind' => $validated['kind'] ?? RewardGift::KIND_GIFT_CARD,
            'description' => $validated['description'] ?? null,
            'description_my' => $validated['description_my'] ?? null,
            'price_amount' => $validated['price_amount'] ?? null,
            'price_points' => $validated['price_points'] ?? null,
            'min_amount' => (int) ($validated['min_amount'] ?? 0),
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'position' => (int) ($validated['position'] ?? 0),
        ]);

        $this->audit->log('admin.reward_gift_created', $request->user(), $gift, $validated);

        return response()->json(['data' => $gift]);
    }

    private function resolveMember(Request $request, array $validated): User
    {
        if (isset($validated['user_id'])) {
            $member = User::query()->find($validated['user_id']);

            if ($member === null) {
                throw ValidationException::withMessages(['user_id' => ['That member does not exist.']]);
            }

            return $member;
        }

        if (! empty($validated['card_number'])) {
            $card = $this->cards->resolve((string) $validated['card_number']);

            if ($card === null || $card->user === null) {
                throw ValidationException::withMessages(['card_number' => ['No card carries that number.']]);
            }

            if (! $card->isUsable()) {
                throw ValidationException::withMessages(['card_number' => ['That card is '.$card->status.'.']]);
            }

            return $card->user;
        }

        throw ValidationException::withMessages([
            'user_id' => ['Look the member up by user id or by their card number.'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function earningPayload(RewardEarning $earning): array
    {
        return [
            'id' => (int) $earning->id,
            'member' => $earning->user !== null ? ['id' => (int) $earning->user->id, 'name' => $earning->user->name] : null,
            'merchant' => $earning->merchant !== null ? [
                'slug' => $earning->merchant->slug,
                'name' => $earning->merchant->name,
            ] : null,
            'outlet' => $earning->outlet?->name,
            'amount' => (int) $earning->amount,
            'points' => (int) $earning->points,
            'reference' => $earning->source_reference,
            'note' => $earning->note,
            'earned_at' => $earning->earned_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function merchantPayload(RewardMerchant $merchant): array
    {
        return $merchant->only([
            'id', 'slug', 'name', 'name_my', 'kind', 'summary', 'summary_my',
            'earn_amount', 'points_per_amount', 'discount_percent',
            'redeem_enabled', 'is_active', 'position', 'logo_path',
        ]) + ['outlets_count' => (int) ($merchant->outlets_count ?? 0)];
    }

    /**
     * @return array<string, mixed>
     */
    private function outletPayload(RewardOutlet $outlet): array
    {
        return $outlet->only([
            'id', 'name', 'name_my', 'city', 'address', 'phone', 'is_active', 'position',
        ]) + ['merchant' => $outlet->merchant?->only(['slug', 'name'])];
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->isAdmin(), 403, 'admin_only');
    }
}