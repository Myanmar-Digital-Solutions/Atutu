<?php

namespace App\Modules\Cinema\Support\Manifests;

use App\Modules\Cinema\Models\CinemaShowtime;
use App\Modules\Cinema\Models\CinemaTicket;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Showtimes and movie tickets.
 */
final class CinemaManifest extends AbstractMiniAppModule
{
    protected string $slug = 'cinema';

    protected string $name = 'Cinema';

    protected string $description = 'Showtimes and movie tickets at cinemas near you.';

    protected string $icon = 'movie';

    protected string $color = '#7C3AED';

    protected int $position = 27;

    protected string $module = 'Cinema';

    public function consumes(): array
    {
        return ['wallet.charge', 'wallet.refund'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'cinema', label: 'Cinema'),
            'ticket' => MiniAppLink::make('ticket', 'cinema', ['id', 'ticket_id', 'showtime_id'], label: 'Ticket'),
        ];
    }

    public function entities(): array
    {
        return ['cinema.ticket'];
    }

    public function relatedApps(): array
    {
        return ['events', 'dining', 'nearby'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $showtimeIds = CinemaTicket::query()
            ->where('user_id', $user->id)
            ->where('status', CinemaTicket::STATUS_VALID)
            ->pluck('cinema_showtime_id');

        $count = $showtimeIds->isEmpty()
            ? 0
            : CinemaShowtime::query()
                ->whereIn('id', $showtimeIds)
                ->where('starts_at', '>=', now())
                ->count();

        return $count > 0 ? $this->entry($this->count($count, 'ticket'), StatusTone::INFO, $count) : null;
    }
}
