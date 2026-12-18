<?php

namespace App\Modules\Expo\Support;

use App\Modules\Expo\Models\ExpoBooth;
use App\Modules\Expo\Models\ExpoEvent;
use App\Modules\Expo\Models\ExpoStaff;
use App\Modules\Expo\Models\ExpoVisit;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * What the organiser and the hall staff are allowed to see, and the numbers they are
 * watching while the doors are open.
 *
 * A scanner at a gate and the person writing the announcement are not the same role, so
 * the two write doors are checked apart; both read the same pulse.
 */
class ExpoDesk
{
    public function manageable(ExpoEvent $event, ?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        if ((int) $user->id === (int) $event->organizer_user_id || $user->isAdmin()) {
            return true;
        }

        return ExpoStaff::query()
            ->where('expo_event_id', $event->id)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->whereIn('role', [ExpoStaff::ROLE_OWNER, ExpoStaff::ROLE_MANAGER])
            ->exists();
    }

    public function mayScan(ExpoEvent $event, ?User $user): bool
    {
        if ($this->manageable($event, $user)) {
            return true;
        }

        return $user !== null && ExpoStaff::query()
            ->where('expo_event_id', $event->id)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->exists();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function mine(User $user): array
    {
        // An admin is treated as an owner by `manageable()`, so the list has to show them
        // every fair too — otherwise the desk opens on an empty screen they cannot act on.
        $owned = $user->isAdmin()
            ? ExpoEvent::query()
            : ExpoEvent::query()->where(fn ($query) => $query
                ->where('organizer_user_id', $user->id)
                ->orWhereHas('staff', fn ($staff) => $staff->where('user_id', $user->id)->where('is_active', true)));

        return $owned
            ->orderByDesc('starts_at')
            ->get()
            ->map(fn (ExpoEvent $event): array => [
                'id' => $event->id,
                'slug' => $event->slug,
                'name' => $event->name,
                'name_myanmar' => $event->name_myanmar,
                'city' => $event->city,
                'status' => $event->status,
                'starts_at' => $event->wall($event->starts_at)?->toIso8601String(),
                'ends_at' => $event->wall($event->ends_at)?->toIso8601String(),
                'is_open_now' => $event->isOpenNow(),
                'role' => (int) $user->id === (int) $event->organizer_user_id || $user->isAdmin()
                    ? ExpoStaff::ROLE_OWNER
                    : (string) $event->staff()->where('user_id', $user->id)->first()?->role,
            ])
            ->values()
            ->all();
    }

    /**
     * The live board: how many people are in today, how the day is filling, which halls
     * and booths are carrying the traffic, and how much of the floor is actually staffed.
     *
     * @return array<string, mixed>
     */
    public function pulse(ExpoEvent $event, ?string $date = null): array
    {
        $date = $date ?? $event->localNow()->toDateString();

        return [
            'date' => $date,
            'visitors' => $this->distinctVisitors($event, $date),
            'touches' => ExpoVisit::query()
                ->where('expo_event_id', $event->id)
                ->onDate($date)
                ->count(),
            'hours' => $this->hourly($event, $date),
            'halls' => $this->byHall($event, $date),
            'booths' => $this->topBooths($event, $date),
            'exhibitors' => $this->topExhibitors($event, $date),
            'entries' => $this->byEntry($event, $date),
            'floor' => $this->floor($event),
        ];
    }

    private function distinctVisitors(ExpoEvent $event, string $date): int
    {
        return (int) ExpoVisit::query()
            ->where('expo_event_id', $event->id)
            ->onDate($date)
            ->whereNotNull('visitor_token')
            ->distinct()
            ->count('visitor_token');
    }

    /**
     * Every hour between the doors opening and now, filled with zero where nobody came,
     * because a chart that skips quiet hours reads as a busier day than it was.
     *
     * @return list<array{hour: int, visitors: int, touches: int}>
     */
    private function hourly(ExpoEvent $event, string $date): array
    {
        $rows = ExpoVisit::query()
            ->selectRaw('visit_hour, count(*) as touches, count(distinct visitor_token) as visitors')
            ->where('expo_event_id', $event->id)
            ->onDate($date)
            ->groupBy('visit_hour')
            ->pluck('visitors', 'visit_hour');

        $touches = ExpoVisit::query()
            ->selectRaw('visit_hour, count(*) as c')
            ->where('expo_event_id', $event->id)
            ->onDate($date)
            ->groupBy('visit_hour')
            ->pluck('c', 'visit_hour');

        $open = (int) substr($event->daily_open_time, 0, 2);
        $close = max($open, (int) substr($event->daily_close_time, 0, 2));
        $local = $event->localNow();
        $now = (int) $local->format('G');
        // Before the doors open there is no "so far today" to cut at, so the board shows the
        // whole window with empty bars — the shape of the day a hall crew plans against.
        $same = $local->toDateString() === $date;
        $last = $same && $now > $open ? min($close, $now) : $close;

        // A hall crew that scans a stand at 06:00, or a straggler after the doors shut, is
        // still traffic the organiser wants to see, so any hour with a row joins the board.
        $buckets = array_unique(array_merge(
            range($open, max($open, $last)),
            array_map('intval', array_keys($rows->all())),
            array_map('intval', array_keys($touches->all())),
        ));
        sort($buckets);

        $series = [];

        foreach ($buckets as $hour) {
            $series[] = [
                'hour' => $hour,
                'visitors' => (int) ($rows[$hour] ?? 0),
                'touches' => (int) ($touches[$hour] ?? 0),
            ];
        }

        return $series;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function byHall(ExpoEvent $event, string $date): array
    {
        return $event->halls()
            ->get()
            ->map(fn ($hall): array => [
                'id' => $hall->id,
                'code' => $hall->code,
                'name' => $hall->name,
                'color' => $hall->color ?: $event->theme_color,
                'booths' => ExpoBooth::query()->where('expo_hall_id', $hall->id)->where('is_active', true)->count(),
                'visitors' => (int) ExpoVisit::query()
                    ->where('expo_event_id', $event->id)
                    ->where('expo_hall_id', $hall->id)
                    ->onDate($date)
                    ->distinct()
                    ->count('visitor_token'),
            ])
            ->sortByDesc('visitors')
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function topBooths(ExpoEvent $event, string $date, int $limit = 12): array
    {
        $codes = ExpoBooth::query()
            ->where('expo_event_id', $event->id)
            ->pluck('code', 'id');

        return array_map(
            fn (array $row): array => $row + ['code' => (string) ($codes[$row['target']] ?? '')],
            $this->grouped($event, $date, 'expo_booth_id', $limit),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function topExhibitors(ExpoEvent $event, string $date, int $limit = 12): array
    {
        $names = DB::table('expo_exhibitors')
            ->where('expo_event_id', $event->id)
            ->pluck('name', 'id');

        return array_map(
            fn (array $row): array => $row + ['name' => (string) ($names[$row['target']] ?? '')],
            $this->grouped($event, $date, 'expo_exhibitor_id', $limit),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function grouped(ExpoEvent $event, string $date, string $column, int $limit): array
    {
        return DB::table('expo_visits')
            ->selectRaw("{$column} as target, count(*) as touches, count(distinct visitor_token) as visitors")
            ->where('expo_event_id', $event->id)
            ->whereDate('visit_date', $date)
            ->whereNotNull($column)
            ->groupBy($column)
            ->orderByDesc('visitors')
            ->limit($limit)
            ->get()
            ->map(fn ($row): array => [
                'target' => (int) $row->target,
                'touches' => (int) $row->touches,
                'visitors' => (int) $row->visitors,
            ])
            ->all();
    }

    /**
     * Which door the traffic came through, since a QR pasted on a stand behaves nothing
     * like someone finding the fair by search.
     *
     * @return array<string, int>
     */
    private function byEntry(ExpoEvent $event, string $date): array
    {
        return ExpoVisit::query()
            ->selectRaw('entry, count(distinct visitor_token) as visitors')
            ->where('expo_event_id', $event->id)
            ->onDate($date)
            ->groupBy('entry')
            ->pluck('visitors', 'entry')
            ->map(fn ($value): int => (int) $value)
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function floor(ExpoEvent $event): array
    {
        $counts = ExpoBooth::query()
            ->where('expo_event_id', $event->id)
            ->where('is_active', true)
            ->selectRaw('status, count(*) as c')
            ->groupBy('status')
            ->pluck('c', 'status');

        $total = (int) $counts->sum();

        return [
            'total' => $total,
            'by_status' => $counts->map(fn ($value): int => (int) $value)->all(),
            'filled_pct' => $total > 0
                ? (int) round(100 * (int) ($counts[ExpoBooth::STATUS_OCCUPIED] ?? 0) / $total)
                : 0,
        ];
    }
}
