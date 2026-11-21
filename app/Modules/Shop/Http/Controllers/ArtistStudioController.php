<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Uploads\ScansMedia;
use App\Modules\Shop\Http\Resources\ProductResource;
use App\Modules\Shop\Http\Resources\VendorResource;
use App\Modules\Shop\Models\MusicTip;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ShopFollow;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Services\MusicRoyaltyService;
use App\Modules\Shop\Support\SellerDocumentStorage;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ArtistStudioController extends Controller
{
    use ScansMedia;

    public function __construct(
        private readonly WalletService $wallets,
        private readonly PaymentService $payments,
        private readonly NotificationService $notifications,
        private readonly SellerDocumentStorage $documents,
        private readonly MusicRoyaltyService $royalties,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor()->first();

        return response()->json([
            'data' => $vendor === null ? null : $this->dashboard($request, $vendor),
            'config' => $this->config(),
        ]);
    }

    public function apply(Request $request, AuditLogger $audit): JsonResponse
    {
        if ($request->user()->vendor()->exists()) {
            abort(409, 'You already have a seller or artist account.');
        }

        $this->normalizeSocials($request);
        $validated = $this->validateApplication($request);
        $fee = max(0, (int) config('atutu.music.artist_registration_fee', 0));
        $autoApprove = (bool) config('atutu.music.artist_auto_approve', true);
        $nrcPath = $request->hasFile('nrc')
            ? $this->documents->store($request->file('nrc'), $request->user()->id)
            : null;

        try {
            $vendor = DB::transaction(function () use ($request, $validated, $nrcPath, $fee, $autoApprove): Vendor {
                $vendor = Vendor::query()->create([
                    'user_id' => $request->user()->id,
                    'name' => $validated['name'],
                    'slug' => $this->uniqueSlug($validated['name']),
                    'description' => $validated['description'] ?? null,
                    'logo_url' => $validated['logo_url'] ?? null,
                    'phone' => $validated['phone'],
                    'viber' => $validated['phone'],
                    'telegram' => $validated['telegram'] ?? null,
                    'facebook' => $validated['facebook'] ?? null,
                    'instagram' => $validated['instagram'] ?? null,
                    'tiktok' => $validated['tiktok'] ?? null,
                    'website' => $validated['website'] ?? null,
                    'nrc_number' => $validated['nrc_number'] ?? null,
                    'nrc_image_path' => $nrcPath,
                    'address' => $validated['address'] ?? $validated['city'],
                    'city' => $validated['city'],
                    'vendor_type' => Vendor::TYPE_ARTIST,
                    'artist_genre' => $validated['artist_genre'] ?? null,
                    'payout_method' => Vendor::PAYOUT_WALLET,
                    'status' => $autoApprove ? Vendor::STATUS_ACTIVE : Vendor::STATUS_PENDING,
                    'commission_rate' => null,
                    'seller_policy_accepted_at' => now(),
                    'application_submitted_at' => now(),
                    'approved_at' => $autoApprove ? now() : null,
                    'accepts_orders' => false,
                    'pickup_enabled' => false,
                    'delivery_enabled' => false,
                    'registration_fee' => $fee,
                ]);

                $this->chargeRegistrationFee($request->user(), $vendor, $fee);

                return $vendor;
            });
        } catch (\Throwable $exception) {
            $this->documents->delete($nrcPath);
            throw $exception;
        }

        if ($request->hasFile('logo')) {
            $disk = (string) config('atutu.shop.logo_disk', 'public');
            $path = $request->file('logo')->store('artist-logos/'.$vendor->id, $disk);
            $this->queueMediaScan($disk, $path);
            $vendor->forceFill(['logo_url' => Storage::disk($disk)->url($path)])->save();
        }

        $audit->log('artist.application_submitted', $request->user(), $vendor, [
            'name' => $vendor->name,
            'genre' => $vendor->artist_genre,
            'auto_approved' => $autoApprove,
            'registration_fee' => $fee,
        ]);

        $this->notifications->notify(
            $request->user(),
            $autoApprove ? 'artist.approved' : 'artist.application_received',
            $autoApprove ? 'Your artist studio is ready' : 'Artist application received',
            $autoApprove
                ? 'Upload your first track and start earning from the Music module.'
                : 'Our team is reviewing your artist profile. We will notify you once it is approved.',
            ['vendor_id' => $vendor->id],
        );

        if (! $autoApprove) {
            $this->notifications->notifyAdmins(
                'artist.application',
                'New artist application',
                $vendor->name.' applied to publish music on Atutu.',
                ['vendor_id' => $vendor->id],
            );
        }

        return response()->json([
            'data' => $this->dashboard($request, $vendor->fresh()),
            'config' => $this->config(),
        ], 201);
    }

    public function updateProfile(Request $request, AuditLogger $audit): JsonResponse
    {
        $vendor = $this->artist($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'artist_genre' => ['nullable', 'string', 'max:60'],
            'phone' => ['nullable', 'string', 'max:40'],
            'city' => ['nullable', 'string', 'max:120'],
            'telegram' => ['nullable', 'string', 'max:120'],
            'facebook' => ['nullable', 'url', 'max:255'],
            'instagram' => ['nullable', 'url', 'max:255'],
            'tiktok' => ['nullable', 'url', 'max:255'],
            'website' => ['nullable', 'url', 'max:255'],
        ]);

        $vendor->fill($validated)->save();

        $audit->log('artist.profile_updated', $request->user(), $vendor, [
            'name' => $vendor->name,
            'genre' => $vendor->artist_genre,
        ]);

        return response()->json([
            'data' => $this->dashboard($request, $vendor->fresh()),
            'config' => $this->config(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function dashboard(Request $request, Vendor $vendor): array
    {
        $tracks = Product::query()
            ->where('vendor_id', $vendor->id)
            ->where('product_type', Product::TYPE_MUSIC)
            ->with(['category', 'vendor', 'images'])
            ->orderByDesc('id')
            ->get();

        $trackIds = $tracks->pluck('id')->all();

        $sales = $trackIds === []
            ? collect()
            : OrderItem::query()
                ->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->where('order_items.vendor_id', $vendor->id)
                ->whereIn('order_items.product_id', $trackIds)
                ->where('orders.payment_status', Order::PAYMENT_PAID)
                ->whereNotIn('orders.status', [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED])
                ->selectRaw('order_items.product_id, SUM(order_items.quantity) AS units, SUM(order_items.line_total) AS gross, SUM(order_items.commission_amount) AS commission, SUM(order_items.vendor_amount) AS earnings')
                ->groupBy('order_items.product_id')
                ->get()
                ->keyBy('product_id');

        $trackPayload = $tracks->map(function (Product $product) use ($request, $sales): array {
            $row = $sales->get($product->id);

            return (new ProductResource($product))->resolve($request) + [
                'has_file' => $product->hasDigitalFile(),
                'owned' => false,
                'sales' => [
                    'units' => (int) ($row->units ?? 0),
                    'gross' => (int) ($row->gross ?? 0),
                    'commission' => (int) ($row->commission ?? 0),
                    'earnings' => (int) ($row->earnings ?? 0),
                ],
            ];
        })->values()->all();

        $earnings = $trackIds === []
            ? null
            : OrderItem::query()
                ->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->where('order_items.vendor_id', $vendor->id)
                ->whereIn('order_items.product_id', $trackIds)
                ->where('orders.payment_status', Order::PAYMENT_PAID)
                ->whereNotIn('orders.status', [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED])
                ->selectRaw('SUM(order_items.quantity) AS units, SUM(order_items.line_total) AS gross, SUM(order_items.commission_amount) AS commission, SUM(order_items.vendor_amount) AS earnings')
                ->first();

        $tips = MusicTip::query()->where('vendor_id', $vendor->id);
        $tipTotals = (clone $tips)
            ->selectRaw('COUNT(*) AS count, COALESCE(SUM(amount), 0) AS gross, COALESCE(SUM(fee), 0) AS fee, COALESCE(SUM(net_amount), 0) AS net')
            ->first();

        $recentTips = $tips
            ->with('fan')
            ->latest('id')
            ->limit(5)
            ->get()
            ->map(fn (MusicTip $tip): array => [
                'id' => $tip->id,
                'amount' => (int) $tip->amount,
                'net_amount' => (int) $tip->net_amount,
                'message' => $tip->message,
                'anonymous' => (bool) $tip->anonymous,
                'fan' => $tip->anonymous ? null : $tip->fan?->name,
                'created_at' => optional($tip->created_at)->toIso8601String(),
            ])
            ->all();

        $currency = (string) ($tracks->first()?->currency ?: config('atutu.shop.currency', 'MMK'));
        $followers = (int) ShopFollow::query()->where('vendor_id', $vendor->id)->count();
        $wallet = $this->wallets->summary($vendor->user);

        return [
            'artist' => (new VendorResource($vendor->loadCount('products')))->resolve($request),
            'tracks' => $trackPayload,
            'totals' => [
                'tracks' => count($trackPayload),
                'published' => $tracks->where('is_active', true)->count(),
                'with_file' => $tracks->filter(fn (Product $product): bool => $product->hasDigitalFile())->count(),
                'with_preview' => $tracks->filter(fn (Product $product): bool => $product->hasPreview())->count(),
                'plays' => (int) $tracks->sum('play_count'),
                'full_plays' => (int) $tracks->sum('full_play_count'),
                'followers' => $followers,
                'sales' => [
                    'units' => (int) ($earnings->units ?? 0),
                    'gross' => (int) ($earnings->gross ?? 0),
                    'commission' => (int) ($earnings->commission ?? 0),
                    'earnings' => (int) ($earnings->earnings ?? 0),
                ],
                'tips' => [
                    'count' => (int) ($tipTotals->count ?? 0),
                    'gross' => (int) ($tipTotals->gross ?? 0),
                    'fee' => (int) ($tipTotals->fee ?? 0),
                    'earnings' => (int) ($tipTotals->net ?? 0),
                ],
                'royalties' => $this->royalties->summary($vendor->id, $currency),
                'wallet' => [
                    'balance' => (int) ($wallet['balance'] ?? 0),
                    'currency' => (string) ($wallet['currency'] ?? $currency),
                ],
                'currency' => $currency,
            ],
            'recent_tips' => $recentTips,
            'application' => [
                'status' => $vendor->status,
                'submitted_at' => optional($vendor->application_submitted_at)->toIso8601String(),
                'approved_at' => optional($vendor->approved_at)->toIso8601String(),
                'note' => $vendor->application_note,
            ],
        ];
    }

    private function artist(Request $request): Vendor
    {
        $vendor = $request->user()->vendor()->first();

        if ($vendor === null) {
            abort(403, 'Apply to become an Atutu artist first.');
        }

        if ($vendor->isPending()) {
            abort(403, 'Your artist application is still under review.');
        }

        if ($vendor->isRejected()) {
            abort(403, 'Your artist application was rejected.');
        }

        return $vendor;
    }

    private function chargeRegistrationFee(User $user, Vendor $vendor, int $fee): void
    {
        if ($fee <= 0) {
            $vendor->forceFill(['registration_paid_at' => now()])->save();

            return;
        }

        $balance = (int) $this->wallets->summary($user)['balance'];

        if ($balance < $fee) {
            throw ValidationException::withMessages([
                'wallet' => [
                    'Your Atutu wallet balance ('.number_format($balance).') is not enough for the '
                    .number_format($fee).' artist registration fee.',
                ],
            ]);
        }

        $this->wallets->debit(
            $user,
            $fee,
            WalletTransaction::REASON_SELLER_REGISTRATION,
            $vendor,
            'Artist registration fee',
        );

        $payment = $this->payments->recordWalletCharge(
            $user,
            $fee,
            'Artist registration fee',
            $vendor,
            ['purpose' => 'artist_registration', 'vendor_id' => $vendor->id],
        );

        $vendor->forceFill([
            'registration_payment_id' => $payment->id,
            'registration_paid_at' => now(),
        ])->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function validateApplication(Request $request): array
    {
        $nrcRequired = (bool) config('atutu.music.artist_nrc_required', false);

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'artist_genre' => ['nullable', 'string', 'max:60'],
            'phone' => ['required', 'string', 'max:40'],
            'city' => ['required', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:255'],
            'logo_url' => ['nullable', 'url', 'max:500'],
            'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'telegram' => ['nullable', 'string', 'max:120'],
            'facebook' => ['nullable', 'url', 'max:255'],
            'instagram' => ['nullable', 'url', 'max:255'],
            'tiktok' => ['nullable', 'url', 'max:255'],
            'website' => ['nullable', 'url', 'max:255'],
            'nrc_number' => [$nrcRequired ? 'required' : 'nullable', 'string', 'max:40'],
            'nrc' => [$nrcRequired ? 'required' : 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'seller_policy' => ['required', 'accepted'],
        ]);

        return $validated;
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

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'artist';
        $slug = $base;
        $counter = 1;

        while (Vendor::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.(++$counter);
        }

        return $slug;
    }

    /**
     * @return array<string, mixed>
     */
    private function config(): array
    {
        return [
            'registration_fee' => max(0, (int) config('atutu.music.artist_registration_fee', 0)),
            'auto_approve' => (bool) config('atutu.music.artist_auto_approve', true),
            'nrc_required' => (bool) config('atutu.music.artist_nrc_required', false),
            'preview_max_kb' => max(1024, (int) config('atutu.music.preview_max_kb', 10240)),
            'tip_min_amount' => max(0, (int) config('atutu.music.tip_min_amount', 500)),
            'tip_max_amount' => max(0, (int) config('atutu.music.tip_max_amount', 500000)),
            'tip_fee_percent' => max(0, min(100, (int) config('atutu.music.tip_fee_percent', 5))),
            'royalty_per_play' => max(0, (int) config('atutu.music.royalty_per_play', 5)),
            'royalty_daily_cap' => max(0, (int) config('atutu.music.royalty_daily_cap', 10000)),
            'currency' => (string) config('atutu.shop.currency', 'MMK'),
        ];
    }
}
