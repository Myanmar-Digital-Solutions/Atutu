<?php

namespace App\Modules\Bills\Http\Controllers;

use App\Modules\Bills\Http\Resources\BillAccountResource;
use App\Modules\Bills\Http\Resources\BillPaymentResource;
use App\Modules\Bills\Http\Resources\BillProductResource;
use App\Modules\Bills\Http\Resources\BillProviderResource;
use App\Modules\Bills\Models\BillAccount;
use App\Modules\Bills\Models\BillPayment;
use App\Modules\Bills\Models\BillProvider;
use App\Modules\Bills\Services\BillCatalogService;
use App\Modules\Bills\Services\BillPaymentService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class BillController extends Controller
{
    public function index(
        Request $request,
        BillCatalogService $catalog,
        WalletService $wallets,
    ): JsonResponse {
        $home = $catalog->home($request->user());

        $groups = array_map(fn (array $group) => [
            'key' => $group['key'],
            'label' => $group['label'],
            'icon' => $group['icon'],
            'description' => $group['description'],
            'providers' => BillProviderResource::collection($group['providers'])->resolve($request),
        ], $home['groups']);

        return response()->json([
            'currency' => (string) config('atutu.bills.currency', 'ATT'),
            'wallet' => $wallets->summary($request->user()),
            'groups' => $groups,
            'data_packages' => BillProductResource::collection($home['data_packages'])->resolve($request),
            'saved_accounts' => BillAccountResource::collection($home['saved_accounts'])->resolve($request),
            'recent_payments' => BillPaymentResource::collection($home['recent_payments'])->resolve($request),
        ]);
    }

    public function provider(
        Request $request,
        int $provider,
        BillCatalogService $catalog,
        WalletService $wallets,
    ): JsonResponse {
        $model = BillProvider::query()->active()->findOrFail($provider);
        $data = $catalog->provider($model, $request->user());

        return response()->json([
            'provider' => (new BillProviderResource($model))->resolve($request),
            'topup_products' => BillProductResource::collection($data['topup_products'])->resolve($request),
            'data_products' => BillProductResource::collection($data['data_products'])->resolve($request),
            'saved_accounts' => BillAccountResource::collection($data['saved_accounts'])->resolve($request),
            'wallet' => $wallets->summary($request->user()),
        ]);
    }

    public function quote(
        Request $request,
        BillPaymentService $bills,
        WalletService $wallets,
    ): JsonResponse {
        $validated = $request->validate($this->paymentRules());

        $provider = BillProvider::query()->active()->findOrFail($validated['provider_id']);
        $quote = $bills->quote(
            $provider,
            $validated['account_number'],
            isset($validated['product_id']) ? (int) $validated['product_id'] : null,
            isset($validated['amount']) ? (int) $validated['amount'] : null,
        );

        return response()->json([
            'provider' => (new BillProviderResource($provider))->resolve($request),
            'quote' => [
                'kind' => $quote['kind'],
                'account_number' => $quote['account_number'],
                'amount' => $quote['amount'],
                'fee' => $quote['fee'],
                'total' => $quote['total'],
                'currency' => $quote['currency'],
                'bill' => $quote['bill'],
                'product' => $quote['product'] === null
                    ? null
                    : (new BillProductResource($quote['product']))->resolve($request),
            ],
            'wallet' => $wallets->summary($request->user()),
        ]);
    }

    public function pay(
        Request $request,
        BillPaymentService $bills,
        WalletService $wallets,
    ): JsonResponse {
        $validated = $request->validate([
            ...$this->paymentRules(),
            'nickname' => ['nullable', 'string', 'max:80'],
        ]);

        $provider = BillProvider::query()->active()->findOrFail($validated['provider_id']);

        $payment = $bills->pay(
            $request->user(),
            $provider,
            $validated['account_number'],
            isset($validated['product_id']) ? (int) $validated['product_id'] : null,
            isset($validated['amount']) ? (int) $validated['amount'] : null,
            $validated['nickname'] ?? null,
        );

        return response()->json([
            'payment' => (new BillPaymentResource($payment))->resolve($request),
            'wallet' => $wallets->summary($request->user()),
        ], 201);
    }

    public function payments(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? config('atutu.bills.history_limit', 20));
        $query = BillPayment::query()
            ->where('user_id', $request->user()->id)
            ->with(['provider', 'product'])
            ->latest('id');

        if (isset($validated['before_id'])) {
            $query->where('id', '<', $validated['before_id']);
        }

        $payments = $query->limit($limit + 1)->get();
        $hasMore = $payments->count() > $limit;

        return response()->json([
            'data' => BillPaymentResource::collection($payments->take($limit))->resolve($request),
            'has_more' => $hasMore,
            'currency' => (string) config('atutu.bills.currency', 'ATT'),
        ]);
    }

    public function payment(Request $request, int $payment): JsonResponse
    {
        $model = BillPayment::query()
            ->where('user_id', $request->user()->id)
            ->with(['provider', 'product'])
            ->findOrFail($payment);

        return response()->json([
            'payment' => (new BillPaymentResource($model))->resolve($request),
        ]);
    }

    public function accounts(Request $request, BillCatalogService $catalog): JsonResponse
    {
        return response()->json([
            'data' => BillAccountResource::collection($catalog->accounts($request->user()))->resolve($request),
        ]);
    }

    public function storeAccount(Request $request, BillPaymentService $bills): JsonResponse
    {
        $validated = $request->validate([
            'provider_id' => ['required', 'integer'],
            'account_number' => ['required', 'string', 'min:3', 'max:32'],
            'nickname' => ['nullable', 'string', 'max:80'],
        ]);

        $provider = BillProvider::query()->active()->findOrFail($validated['provider_id']);
        $accountNumber = $bills->normalizeAccount($provider, $validated['account_number']);

        $account = BillAccount::query()->firstOrNew([
            'user_id' => $request->user()->id,
            'bill_provider_id' => $provider->id,
            'account_number' => $accountNumber,
        ]);

        $nickname = $validated['nickname'] ?? null;

        if ($nickname !== null && trim($nickname) !== '') {
            $account->nickname = trim($nickname);
        }

        $account->save();
        $account->load('provider');

        return response()->json([
            'account' => (new BillAccountResource($account))->resolve($request),
        ], 201);
    }

    public function destroyAccount(Request $request, int $account): JsonResponse|Response
    {
        $model = BillAccount::query()
            ->where('user_id', $request->user()->id)
            ->findOrFail($account);

        $model->delete();

        return response()->noContent();
    }

    /**
     * @return array<string, list<string>>
     */
    private function paymentRules(): array
    {
        return [
            'provider_id' => ['required', 'integer'],
            'account_number' => ['required', 'string', 'min:3', 'max:32'],
            'product_id' => ['nullable', 'integer', 'min:1'],
            'amount' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
