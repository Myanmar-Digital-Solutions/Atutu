<?php

namespace App\Modules\GoldPos\Support;

use App\Modules\GoldPos\Models\GoldTicket;
use App\Modules\GoldPos\Models\Lot;
use App\Modules\GoldPos\Models\Pawn;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Services\SequenceService;

/**
 * The numbers a gold shop reads out loud: GT-0142, GL-0007, PW-0031.
 *
 * They come from the workspace counter rather than from the highest figure on
 * file, so two counters writing at the same second cannot be handed the same
 * slip. The seed matters once, on the first ticket a shop raises in Gold POS: a
 * shop that numbered its lots in a notebook for twenty years carries on from
 * where the notebook stopped instead of colliding with its own history.
 */
final class GoldNumbers
{
    public const TICKET = 'GT-';

    public const LOT = 'GL-';

    public const PAWN = 'PW-';

    public function __construct(private readonly SequenceService $sequences) {}

    public function ticket(SuiteWorkspace $workspace): string
    {
        return $this->take($workspace, 'gold.tickets', self::TICKET, static fn (SuiteWorkspace $workspace): int => self::highest(
            GoldTicket::query()->where('workspace_id', $workspace->id)->pluck('number')->all(),
            self::TICKET,
        ));
    }

    public function lot(SuiteWorkspace $workspace): string
    {
        return $this->take($workspace, 'gold.lots', self::LOT, static fn (SuiteWorkspace $workspace): int => self::highest(
            Lot::query()->where('workspace_id', $workspace->id)->pluck('number')->all(),
            self::LOT,
        ));
    }

    public function pawn(SuiteWorkspace $workspace): string
    {
        return $this->take($workspace, 'gold.pawns', self::PAWN, static fn (SuiteWorkspace $workspace): int => self::highest(
            Pawn::query()->where('workspace_id', $workspace->id)->pluck('number')->all(),
            self::PAWN,
        ));
    }

    /**
     * @param  callable(SuiteWorkspace): int  $seed
     */
    private function take(SuiteWorkspace $workspace, string $key, string $prefix, callable $seed): string
    {
        $next = $this->sequences->allocate($workspace, $key, fn (): int => $seed($workspace));

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    /**
     * @param  list<string>  $numbers
     */
    private static function highest(array $numbers, string $prefix): int
    {
        $highest = 0;

        foreach ($numbers as $number) {
            if (str_starts_with($number, $prefix)) {
                $highest = max($highest, (int) substr($number, strlen($prefix)));
            }
        }

        return $highest;
    }
}
