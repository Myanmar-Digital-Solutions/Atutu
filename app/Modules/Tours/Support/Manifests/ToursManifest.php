<?php

namespace App\Modules\Tours\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Tours\Models\Tour;
use App\Modules\Tours\Models\TourBooking;
use App\Modules\Users\Models\User;

/**
 * Day trips, treks and guided tours.
 */
final class ToursManifest extends AbstractMiniAppModule
{
    protected string $slug = 'tours';

    protected string $name = 'Tours';

    protected string $description = 'Day trips, treks and cultural tours with local guides.';

    protected string $icon = 'tour';

    protected string $color = '#059669';

    protected int $position = 28;

    protected string $module = 'Tours';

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
            'home' => MiniAppLink::make('home', 'tours', label: 'Tours'),
            'tour' => MiniAppLink::make('tour', 'tours', ['id', 'tour_id', 'booking_id'], label: 'Tour'),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'tours',
                'Tours',
                Tour::class,
                ['title', 'summary', 'description', 'city', 'operator_name'],
                'tour',
                'title',
                ['tour_id' => 'id'],
                'city',
                'published',
            ),
        ];
    }

    public function entities(): array
    {
        return ['tour.booking'];
    }

    public function relatedApps(): array
    {
        return ['stays', 'locations', 'weather'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $booking = TourBooking::query()
            ->where('user_id', $user->id)
            ->where('status', TourBooking::STATUS_CONFIRMED)
            ->whereHas('departure', fn ($query) => $query->where('starts_at', '>=', now()))
            ->with('departure')
            ->latest('id')
            ->first();

        return $booking?->departure?->starts_at !== null
            ? $this->entry('Tour '.$this->dayLabel($booking->departure->starts_at), StatusTone::INFO)
            : null;
    }
}
