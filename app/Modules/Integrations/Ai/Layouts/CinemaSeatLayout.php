<?php

namespace App\Modules\Integrations\Ai\Layouts;

use App\Modules\Cinema\Models\CinemaShowtime;
use App\Modules\Cinema\Services\CinemaTicketingService;
use Illuminate\Database\Eloquent\Model;

class CinemaSeatLayout implements LayoutTarget
{
    private const MIN_ROWS = 2;

    private const MAX_ROWS = 24;

    private const MIN_PER_ROW = 2;

    private const MAX_PER_ROW = 40;

    public function __construct(private readonly CinemaTicketingService $ticketing) {}

    public function key(): string
    {
        return 'cinema_seats';
    }

    public function label(): string
    {
        return 'Cinema seating plan';
    }

    public function subjectModel(): ?string
    {
        return CinemaShowtime::class;
    }

    public function findSubject(int $subjectId): ?Model
    {
        return CinemaShowtime::query()->with('venue')->find($subjectId);
    }

    public function candidates(int $limit): array
    {
        return CinemaShowtime::query()
            ->where('status', CinemaShowtime::STATUS_SCHEDULED)
            ->whereNull('seat_layout')
            ->where('seats_sold', 0)
            ->where('starts_at', '>', now()->addHours(6))
            ->orderBy('starts_at')
            ->limit($limit)
            ->pluck('id')
            ->all();
    }

    public function facts(?Model $subject): array
    {
        if (! $subject instanceof CinemaShowtime) {
            return [];
        }

        return [
            'movie' => (string) ($subject->movie?->title ?? 'an unnamed movie'),
            'venue' => (string) ($subject->venue?->name ?? 'the venue'),
            'city' => (string) ($subject->venue?->city ?? ''),
            'screen' => (string) ($subject->screen_name ?? 'the main screen'),
            'total_seats' => max(0, (int) $subject->total_seats),
        ];
    }

    public function prompt(array $facts): string
    {
        $known = $facts['total_seats'] > 0
            ? "The screen holds exactly {$facts['total_seats']} seats, so rows * seats_per_row must equal {$facts['total_seats']}."
            : 'No capacity is recorded yet, so choose a plausible boutique-screen size between 20 and 300 seats.';

        return "You plan the seating grid of a cinema screen for the Atutu app.\n"
            ."Screen: {$facts['screen']} at {$facts['venue']}".($facts['city'] !== '' ? ', '.$facts['city'] : '')
            ." showing {$facts['movie']}.\n"
            .$known."\n"
            .'Rows run front to back, seats_per_row is the width of each row and aisle_after is the seat number the '
            ."centre aisle sits after.\n"
            ."Keep rows between ".self::MIN_ROWS." and ".self::MAX_ROWS." and seats_per_row between "
            .self::MIN_PER_ROW.' and '.self::MAX_PER_ROW.'. Prefer a nearly rectangular room: avoid deep thin rows '
            ."and very wide shallow ones, keep the aisle near the middle, and leave sightlines comfortable for a "
            ."long film.\n"
            ."reason is one short sentence, at most 24 words, explaining the shape.\n"
            .'Return JSON only: {"rows":8,"seats_per_row":12,"aisle_after":6,"reason":"..."}';
    }

    public function normalize(array $raw, array $facts): ?array
    {
        $rows = (int) ($raw['rows'] ?? 0);
        $perRow = (int) ($raw['seats_per_row'] ?? 0);

        if ($rows < self::MIN_ROWS || $rows > self::MAX_ROWS
            || $perRow < self::MIN_PER_ROW || $perRow > self::MAX_PER_ROW) {
            return null;
        }

        $capacity = max(0, (int) $facts['total_seats']);

        if ($capacity > 0 && $rows * $perRow !== $capacity) {
            return null;
        }

        if ($capacity === 0 && ($rows * $perRow < 20 || $rows * $perRow > 300)) {
            return null;
        }

        $aisle = max(1, min($perRow - 1, (int) ($raw['aisle_after'] ?? intdiv($perRow, 2))));
        $reason = trim(preg_replace('/\s+/', ' ', (string) ($raw['reason'] ?? '')) ?? '');

        return [
            'rows' => $rows,
            'seats_per_row' => $perRow,
            'aisle_after' => $aisle,
            'total_seats' => $rows * $perRow,
            'reason' => mb_substr($reason, 0, 200),
        ];
    }

    public function fallback(array $facts): array
    {
        $capacity = max(0, (int) $facts['total_seats']);
        $rows = $capacity > 0 ? $this->bestRows($capacity) : 8;
        $perRow = $capacity > 0 ? intdiv($capacity, $rows) : 12;

        return [
            'rows' => $rows,
            'seats_per_row' => $perRow,
            'aisle_after' => max(1, intdiv($perRow, 2)),
            'total_seats' => $rows * $perRow,
            'reason' => 'Default grid for this screen size.',
        ];
    }

    public function canApply(): bool
    {
        return true;
    }

    public function apply(?Model $subject, array $layout): bool
    {
        if (! $subject instanceof CinemaShowtime
            || $subject->seat_layout !== null
            || (int) $subject->seats_sold > 0) {
            return false;
        }

        $capacity = max(0, (int) $subject->total_seats);

        if ($capacity > 0 && $capacity !== (int) $layout['total_seats']) {
            return false;
        }

        $this->ticketing->generateSeats(
            $subject,
            (int) $layout['rows'],
            (int) $layout['seats_per_row'],
            (int) $layout['aisle_after'],
        );

        return true;
    }

    private function bestRows(int $capacity): int
    {
        $target = (int) round(sqrt($capacity));
        $best = 1;
        $gap = PHP_INT_MAX;

        for ($rows = self::MIN_ROWS; $rows <= min(self::MAX_ROWS, $capacity); $rows++) {
            if ($capacity % $rows !== 0) {
                continue;
            }

            $distance = abs($rows - $target);

            if ($distance < $gap) {
                $gap = $distance;
                $best = $rows;
            }
        }

        return max(self::MIN_ROWS, $best);
    }
}
