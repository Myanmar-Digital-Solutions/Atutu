<?php

namespace App\Modules\Bills\Services;

use App\Modules\Bills\Models\BillAccount;
use App\Modules\Bills\Models\BillPayment;
use App\Modules\Bills\Models\BillProduct;
use App\Modules\Bills\Models\BillProvider;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;

class BillCatalogService
{
    /**
     * @return array{
     *     groups: list<array{key: string, label: string, icon: string, description: string, providers: Collection<int, BillProvider>}>,
     *     data_packages: Collection<int, BillProduct>,
     *     saved_accounts: Collection<int, BillAccount>,
     *     recent_payments: Collection<int, BillPayment>
     * }
     */
    public function home(User $user): array
    {
        $providers = BillProvider::query()
            ->active()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $groups = [];

        foreach (BillProvider::CATEGORIES as $key => $meta) {
            $groups[] = [
                'key' => $key,
                'label' => $meta['label'],
                'icon' => $meta['icon'],
                'description' => $meta['description'],
                'providers' => $providers->where('category', $key)->values(),
            ];
        }

        return [
            'groups' => $groups,
            'data_packages' => BillProduct::query()
                ->active()
                ->where('type', BillProduct::TYPE_DATA)
                ->whereHas('provider', fn ($query) => $query->active())
                ->with('provider')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->limit(30)
                ->get(),
            'saved_accounts' => $this->accounts($user),
            'recent_payments' => BillPayment::query()
                ->where('user_id', $user->id)
                ->with(['provider', 'product'])
                ->latest('id')
                ->limit(5)
                ->get(),
        ];
    }

    /**
     * @return array{
     *     provider: BillProvider,
     *     topup_products: Collection<int, BillProduct>,
     *     data_products: Collection<int, BillProduct>,
     *     saved_accounts: Collection<int, BillAccount>
     * }
     */
    public function provider(BillProvider $provider, User $user): array
    {
        $products = $provider->products()
            ->active()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return [
            'provider' => $provider,
            'topup_products' => $products->where('type', BillProduct::TYPE_TOPUP)->values(),
            'data_products' => $products->where('type', BillProduct::TYPE_DATA)->values(),
            'saved_accounts' => $this->accounts($user, $provider),
        ];
    }

    /**
     * @return Collection<int, BillAccount>
     */
    public function accounts(User $user, ?BillProvider $provider = null): Collection
    {
        return BillAccount::query()
            ->where('user_id', $user->id)
            ->when($provider !== null, fn ($query) => $query->where('bill_provider_id', $provider->id))
            ->with('provider')
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->get();
    }
}
