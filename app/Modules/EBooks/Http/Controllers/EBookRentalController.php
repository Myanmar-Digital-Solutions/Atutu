<?php

namespace App\Modules\EBooks\Http\Controllers;

use App\Modules\EBooks\Models\EBookRental;
use App\Modules\EBooks\Models\EBookRentalPlan;
use App\Modules\EBooks\Services\EBookRentalService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Product;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The borrowing half of the shelf: what a loan costs, taking one, extending it, returning it
 * early, and the ledger a member sees when they ask where the fortnight's money went.
 *
 * Money leaves the wallet in `EBookRentalService`, not here. These methods only shape the
 * request, hand the member back the rental plus their new balance, and leave the answer to the
 * service so the scheduler's collection and a tap on "renew" cannot drift apart.
 */
class EBookRentalController extends Controller
{
    public function __construct(
        private readonly EBookRentalService $rentals,
        private readonly WalletService $wallets,
    ) {}

    public function plans(): JsonResponse
    {
        return response()->json([
            'plans' => $this->rentals->plans(),
            'currency' => config('atutu.ebooks.currency', 'MMK'),
            'rules' => [
                'min_days' => (int) config('atutu.ebooks.rental.min_days', 1),
                'max_active' => (int) config('atutu.ebooks.rental.max_active', 12),
                'grace_days' => (int) config('atutu.ebooks.rental.grace_days', 3),
                'refund_partial' => (bool) config('atutu.ebooks.rental.refund_partial', true),
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $live = $this->rentals->live($user);

        return response()->json([
            'data' => $live->map(fn (EBookRental $rental): array => $this->row($rental))->values()->all(),
            'history' => $this->rentals->history($user, 30)
                ->map(fn (EBookRental $rental): array => $this->row($rental))
                ->values()
                ->all(),
            'cycle' => $this->rentals->cycleState($user),
            'plans' => $this->rentals->plans(),
            'wallet' => $this->wallets->summary($user),
        ]);
    }

    public function quote(Request $request, Product $product): JsonResponse
    {
        abort_unless($product->isEbook() && $product->is_active, 404);

        $validated = $request->validate([
            'plan_id' => ['nullable', 'integer', 'min:1'],
            'days' => ['nullable', 'integer', 'min:1', 'max:120'],
        ]);

        $plan = isset($validated['plan_id'])
            ? EBookRentalPlan::query()->where('is_active', true)->find((int) $validated['plan_id'])
            : null;

        $quote = $this->rentals->quote(
            $product,
            $plan,
            isset($validated['days']) ? (int) $validated['days'] : null,
        );

        $user = $request->user();
        $open = $user === null ? null : $this->rentals->openRental($user, $product);

        return response()->json($quote + [
            'held' => $open?->payload(),
            'wallet' => $user === null ? null : $this->wallets->summary($user),
        ]);
    }

    /**
     * Take a book. The charge is settled inside the service, so a member who is short on
     * balance gets a validation error naming the amount they need rather than a loan that
     * opens and then fails to pay for.
     */
    public function store(Request $request, Product $product): JsonResponse
    {
        abort_unless($product->isEbook(), 404);

        $user = $this->user($request);

        $validated = $request->validate([
            'plan_id' => ['nullable', 'integer', 'min:1'],
            'days' => ['nullable', 'integer', 'min:1', 'max:120'],
            'auto_renew' => ['nullable', 'boolean'],
        ]);

        $rental = $this->rentals->start($user, $product, $validated);

        return response()->json([
            'rental' => $this->row($rental),
            'access' => ['can_read' => true, 'source' => 'rental'],
            'wallet' => $this->wallets->summary($user),
        ], 201);
    }

    public function renew(Request $request, EBookRental $rental): JsonResponse
    {
        $user = $this->user($request);

        return response()->json([
            'rental' => $this->row($this->rentals->renew($rental, $user)),
            'wallet' => $this->wallets->summary($user),
        ]);
    }

    public function destroy(Request $request, EBookRental $rental): JsonResponse
    {
        $user = $this->user($request);
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:180']]);

        $closed = $this->rentals->cancel($rental, $user, $validated['reason'] ?? null);

        return response()->json([
            'rental' => $this->row($closed),
            'refund' => (int) $closed->refund_amount,
            'wallet' => $this->wallets->summary($user),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(EBookRental $rental): array
    {
        return $rental->payload() + [
            'name' => $rental->product?->name,
            'author' => $rental->product?->authorLine(),
            'cover_url' => $rental->product?->image_url,
            'plan' => $rental->plan?->payload(),
        ];
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_if($user === null, 401);

        return $user;
    }
}
