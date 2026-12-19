<?php

namespace App\Modules\Mate\Support;

use App\Modules\Mate\Models\MateAvatarItem;
use App\Modules\Mate\Models\MateAvatarOwned;
use App\Modules\Mate\Models\MateProfile;
use App\Modules\Mate\Models\MateWallet;
use App\Modules\Mate\Models\MateWalletEntry;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The avatar: a face built out of layers somebody else can read at a glance.
 *
 * Nothing here is an image. An item is a recipe — a kind, a palette, a shape — and every client
 * paints it, which is the only way the same hat matches across Android, the web shell and a room
 * seat without pushing art through a release. Ownership is a row, so a refund or a ban can be
 * unwound, and the equipped set is a tiny map of `kind => code` written once per change.
 *
 * The starter kit is granted on first entry rather than assumed: a member whose avatar is an empty
 * circle learns that Mate looks broken before they learn what it is for.
 */
final class MateAvatar
{
    public function __construct(
        private readonly MateAccess $access,
        private readonly MateDiamonds $diamonds,
    ) {}

    /**
     * Everything this member may wear, grouped in the order a client draws it.
     *
     * @return array{layers: list<array{kind: string, items: list<array<string, mixed>>}>, equipped: array<string, string>}
     */
    public function wardrobe(User $viewer): array
    {
        $this->access->assertAvailable();
        $profile = $this->access->profile($viewer);
        $owned = MateAvatarOwned::query()->where('user_id', $viewer->id)->pluck('item_id')->map(
            fn ($id): int => (int) $id
        )->all();
        $isVip = $profile->isVip();

        $items = MateAvatarItem::query()
            ->where('is_active', true)
            ->orderBy('sort')
            ->orderBy('diamonds')
            ->get();

        $grouped = [];

        foreach (MateAvatarItem::LAYERS as $kind) {
            $grouped[] = [
                'kind' => $kind,
                'items' => $items
                    ->where('kind', $kind)
                    ->map(fn (MateAvatarItem $item): array => $item->toClient(in_array((int) $item->id, $owned, true))
                        + [
                            'locked' => $item->vip_only && ! $isVip,
                            'affordable' => $item->diamonds > 0 ? (int) MateWallet::forUser($viewer->id)->diamonds >= (int) $item->diamonds : true,
                        ])
                    ->values()
                    ->all(),
            ];
        }

        return ['layers' => $grouped, 'equipped' => (array) ($profile->avatar_equipped ?? [])];
    }

    /**
     * Give a member every free item, once.
     *
     * Safe to call on any read path: the uniqueness constraint on (user, item) is what makes the
     * second call a no-op, so a profile created before this existed still ends up dressed.
     *
     * @return int how many rows were added
     */
    public function grantStarterKit(User $user): int
    {
        $free = MateAvatarItem::query()->where('is_active', true)->where('diamonds', 0)->get();
        $held = MateAvatarOwned::query()->where('user_id', $user->id)->pluck('item_id')->map(
            fn ($id): int => (int) $id
        )->all();
        $added = 0;

        foreach ($free as $item) {
            if (in_array((int) $item->id, $held, true)) {
                continue;
            }

            MateAvatarOwned::query()->create([
                'user_id' => $user->id,
                'item_id' => $item->id,
                'source' => 'grant',
            ]);
            ++$added;
        }

        $profile = MateProfile::forUser($user->id);

        // Only fill the map when the member has never chosen, otherwise a re-entry would wipe an
        // outfit they paid for.
        if ($added > 0 && (array) ($profile->avatar_equipped ?? []) === []) {
            $profile->forceFill(['avatar_equipped' => $this->defaultEquipped($free->all())])->save();
        }

        return $added;
    }

    /**
     * @return array<string, mixed>
     */
    public function buy(User $user, int $itemId): array
    {
        $this->access->assertAvailable();
        $item = MateAvatarItem::query()->where('is_active', true)->find($itemId);

        if ($item === null) {
            throw ValidationException::withMessages(['item' => ['No such piece.']]);
        }

        if ((int) $item->diamonds === 0) {
            return ['owned' => true, 'cost' => 0, 'balance' => (int) MateWallet::forUser($user->id)->diamonds];
        }

        if ($item->vip_only && ! MateProfile::forUser($user->id)->isVip()) {
            throw ValidationException::withMessages(['item' => ['That piece is for VIP members.']]);
        }

        return DB::transaction(function () use ($user, $item): array {
            $held = MateAvatarOwned::query()
                ->where('user_id', $user->id)
                ->where('item_id', $item->id)
                ->lockForUpdate()
                ->exists();

            if ($held) {
                // Already paid for: hand the diamonds back by never spending them.
                return ['owned' => true, 'cost' => 0, 'balance' => (int) MateWallet::forUser($user->id)->diamonds];
            }

            $entry = $this->diamonds->spend(
                $user,
                (int) $item->diamonds,
                MateWalletEntry::REASON_AVATAR,
                'Avatar: '.$item->name,
                $item,
            );

            MateAvatarOwned::query()->create([
                'user_id' => $user->id,
                'item_id' => $item->id,
                'source' => 'purchase',
                'wallet_entry_id' => $entry->id,
            ]);

            return ['owned' => true, 'cost' => (int) $item->diamonds, 'balance' => (int) $entry->balance_after];
        });
    }

    /**
     * Wear a set of pieces, or clear a layer.
     *
     * @param  array<string, string|null>  $byKind  kind => item code
     * @return array<string, string>
     */
    public function equip(User $user, array $byKind): array
    {
        $this->access->assertAvailable();
        $profile = $this->access->profile($user);
        $current = (array) ($profile->avatar_equipped ?? []);

        $wanted = [];

        foreach ($byKind as $kind => $code) {
            if (! in_array($kind, MateAvatarItem::LAYERS, true)) {
                throw ValidationException::withMessages(['layer' => ['There is no '.$kind.' layer.']]);
            }

            $code = is_string($code) ? trim($code) : '';

            if ($code === '') {
                unset($current[$kind]);

                continue;
            }

            $item = MateAvatarItem::query()->where('kind', $kind)->where('code', $code)->where('is_active', true)->first();

            if ($item === null) {
                throw ValidationException::withMessages(['item' => ['No such '.$kind.' called '.$code.'.']]);
            }

            if (! MateAvatarOwned::query()->where('user_id', $user->id)->where('item_id', $item->id)->exists()) {
                throw ValidationException::withMessages(['item' => ['You have not unlocked '.$item->name.' yet.']]);
            }

            $wanted[$kind] = $code;
        }

        // `array_replace`, not `$current + $wanted`: the union operator keeps the left side on a
        // repeated key, which would quietly refuse every change to a layer already worn.
        $equipped = $this->ordered(array_replace($current, $wanted));
        $profile->forceFill(['avatar_equipped' => $equipped])->save();

        return $equipped;
    }

    /**
     * Roll the generated face — the free half of "creativity and identity".
     */
    public function restyle(User $user, ?int $seed = null): int
    {
        $this->access->assertAvailable();
        $profile = $this->access->profile($user);
        $seed = $seed ?? random_int(1, 4294967295);
        $profile->forceFill(['avatar_seed' => $seed])->save();

        return $seed;
    }

    /**
     * @param  list<MateAvatarItem>  $items
     * @return array<string, string>
     */
    private function defaultEquipped(array $items): array
    {
        $map = [];

        foreach ($items as $item) {
            if (! isset($map[$item->kind])) {
                $map[$item->kind] = $item->code;
            }
        }

        return $this->ordered($map);
    }

    /**
     * Store the map in paint order so a client never has to guess which layer came first.
     *
     * @param  array<string, string>  $map
     * @return array<string, string>
     */
    private function ordered(array $map): array
    {
        $out = [];

        foreach (MateAvatarItem::LAYERS as $kind) {
            if (isset($map[$kind]) && is_string($map[$kind]) && $map[$kind] !== '') {
                $out[$kind] = $map[$kind];
            }
        }

        return $out;
    }
}
