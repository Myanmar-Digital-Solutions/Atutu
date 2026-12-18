<?php

namespace App\Modules\Expo\Support\Manifests;

use App\Modules\Expo\Http\Controllers\ExpoDeskController;
use App\Modules\Expo\Models\ExpoEvent;
use App\Modules\MiniApps\Support\Bundle\BundleTier;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;

/**
 * The organiser's and hall staff's side of a trade fair: the live crowd board, the booth
 * status wall, the notice composer and the gate scan.
 *
 * Visitors are not here. A walk-in has two bars of signal and no reason to install
 * anything, so they get the hosted page at `expo/{slug}`; this bundle is for the dozen
 * people who carry a reason to be on the floor after closing.
 *
 * @see ExpoDeskController
 */
final class ExpoManifest extends AbstractMiniAppModule
{
    protected string $slug = 'expo';

    protected string $name = 'Trade Expo Desk';

    protected string $description = 'ကုန်စည်ပြပွဲ စီစဉ်သူနှင့် ခန်းမဝန်ထမ်းများအတွက် — လူသွားလုပ်, Booth အခြေအနေ, အသိပေးချက်နှင့် တံခါးစစ်ခြင်း။';

    protected string $icon = 'handshake';

    protected string $color = '#C8102E';

    protected int $position = 50;

    protected string $module = 'Expo';

    /**
     * The floor plan is a canvas of rectangles with a photo behind it, and the board is a
     * set of bars no native screen in the binary draws. A downloadable bundle also means an
     * organiser can be handed a fix on the day of the fair without waiting for a release.
     */
    protected string $delivery = BundleTier::WEB;

    /**
     * A notice an organiser pushes is a notification, so the bundle declares that up front
     * rather than meeting the permission on the floor with a queue of staff waiting.
     *
     * `network.write` stays out even though every desk action is a PATCH or POST: the registry
     * only accepts a capability some other module provides through a CapabilityHandler, and
     * nothing answers that name. The bridge's write gate belongs to the phone, not here.
     */
    public function consumes(): array
    {
        return ['notifications.send'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'expo', label: 'My fairs'),
            'pulse' => MiniAppLink::make('pulse', 'expo', ['slug'], 'Live board'),
            'floor' => MiniAppLink::make('floor', 'expo', ['slug'], 'Booth wall'),
            'notice' => MiniAppLink::make('notice', 'expo', ['slug'], 'Write a notice'),
            'gate' => MiniAppLink::make('gate', 'expo', ['slug'], 'Gate scan'),
        ];
    }

    public function relatedApps(): array
    {
        return ['events', 'businesses', 'promotions', 'locations'];
    }

    /**
     * Only the people who run a fair should see a tile at all, and an organiser walking a
     * 200-stand floor wants the count of who is on today, not a generic greeting.
     *
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $running = ExpoEvent::query()
            ->where(fn ($query) => $query
                ->where('organizer_user_id', $user->id)
                ->orWhereHas('staff', fn ($staff) => $staff->where('user_id', $user->id)->where('is_active', true)))
            ->whereDate('ends_at', '>=', Carbon::now(ExpoEvent::FALLBACK_TIMEZONE)->toDateString())
            ->orderBy('starts_at')
            ->get();

        if ($running->isEmpty()) {
            return null;
        }

        $open = $running->first(fn (ExpoEvent $event): bool => $event->isOpenNow());

        if ($open === null) {
            return $this->entry($running->count().' fair'.($running->count() === 1 ? '' : 's').', none open today', StatusTone::INFO);
        }

        return $this->entry(
            'Day '.$open->dayNumber().' · '.$open->name,
            StatusTone::POSITIVE,
        );
    }
}
