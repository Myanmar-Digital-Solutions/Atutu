<?php

namespace App\Modules\Calendar\Support\Manifests;

use App\Modules\Calendar\Models\CalendarEvent;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * The Myanmar calendar, almanac and personal dated entries.
 *
 * Nested by design rather than a launcher tile: the mobile launcher carries it in the
 * Essential Apps rail (`_essentialApps`), which opens `CalendarShell` directly, and the
 * web desk reads the almanac in its own pane. A tile here would only add a placeholder
 * on the web client, so the entry point stays in those hosts instead of the grid.
 */
final class CalendarManifest extends AbstractMiniAppModule
{
    protected string $slug = 'calendar';

    protected string $name = 'Myanmar Calendar';

    protected string $description = 'Myanmar calendar, almanac, holidays and your dated entries.';

    protected string $icon = 'calendar';

    protected string $color = '#0B6E8F';

    protected int $position = 64;

    protected string $module = 'Calendar';

    protected bool $tile = false;

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'calendar', label: 'Myanmar Calendar'),
            'day' => MiniAppLink::make('day', 'calendar-day', ['date'], label: 'Calendar day'),
            'event' => MiniAppLink::make('event', 'calendar-event', ['event_id', 'date'], label: 'Calendar entry'),
        ];
    }

    /**
     * @return list<string>
     */
    public function entities(): array
    {
        return ['calendar.event'];
    }

    /**
     * @return list<string>
     */
    public function relatedApps(): array
    {
        return ['events', 'meetup', 'attendance'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $today = CalendarEvent::query()
            ->where('status', CalendarEvent::STATUS_PENDING)
            ->whereDate('starts_at', today())
            ->where(function ($query) use ($user): void {
                $query->where('user_id', $user->id)->orWhere('assigned_to', $user->id);
            })
            ->count();

        if ($today === 0) {
            return null;
        }

        return $this->entry($this->count($today, 'entry', 'entries').' today', StatusTone::INFO, $today);
    }
}
