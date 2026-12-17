<?php

namespace App\Modules\Bookings\Support\Manifests;

use App\Modules\Bookings\Models\BookingProperty;
use App\Modules\Bookings\Models\BookingStay;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Hotels, resorts and homestays.
 */
final class StaysManifest extends AbstractMiniAppModule
{
    protected string $slug = 'stays';

    protected string $name = 'Stays';

    protected string $description = 'Book hotels, resorts and homestays across Myanmar.';

    protected string $icon = 'hotel';

    protected string $color = '#0D9488';

    protected int $position = 24;

    protected string $module = 'Bookings';

    public function consumes(): array
    {
        return ['wallet.charge', 'wallet.refund', 'chat.share', 'rewards.award'];
    }

    public function publishes(): array
    {
        return ['stays.booking.confirmed', 'stays.booking.cancelled'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'stays', label: 'Stays'),
            'stay' => MiniAppLink::make('stay', 'stays', ['id', 'booking_id', 'check_in'], label: 'Stay'),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'stays',
                'Places to stay',
                BookingProperty::class,
                ['name', 'description', 'city', 'address'],
                'stay',
                'name',
                ['id' => 'id'],
                'city',
                'published',
            ),
        ];
    }

    public function entities(): array
    {
        return ['booking.stay'];
    }

    public function relatedApps(): array
    {
        return ['tours', 'events', 'taxi'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $stay = BookingStay::query()
            ->where('user_id', $user->id)
            ->where('status', BookingStay::STATUS_CONFIRMED)
            ->whereDate('check_in', '>=', today())
            ->orderBy('check_in')
            ->first();

        return $stay?->check_in !== null
            ? $this->entry('Check-in '.$this->dayLabel($stay->check_in), StatusTone::INFO)
            : null;
    }
}
