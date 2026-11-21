<?php

namespace App\Modules\Trade\Services;

use App\Modules\Trade\Models\TradeFavorite;
use App\Modules\Trade\Models\TradeListing;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeProduct;
use App\Modules\Users\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class FavoritesService
{
    /**
     * @var list<class-string<Model>>
     */
    private const ALLOWED = [
        TradeProduct::class,
        TradeListing::class,
        TradeOrganization::class,
    ];

    /**
     * @return array{favorited: bool, favorites_count: int}
     */
    public function toggle(User $user, string $type, int $id): array
    {
        $modelClass = $this->resolveType($type);
        $model = $modelClass::query()->findOrFail($id);

        $existing = TradeFavorite::query()
            ->where('user_id', $user->id)
            ->where('favoritable_type', $model->getMorphClass())
            ->where('favoritable_id', $model->getKey())
            ->first();

        $favorited = false;

        if ($existing !== null) {
            $existing->delete();
        } else {
            $limit = max(1, (int) config('atutu.trades.favorites.limit', 200));
            $count = TradeFavorite::query()->where('user_id', $user->id)->count();

            if ($count >= $limit) {
                throw ValidationException::withMessages([
                    'favorite' => ['You have reached your saved-items limit.'],
                ]);
            }

            TradeFavorite::query()->create([
                'user_id' => $user->id,
                'favoritable_type' => $model->getMorphClass(),
                'favoritable_id' => $model->getKey(),
            ]);

            $favorited = true;
        }

        return [
            'favorited' => $favorited,
            'favorites_count' => TradeFavorite::query()->where('user_id', $user->id)->count(),
        ];
    }

    public function isFavorited(User $user, Model $model): bool
    {
        return TradeFavorite::query()
            ->where('user_id', $user->id)
            ->where('favoritable_type', $model->getMorphClass())
            ->where('favoritable_id', $model->getKey())
            ->exists();
    }

    public function resolveType(string $type): string
    {
        $map = [
            'product' => TradeProduct::class,
            'listing' => TradeListing::class,
            'organization' => TradeOrganization::class,
        ];

        if (! isset($map[$type])) {
            throw ValidationException::withMessages([
                'type' => ['Choose a valid favorite type.'],
            ]);
        }

        return $map[$type];
    }

    /**
     * @return LengthAwarePaginator
     */
    public function paginate(User $user, ?string $type = null)
    {
        $limit = max(1, (int) config('atutu.trades.list_limit', 30));

        return TradeFavorite::query()
            ->where('user_id', $user->id)
            ->when($type !== null, fn ($query) => $query->where('favoritable_type', $this->resolveType($type)))
            ->with('favoritable')
            ->latest('id')
            ->paginate($limit);
    }
}
