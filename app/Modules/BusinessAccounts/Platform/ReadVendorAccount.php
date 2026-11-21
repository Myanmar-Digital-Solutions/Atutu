<?php

namespace App\Modules\BusinessAccounts\Platform;

use App\Modules\BusinessAccounts\Services\BusinessAccountService;
use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;
use App\Modules\Shop\Models\Vendor;

/**
 * Reports what a seller's business account is entitled to do.
 *
 * Shop, music and promotions all clamp their seller features on the same numbers,
 * so the plan limits are published once here instead of being re-derived per app.
 */
final class ReadVendorAccount implements CapabilityHandler
{
    public function __construct(private readonly BusinessAccountService $accounts) {}

    public function capability(): string
    {
        return 'vendor.account';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'vendor_id' => ['required_without:user_id', 'nullable', 'integer', 'min:1'],
            'user_id' => ['required_without:vendor_id', 'nullable', 'integer', 'min:1'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        if ($request->has('vendor_id')) {
            $vendor = Vendor::query()->find((int) $request->required('vendor_id'));
        } else {
            $vendor = Vendor::query()->where('user_id', (int) $request->required('user_id'))->first();
        }

        if ($vendor === null) {
            return CapabilityResult::failed('No such business account.', 404);
        }

        $subscription = $this->accounts->currentSubscription($vendor);

        return CapabilityResult::ok([
            'vendor_id' => $vendor->id,
            'status' => (string) $vendor->status,
            'verified' => (string) $vendor->status === Vendor::STATUS_ACTIVE,
            'plan' => $this->accounts->plan($vendor)?->name,
            'subscribed' => $subscription !== null,
            'renews_at' => $subscription?->renews_at?->toIso8601String() ?? $subscription?->ends_at?->toIso8601String(),
            'entitlements' => $this->accounts->entitlements($vendor, $subscription),
        ], 'Business account read.');
    }
}
