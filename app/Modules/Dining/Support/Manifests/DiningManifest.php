<?php

namespace App\Modules\Dining\Support\Manifests;

use App\Modules\Dining\Models\DiningReservation;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Table reservations at directory restaurants.
 */
final class DiningManifest extends AbstractMiniAppModule
{
    protected string $slug = 'dining';

    protected string $name = 'Dining';

    protected string $description = 'Reserve tables at restaurants across Myanmar.';

    protected string $icon = 'restaurant';

    protected string $color = '#D9480F';

    protected int $position = 26;

    protected string $module = 'Dining';

    public function consumes(): array
    {
        return ['wallet.charge', 'wallet.refund', 'chat.share'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'dining', label: 'Dining'),
            'reservation' => MiniAppLink::make('reservation', 'dining', [
                'id',
                'reservation_id',
                'business_id',
                'reservation_date',
            ], label: 'Table booking'),
        ];
    }

    public function entities(): array
    {
        return ['dining.reservation'];
    }

    public function relatedApps(): array
    {
        return ['restaurants', 'events', 'wallet'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $reservation = DiningReservation::query()
            ->where('user_id', $user->id)
            ->where('status', DiningReservation::STATUS_CONFIRMED)
            ->whereDate('reservation_date', '>=', today())
            ->orderBy('reservation_date')
            ->orderBy('reservation_time')
            ->first();

        if ($reservation?->reservation_date === null) {
            return null;
        }

        $day = $this->dayLabel($reservation->reservation_date);
        $label = $day === 'today' && $reservation->reservation_time
            ? 'Table '.substr((string) $reservation->reservation_time, 0, 5)
            : 'Table '.$day;

        return $this->entry($label, StatusTone::INFO);
    }
}
