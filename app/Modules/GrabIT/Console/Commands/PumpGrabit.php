<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Console\Commands;

use App\Modules\GrabIT\Models\GrabitGrab;
use App\Modules\GrabIT\Services\GrabEngine;
use Illuminate\Console\Command;

/*
 * The only place bytes move.
 *
 * A member's request writes a queue row and returns; this command is what reads the
 * site. Each pass is bounded by `grabit.limits.pump_seconds` and `pump_bytes`, so one
 * run cannot outlive its cron tick, and a file that needs more comes back on the next
 * pass and resumes from the offset the last one heartbeated. That is also why the
 * schedule is tight: a download feels alive when progress moves every few seconds, not
 * whenever a queue worker happens to wake.
 */
class PumpGrabit extends Command
{
    protected $signature = 'grabit:pump
        {--limit= : How many downloads this pass may work on (default: 2).}
        {--grab= : Work on one queue row by id, whatever else is due.}
        {--seconds= : Seconds one download may pull in this pass.}
        {--bytes= : Bytes one download may write in this pass.}
        {--json : Print the pass result as JSON.}';

    protected $description = 'Pull the next bytes for the GrabIT downloads that are due';

    public function handle(GrabEngine $engine): int
    {
        if (! (bool) config('grabit.enabled', true)) {
            $this->components->warn('GrabIT is switched off.');

            return self::SUCCESS;
        }

        $grab = $this->option('grab');

        $result = $grab === null
            ? $engine->pumpDue(max(1, (int) ($this->option('limit') ?: 2)))
            : $this->one($engine->pump(
                $this->row((int) $grab),
                $this->budget('seconds'),
                $this->budget('bytes'),
            ));

        return $this->report($result);
    }

    /**
     * A single row reported in the same shape a whole pass is, so `--json` output
     * looks the same whether it was one download or two.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function one(array $row): array
    {
        return [
            'worked' => 1,
            'moved' => (int) ($row['moved'] ?? 0),
            'done' => ($row['status'] ?? '') === GrabitGrab::STATUS_DONE ? 1 : 0,
            'parked' => in_array($row['status'] ?? '', [GrabitGrab::STATUS_QUEUED, GrabitGrab::STATUS_WAITING], true) ? 1 : 0,
            'failed' => ($row['status'] ?? '') === GrabitGrab::STATUS_FAILED ? 1 : 0,
            'rows' => [$row],
        ];
    }

    private function row(int $id): GrabitGrab
    {
        $grab = GrabitGrab::query()->find($id);

        abort_if($grab === null, 404, 'No GrabIT queue row #'.$id.'.');

        return $grab;
    }

    private function budget(string $option): ?int
    {
        $value = $this->option($option);

        return $value === null || $value === '' ? null : max(1, (int) $value);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function report(array $result): int
    {
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $moved = (int) ($result['moved'] ?? 0);

        if ((int) ($result['worked'] ?? 0) === 0) {
            $this->components->info('Nothing is due.');

            return self::SUCCESS;
        }

        $this->components->info(sprintf(
            'Worked on %d download(s): %s moved, %d finished, %d waiting, %d failed.',
            (int) ($result['worked'] ?? 0),
            $moved >= 1048576 ? number_format($moved / 1048576, 1).' MB' : number_format($moved / 1024, 0).' KB',
            (int) ($result['done'] ?? 0),
            (int) ($result['parked'] ?? 0),
            (int) ($result['failed'] ?? 0),
        ));

        foreach ((array) ($result['rows'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }

            $this->line(sprintf(
                '  #%s %s — %s%s',
                $row['id'] ?? '?',
                $row['status'] ?? 'unknown',
                number_format((int) ($row['bytes_done'] ?? 0) / 1048576, 1).' MB on disk',
                ($row['claimed'] ?? true) ? '' : ' (already being worked on)',
            ));
        }

        return self::SUCCESS;
    }
}
