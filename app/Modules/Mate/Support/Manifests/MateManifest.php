<?php

namespace App\Modules\Mate\Support\Manifests;

use App\Modules\Mate\Models\MateMatch;
use App\Modules\Mate\Models\MateProfile;
use App\Modules\Mate\Models\MateRoom;
use App\Modules\Mate\Models\MateSwipe;
use App\Modules\Mate\Support\MateAccess;
use App\Modules\MiniApps\Support\Bundle\BundleTier;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Mate: meeting people you have never met, by voice first.
 *
 * Five surfaces behind one tile — the soul deck, a timed voice date, a party room with
 * microphones and gifts, a feed of words and pictures and clips, and an avatar built out of
 * layers. What they share is the anonymity rule: a handle and a generated face until two people
 * both say yes, and only a match turns a stranger back into a member.
 *
 * Mate is `native` rather than a downloadable bundle because every screen here is a list, a card
 * or a meter, all of which the compiled shell already draws — and because a deck that must never
 * deal a face the member already judged is a query, not a page somebody could keep offline.
 *
 * @see \App\Modules\Mate\Http\Controllers\MateDeskController
 */
final class MateManifest extends AbstractMiniAppModule
{
    protected string $slug = 'mate';

    protected string $name = 'Mate';

    protected string $description = 'တစ်ချက်တည်းနဲ့ သူအသစ်တွေကို တွေ့ဆုံရန် — Soul Game, Voice Game, Party Chat, Feed နှင့် Avatar။';

    protected string $icon = 'heart';

    protected string $color = '#FF3E8F';

    protected int $position = 54;

    protected string $module = 'Mate';

    protected string $delivery = BundleTier::NATIVE;

    /**
     * Diamonds are bought with ATT, so the wallet is a dependency stated up front, and a match
     * opens a thread — which is Chat's door, not a Mate one.
     */
    public function consumes(): array
    {
        return ['wallet.charge', 'chat.share', 'notifications.send'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'mate', label: 'Mate'),
            'soul' => MiniAppLink::make('soul', 'mate', label: 'Soul Game', defaults: ['rail' => 'soul']),
            'admirers' => MiniAppLink::make('admirers', 'mate', label: 'Likes You', defaults: ['rail' => 'admirers']),
            'matches' => MiniAppLink::make('matches', 'mate', label: 'Matches', defaults: ['rail' => 'matches']),
            'voice' => MiniAppLink::make('voice', 'mate', label: 'Voice Game', defaults: ['rail' => 'voice']),
            'party' => MiniAppLink::make('party', 'mate', label: 'Party Chat', defaults: ['rail' => 'party']),
            'room' => MiniAppLink::make('room', 'mate', ['room_id'], 'Room', ['rail' => 'party']),
            'feed' => MiniAppLink::make('feed', 'mate', label: 'Feed', defaults: ['rail' => 'feed']),
            'post' => MiniAppLink::make('post', 'mate', ['post_id'], 'Post', ['rail' => 'feed']),
            'avatar' => MiniAppLink::make('avatar', 'mate', label: 'Avatar', defaults: ['rail' => 'avatar']),
            'profile' => MiniAppLink::make('profile', 'mate', ['user_id'], 'Member', ['rail' => 'member']),
            'wallet' => MiniAppLink::make('wallet', 'mate', label: 'Diamonds', defaults: ['rail' => 'wallet']),
            'chat' => MiniAppLink::make('chat', 'chat', ['conversation_id', 'id'], 'Thread'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::for('mate.matched', 'mate.chat', ['match_id', 'conversation_id']),
            NotificationRoute::prefixed('mate.gift', 'mate.party', ['post_id', 'room_id']),
            NotificationRoute::prefixed('mate.post', 'mate.post', ['post_id'], requires: 'post_id'),
            NotificationRoute::for('mate.admirer', 'mate.admirers'),
        ];
    }

    public function entities(): array
    {
        return ['mate.profile', 'mate.match', 'mate.room', 'mate.post'];
    }

    public function relatedApps(): array
    {
        return ['chat', 'calls', 'voice', 'shorts', 'wallet', 'moments'];
    }

    /**
     * A member who has never opened Mate sees nothing here; a member with a match waiting sees the
     * count, because that is the one number that means somebody said yes back.
     *
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $access = app(MateAccess::class);

        if (! $access->available()) {
            return null;
        }

        $profile = MateProfile::query()->where('user_id', $user->id)->first();

        if ($profile === null) {
            return $this->entry('Meet someone new', StatusTone::INFO);
        }

        $matched = count(MateMatch::peerIds((int) $user->id));
        $waiting = MateSwipe::query()
            ->where('to_user_id', $user->id)
            ->whereIn('action', MateSwipe::LIKES)
            ->where('created_at', '>=', now()->subDay())
            ->count();

        if ($waiting > 0) {
            return $this->entry($waiting.' waiting to meet you', StatusTone::POSITIVE, $waiting);
        }

        if ($matched > 0) {
            return $this->entry($matched.' match'.($matched === 1 ? '' : 'es'), StatusTone::POSITIVE, $matched);
        }

        return MateRoom::query()->where('is_open', true)->where('visibility', 'public')->exists()
            ? $this->entry('A room is open right now', StatusTone::INFO)
            : null;
    }
}
