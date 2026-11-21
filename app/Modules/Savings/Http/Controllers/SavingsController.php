<?php

namespace App\Modules\Savings\Http\Controllers;

use App\Modules\Savings\Http\Resources\SavingsAccountResource;
use App\Modules\Savings\Http\Resources\SavingsPlanResource;
use App\Modules\Savings\Models\SavingsAccount;
use App\Modules\Savings\Models\SavingsPlan;
use App\Modules\Savings\Services\SavingsService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SavingsController extends Controller
{
    public function plans(Request $request, SavingsService $savings): JsonResponse
    {
        return response()->json([
            'currency' => (string) config('atutu.wallet.currency', 'ATT'),
            'plans' => SavingsPlanResource::collection($savings->plans())->resolve($request),
        ]);
    }

    public function index(Request $request, SavingsService $savings): JsonResponse
    {
        $summary = $savings->summary($request->user());

        return response()->json([
            'currency' => $summary['currency'],
            'total_principal' => $summary['total_principal'],
            'total_interest' => $summary['total_interest'],
            'total_balance' => $summary['total_balance'],
            'active_count' => $summary['active_count'],
            'accounts' => SavingsAccountResource::collection($summary['accounts'])->resolve($request),
        ]);
    }

    public function show(
        Request $request,
        int $account,
        SavingsService $savings,
    ): JsonResponse {
        $model = $this->accountFor($request, $account);
        $savings->refresh($model);

        return response()->json([
            'account' => $this->accountPayload($model),
        ]);
    }

    public function store(
        Request $request,
        SavingsService $savings,
        WalletService $wallets,
    ): JsonResponse {
        $validated = $request->validate([
            'plan_id' => ['required', 'integer', 'exists:savings_plans,id'],
            'amount' => ['required', 'integer', 'min:1'],
            'name' => ['nullable', 'string', 'max:120'],
        ]);

        $plan = SavingsPlan::query()->active()->findOrFail($validated['plan_id']);

        $model = $savings->open(
            $request->user(),
            $plan,
            (int) $validated['amount'],
            $validated['name'] ?? null,
        );

        return response()->json([
            'account' => $this->accountPayload($model),
            'wallet' => $wallets->summary($request->user()),
        ], 201);
    }

    public function deposit(
        Request $request,
        int $account,
        SavingsService $savings,
        WalletService $wallets,
    ): JsonResponse {
        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
        ]);

        $model = $this->accountFor($request, $account);
        $model = $savings->deposit($request->user(), $model, (int) $validated['amount']);

        return response()->json([
            'account' => $this->accountPayload($model),
            'wallet' => $wallets->summary($request->user()),
        ], 201);
    }

    public function withdraw(
        Request $request,
        int $account,
        SavingsService $savings,
        WalletService $wallets,
    ): JsonResponse {
        $validated = $request->validate([
            'amount' => ['nullable', 'integer', 'min:1'],
        ]);

        $model = $this->accountFor($request, $account);
        $result = $savings->withdraw(
            $request->user(),
            $model,
            isset($validated['amount']) ? (int) $validated['amount'] : null,
        );

        return response()->json([
            'account' => $this->accountPayload($result['account']),
            'payout' => [
                'total' => $result['interest_paid'] + $result['principal_paid'],
                'principal' => $result['principal_paid'],
                'interest' => $result['interest_paid'],
            ],
            'wallet' => $wallets->summary($request->user()),
        ]);
    }

    private function accountFor(Request $request, int $id): SavingsAccount
    {
        return SavingsAccount::query()
            ->where('user_id', $request->user()->id)
            ->findOrFail($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function accountPayload(SavingsAccount $account): array
    {
        $account->load([
            'plan',
            'transactions' => fn ($query) => $query->latest('id')->limit(50),
        ]);
        $account->setRelation(
            'transactions',
            $account->transactions->sortBy('id')->values(),
        );

        return (new SavingsAccountResource($account))->resolve();
    }
}
