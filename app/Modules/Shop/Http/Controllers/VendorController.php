<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Uploads\ScansMedia;
use App\Modules\Shop\Http\Resources\ProductResource;
use App\Modules\Shop\Http\Resources\VendorResource;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductReview;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Services\ShopCatalogService;
use App\Modules\Shop\Support\SellerDocumentStorage;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class VendorController extends Controller
{
    use ScansMedia;

    public function __construct(
        private readonly ShopCatalogService $catalog,
        private readonly SellerDocumentStorage $documents,
        private readonly WalletService $wallets,
        private readonly PaymentService $payments,
        private readonly NotificationService $notifications,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor()
            ->with(['businesses', 'businessSubscriptions' => fn ($query) => $query->with('plan')])
            ->withCount('products')
            ->first();

        if ($vendor === null) {
            return response()->json(['data' => null]);
        }

        return response()->json(['data' => $this->payload($request, $vendor)]);
    }

    /**
     * Seller registration details for the current user, including the fee and
     * wallet balance so the app can prompt for a top-up before applying.
     */
    public function registration(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor()->first();

        return response()->json([
            'data' => $this->registrationInfo($request->user(), $vendor),
        ]);
    }

    public function store(Request $request, AuditLogger $audit): JsonResponse
    {
        if ($request->user()->vendor()->exists()) {
            abort(409, 'You already have a seller shop.');
        }

        $this->normalizeSocials($request);
        $validated = $this->validateApplication($request);

        $nrcPath = $this->documents->store($request->file('nrc'), $request->user()->id);

        try {
            $vendor = DB::transaction(function () use ($request, $validated, $nrcPath): Vendor {
                $vendor = Vendor::query()->create([
                    'user_id' => $request->user()->id,
                    'name' => $validated['name'],
                    'slug' => $this->uniqueSlug($validated['name']),
                    'description' => $validated['description'] ?? null,
                    'logo_url' => $validated['logo_url'] ?? null,
                    'phone' => $validated['phone'],
                    'viber' => $validated['viber'],
                    'telegram' => $validated['telegram'] ?? null,
                    'facebook' => $validated['facebook'] ?? null,
                    'instagram' => $validated['instagram'] ?? null,
                    'tiktok' => $validated['tiktok'] ?? null,
                    'website' => $validated['website'] ?? null,
                    'nrc_number' => $validated['nrc_number'],
                    'nrc_image_path' => $nrcPath,
                    'address' => $validated['address'],
                    'city' => $validated['city'],
                    'payout_method' => $validated['payout_method'] ?? Vendor::PAYOUT_WALLET,
                    'payout_account_name' => $validated['payout_account_name'] ?? null,
                    'payout_account_number' => $validated['payout_account_number'] ?? null,
                    'shipping_fee' => $validated['shipping_fee'] ?? null,
                    'free_shipping_threshold' => $validated['free_shipping_threshold'] ?? null,
                    'delivery_note' => $validated['delivery_note'] ?? null,
                    'status' => Vendor::STATUS_PENDING,
                    // Null means the shop follows the admin-configured platform fee.
                    'commission_rate' => null,
                    'seller_policy_accepted_at' => now(),
                    'application_submitted_at' => now(),
                ]);

                $this->chargeRegistrationFee($request->user(), $vendor);

                return $vendor;
            });
        } catch (\Throwable $exception) {
            $this->documents->delete($nrcPath);
            throw $exception;
        }

        if ($request->hasFile('logo')) {
            $disk = $this->logoDisk();
            $path = $request->file('logo')->store('shop-logos/'.$vendor->id, $disk);
            $this->queueMediaScan($disk, $path);
            $vendor->forceFill(['logo_url' => Storage::disk($disk)->url($path)])->save();
        }

        $audit->log('vendor.application_submitted', $request->user(), $vendor, [
            'name' => $vendor->name,
            'registration_fee' => (int) $vendor->registration_fee,
        ]);

        $this->notifications->notify(
            $request->user(),
            'seller.application_received',
            'Seller application submitted',
            'We received your shop application. Our team will review it shortly.',
            ['vendor_id' => $vendor->id],
        );

        $this->notifications->notifyAdmins(
            'seller.application_pending',
            'New seller application',
            $vendor->name.' applied to sell on Atutu.',
            ['vendor_id' => $vendor->id],
        );

        $vendor->load(['businesses', 'businessSubscriptions.plan'])->loadCount('products');

        return response()->json(['data' => $this->payload($request, $vendor)], 201);
    }

    public function update(Request $request, AuditLogger $audit): JsonResponse
    {
        $vendor = $request->user()->vendor()->first();

        if ($vendor === null) {
            abort(404, 'You do not have a seller shop yet.');
        }

        $this->normalizeSocials($request);
        $validated = $this->validateProfile($request);

        // Only touch the fields the client sent so a PATCH that omits the
        // logo (or payout account) does not wipe it.
        $keys = array_flip([
            'name',
            'description',
            'logo_url',
            'phone',
            'viber',
            'telegram',
            'facebook',
            'instagram',
            'tiktok',
            'website',
            'nrc_number',
            'address',
            'city',
            'payout_method',
            'payout_account_name',
            'payout_account_number',
            'shipping_fee',
            'free_shipping_threshold',
            'delivery_note',
            'vendor_type',
            'accepts_orders',
            'preparation_minutes',
            'min_order_amount',
            'pickup_enabled',
            'delivery_enabled',
        ]);

        $vendor->fill(array_intersect_key($validated, $keys));

        // Wallet payouts settle through the Atutu wallet, so provider account
        // details would be stale and should never linger in storage.
        if (
            array_key_exists('payout_method', $validated)
            && in_array($validated['payout_method'], [null, Vendor::PAYOUT_WALLET], true)
        ) {
            $vendor->payout_account_name = null;
            $vendor->payout_account_number = null;
        }

        if (($validated['seller_policy'] ?? false) === true && $vendor->seller_policy_accepted_at === null) {
            $vendor->seller_policy_accepted_at = now();
        }

        // A rejected application stays rejected until the seller explicitly
        // asks for another review, so plain edits do not re-enter the queue.
        $resubmit = ($validated['resubmit'] ?? false) === true;

        if ($resubmit) {
            $this->assertApplicationComplete($vendor);

            $vendor->status = Vendor::STATUS_PENDING;
            $vendor->application_submitted_at = now();
            $vendor->application_note = null;
            $vendor->rejected_at = null;
            $vendor->approved_at = null;
        }

        $vendor->save();
        $vendor->load(['businesses', 'businessSubscriptions.plan'])->loadCount('products');

        $audit->log($resubmit ? 'vendor.application_resubmitted' : 'vendor.updated', $request->user(), $vendor, [
            'name' => $vendor->name,
        ]);

        if ($resubmit) {
            $this->notifications->notifyAdmins(
                'seller.application_pending',
                'Seller application resubmitted',
                $vendor->name.' updated their shop and asked for another review.',
                ['vendor_id' => $vendor->id],
            );
        }

        return response()->json(['data' => $this->payload($request, $vendor)]);
    }

    public function uploadNrc(Request $request, AuditLogger $audit): JsonResponse
    {
        $request->validate([
            'nrc' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $vendor = $request->user()->vendor()->first();

        if ($vendor === null) {
            abort(404, 'You do not have a seller shop yet.');
        }

        $this->documents->delete($vendor->nrc_image_path);
        $path = $this->documents->store($request->file('nrc'), $request->user()->id);

        $vendor->forceFill(['nrc_image_path' => $path])->save();

        $audit->log('vendor.nrc.updated', $request->user(), $vendor);

        return response()->json([
            'data' => $this->payload($request, $vendor->load('businessSubscriptions.plan')->loadCount('products')),
        ]);
    }

    public function destroyNrc(Request $request, AuditLogger $audit): JsonResponse
    {
        $vendor = $request->user()->vendor()->first();

        if ($vendor === null) {
            abort(404, 'You do not have a seller shop yet.');
        }

        $this->documents->delete($vendor->nrc_image_path);
        $vendor->forceFill(['nrc_image_path' => null])->save();

        $audit->log('vendor.nrc.removed', $request->user(), $vendor);

        return response()->json([
            'data' => $this->payload($request, $vendor->load('businessSubscriptions.plan')->loadCount('products')),
        ]);
    }

    public function uploadLogo(Request $request, AuditLogger $audit): JsonResponse
    {
        $request->validate([
            'logo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $vendor = $request->user()->vendor()->first();

        if ($vendor === null) {
            abort(404, 'You do not have a seller shop yet.');
        }

        $disk = $this->logoDisk();
        $this->deleteStoredLogo($vendor->logo_url, $disk);

        $path = $request->file('logo')->store('shop-logos/'.$vendor->id, $disk);
        $this->queueMediaScan($disk, $path);

        $vendor->forceFill([
            'logo_url' => Storage::disk($disk)->url($path),
        ])->save();

        $audit->log('vendor.logo.updated', $request->user(), $vendor);

        return response()->json([
            'data' => $this->payload($request, $vendor->load('businessSubscriptions.plan')->loadCount('products')),
        ]);
    }

    public function destroyLogo(Request $request, AuditLogger $audit): JsonResponse
    {
        $vendor = $request->user()->vendor()->first();

        if ($vendor === null) {
            abort(404, 'You do not have a seller shop yet.');
        }

        $this->deleteStoredLogo($vendor->logo_url, $this->logoDisk());
        $vendor->forceFill(['logo_url' => null])->save();

        $audit->log('vendor.logo.removed', $request->user(), $vendor);

        return response()->json([
            'data' => $this->payload($request, $vendor->load('businessSubscriptions.plan')->loadCount('products')),
        ]);
    }

    public function publicShow(Request $request, string $vendor): JsonResponse
    {
        $record = Vendor::query()
            ->active()
            ->with(['businesses', 'businessSubscriptions' => fn ($query) => $query->current()->with('plan')])
            ->withCount('products')
            ->when(ctype_digit($vendor), fn ($query) => $query->whereKey((int) $vendor))
            ->when(! ctype_digit($vendor), fn ($query) => $query->where('slug', $vendor))
            ->firstOrFail();

        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:120'],
            'sort' => ['nullable', Rule::in(['newest', 'price_asc', 'price_desc', 'name'])],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);
        $page = (int) ($validated['page'] ?? 1);

        $query = $this->catalog->visibleProducts()
            ->where('vendor_id', $record->id);

        if (trim((string) ($validated['q'] ?? '')) !== '') {
            $like = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
            $query->where('name', 'like', $like);
        }

        match ($validated['sort'] ?? 'newest') {
            'price_asc' => $query->orderByRaw(
                'CASE WHEN sale_price IS NOT NULL AND sale_price < price '
                .'AND (sale_ends_at IS NULL OR sale_ends_at >= ?) THEN sale_price ELSE price END asc',
                [now()],
            )->orderBy('id'),
            'price_desc' => $query->orderByRaw(
                'CASE WHEN sale_price IS NOT NULL AND sale_price < price '
                .'AND (sale_ends_at IS NULL OR sale_ends_at >= ?) THEN sale_price ELSE price END desc',
                [now()],
            )->orderByDesc('id'),
            'name' => $query->orderBy('name')->orderBy('id'),
            default => $query->orderByDesc('id'),
        };

        $products = $query
            ->offset(($page - 1) * $limit)
            ->limit($limit + 1)
            ->get();

        $hasMore = $products->count() > $limit;
        $products = $products->take($limit);

        $reviews = ProductReview::query()
            ->join('products', 'products.id', '=', 'product_reviews.product_id')
            ->where('products.vendor_id', $record->id)
            ->where('product_reviews.status', ProductReview::STATUS_APPROVED)
            ->selectRaw('AVG(product_reviews.rating) as average, COUNT(*) as total')
            ->first();

        return response()->json([
            'data' => $this->profile($request, $record) + [
                'products' => $products
                    ->map(fn (Product $product) => (new ProductResource($product))->resolve($request))
                    ->values()
                    ->all(),
                'products_page' => $page,
                'products_has_more' => $hasMore,
                'rating_average' => $reviews?->average === null ? 0.0 : round((float) $reviews->average, 1),
                'rating_count' => (int) ($reviews?->total ?? 0),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function profile(Request $request, Vendor $vendor): array
    {
        return (new VendorResource($vendor))->resolve($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function stats(Vendor $vendor): array
    {
        $items = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('order_items.vendor_id', $vendor->id)
            ->whereNotIn('orders.status', [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED]);

        $gross = (int) (clone $items)->sum('order_items.line_total');
        $commission = (int) (clone $items)->sum('order_items.commission_amount');
        $earnings = (int) (clone $items)
            ->whereIn('order_items.payout_status', [OrderItem::PAYOUT_PENDING, OrderItem::PAYOUT_CREDITED])
            ->sum('order_items.vendor_amount');
        $pending = (int) (clone $items)
            ->where('order_items.payout_status', OrderItem::PAYOUT_PENDING)
            ->sum('order_items.vendor_amount');
        $sold = (int) (clone $items)->sum('order_items.quantity');
        $orders = (int) (clone $items)->distinct()->count('order_items.order_id');

        return [
            'orders_count' => $orders,
            'items_sold' => $sold,
            'gross_sales' => $gross,
            'commission' => $commission,
            'earnings' => $earnings,
            'pending_payout' => $pending,
            'wallet_balance' => (int) ($vendor->user?->wallet?->balance ?? 0),
            'currency' => (string) config('atutu.shop.currency', 'MMK'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Request $request, Vendor $vendor): array
    {
        return $this->profile($request, $vendor) + [
            'stats' => $this->stats($vendor),
            'registration' => $this->registrationInfo($request->user(), $vendor),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function registrationInfo(User $user, ?Vendor $vendor): array
    {
        return [
            'fee' => $this->registrationFee(),
            'currency' => (string) config('atutu.shop.currency', 'MMK'),
            'wallet_balance' => (int) $this->wallets->summary($user)['balance'],
            'can_apply' => $vendor === null,
            'can_resubmit' => $vendor?->isRejected() ?? false,
            'has_paid' => $vendor?->hasPaidRegistrationFee() ?? false,
            'paid_at' => $vendor?->registration_paid_at?->toIso8601String(),
            'status' => $vendor?->status,
            'submitted_at' => $vendor?->application_submitted_at?->toIso8601String(),
            'rejection_note' => $vendor !== null && $vendor->isRejected() ? $vendor->application_note : null,
            'requirements' => ['contact_info', 'full_address', 'nrc_photo', 'seller_policy'],
        ];
    }

    private function registrationFee(): int
    {
        return max(0, (int) config('atutu.shop.registration_fee', 30000));
    }

    private function chargeRegistrationFee(User $user, Vendor $vendor): void
    {
        $fee = $this->registrationFee();

        $vendor->forceFill(['registration_fee' => $fee])->save();

        if ($fee <= 0) {
            $vendor->forceFill(['registration_paid_at' => now()])->save();

            return;
        }

        $balance = (int) $this->wallets->summary($user)['balance'];

        if ($balance < $fee) {
            throw ValidationException::withMessages([
                'wallet' => [
                    'Your Atutu wallet balance ('.number_format($balance).') is not enough for the '
                    .number_format($fee).' seller registration fee. Please top up and try again.',
                ],
            ]);
        }

        $this->wallets->debit(
            $user,
            $fee,
            WalletTransaction::REASON_SELLER_REGISTRATION,
            $vendor,
            'Seller registration fee',
        );

        $payment = $this->payments->recordWalletCharge(
            $user,
            $fee,
            'Seller registration fee',
            $vendor,
            ['purpose' => 'seller_registration', 'vendor_id' => $vendor->id],
        );

        $vendor->forceFill([
            'registration_paid_at' => now(),
            'registration_payment_id' => $payment->id,
        ])->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function validateProfile(Request $request): array
    {
        return $request->validate(array_merge([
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
            'seller_policy' => ['nullable', 'boolean'],
            'resubmit' => ['nullable', 'boolean'],
            'vendor_type' => ['nullable', Rule::in(Vendor::TYPES)],
            'accepts_orders' => ['nullable', 'boolean'],
            'preparation_minutes' => ['nullable', 'integer', 'min:0', 'max:240'],
            'min_order_amount' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'pickup_enabled' => ['nullable', 'boolean'],
            'delivery_enabled' => ['nullable', 'boolean'],
        ], $this->payoutRules(), $this->shippingRules()));
    }

    /**
     * @return array<string, mixed>
     */
    private function validateApplication(Request $request): array
    {
        $validated = $request->validate(array_merge([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'logo_url' => ['nullable', 'url', 'max:500'],
            'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'phone' => ['required', 'string', 'max:40'],
            'viber' => ['required', 'string', 'max:40'],
            'telegram' => ['nullable', 'string', 'max:120'],
            'facebook' => ['nullable', 'url', 'max:255'],
            'instagram' => ['nullable', 'url', 'max:255'],
            'tiktok' => ['nullable', 'url', 'max:255'],
            'website' => ['nullable', 'url', 'max:255'],
            'nrc_number' => ['required', 'string', 'max:40'],
            'nrc' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'address' => ['required', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:120'],
            'seller_policy' => ['required', 'accepted'],
        ], $this->payoutRules(), $this->shippingRules()));

        $hasSocial = false;

        foreach (Vendor::SOCIAL_LINKS as $link) {
            if (trim((string) ($validated[$link] ?? '')) !== '') {
                $hasSocial = true;

                break;
            }
        }

        if (! $hasSocial) {
            throw ValidationException::withMessages([
                'facebook' => ['Add at least one social link (Facebook, Telegram, Instagram, TikTok or website).'],
            ]);
        }

        return $validated;
    }

    /**
     * @return array<string, mixed>
     */
    private function payoutRules(): array
    {
        return [
            'payout_method' => ['nullable', Rule::in(Vendor::PAYOUT_METHODS)],
            'payout_account_name' => [
                'nullable',
                'string',
                'max:120',
                'required_if:payout_method,'.implode(',', [
                    Vendor::PAYOUT_KBZPAY,
                    Vendor::PAYOUT_WAVEPAY,
                    Vendor::PAYOUT_BANK,
                ]),
            ],
            'payout_account_number' => [
                'nullable',
                'string',
                'max:60',
                'required_if:payout_method,'.implode(',', [
                    Vendor::PAYOUT_KBZPAY,
                    Vendor::PAYOUT_WAVEPAY,
                    Vendor::PAYOUT_BANK,
                ]),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function shippingRules(): array
    {
        return [
            'shipping_fee' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'free_shipping_threshold' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'delivery_note' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Accept links pasted without a scheme (common when sharing from app
     * profiles) instead of rejecting them.
     */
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

    private function assertApplicationComplete(Vendor $vendor): void
    {
        $errors = [];

        if (trim((string) $vendor->phone) === '') {
            $errors['phone'] = ['A contact phone number is required.'];
        }

        if (trim((string) $vendor->viber) === '') {
            $errors['viber'] = ['A Viber number is required.'];
        }

        if (! $vendor->hasContactChannel()) {
            $errors['facebook'] = ['Add at least one social link.'];
        }

        if (trim((string) $vendor->address) === '') {
            $errors['address'] = ['A full shop address is required.'];
        }

        if (trim((string) $vendor->city) === '') {
            $errors['city'] = ['A city is required.'];
        }

        if (trim((string) $vendor->nrc_number) === '') {
            $errors['nrc_number'] = ['Your NRC number is required.'];
        }

        if (! $vendor->hasNrcImage()) {
            $errors['nrc'] = ['Upload a photo of your NRC.'];
        }

        if ($vendor->seller_policy_accepted_at === null) {
            $errors['seller_policy'] = ['Accept the seller policy to continue.'];
        }

        if (! $vendor->hasPaidRegistrationFee()) {
            $errors['registration_fee'] = ['The seller registration fee has not been paid.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function logoDisk(): string
    {
        return (string) config('atutu.shop.logo_disk', 'public');
    }

    private function deleteStoredLogo(?string $url, string $disk): void
    {
        if ($url === null || trim($url) === '') {
            return;
        }

        $path = parse_url($url, PHP_URL_PATH);

        if (! is_string($path) || ! str_contains($path, '/storage/')) {
            return;
        }

        $relative = ltrim(Str::after($path, '/storage/'), '/');

        // Only ever delete files this endpoint owns.
        if (! str_starts_with($relative, 'shop-logos/')) {
            return;
        }

        Storage::disk($disk)->delete($relative);
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name);
        $base = $base !== '' ? $base : 'shop';
        $slug = $base;
        $suffix = 2;

        while (Vendor::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }
}
