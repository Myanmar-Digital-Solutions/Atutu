<?php

namespace App\Modules\Notifications\Console\Commands;

use App\Modules\Notifications\Models\UserNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneDanglingNotifications extends Command
{
    /**
     * Deleting a conversation for its last member hard-deletes its messages and calls,
     * but the inbox rows written for them are never touched, so they stay behind as taps
     * that open a screen with nothing in it.
     *
     * @var array<string, string> payload key => table that owns the id
     */
    private const REFERENCES = [
        'message_id' => 'messages',
        'call_id' => 'calls',
        'conversation_id' => 'conversations',
    ];

    protected $signature = 'notifications:prune-dangling
        {--dry-run : Report the rows that would be deleted and keep them}';

    protected $description = 'Delete notifications whose message, call or conversation no longer exists';

    public function handle(): int
    {
        /** @var array<int, string> $dead notification id => the key that could not be resolved */
        /** @var array<int, true> $dead notification ids to delete, whatever killed them */
        $dead = [];
        /** @var array<string, int> $byKey how many rows lost each kind of reference */
        $byKey = [];

        foreach (self::REFERENCES as $key => $table) {
            UserNotification::query()
                ->whereNotNull("data->{$key}")
                ->select(['id', "data->{$key} as referenced_id"])
                ->chunkById(500, function (iterable $rows) use ($key, $table, &$dead, &$byKey): void {
                    $referenced = collect($rows)
                        ->map(fn (object $row): int => (int) $row->referenced_id)
                        ->filter()
                        ->unique();

                    if ($referenced->isEmpty()) {
                        return;
                    }

                    // The table itself, not the model: a message deleted for one side is
                    // still a row the notification may legitimately point at.
                    $alive = DB::table($table)->whereIn('id', $referenced)->pluck('id')
                        ->map(fn ($id): int => (int) $id)
                        ->all();

                    foreach ($rows as $row) {
                        if (! in_array((int) $row->referenced_id, $alive, true)) {
                            $dead[$row->id] = true;
                            $byKey[$key] = ($byKey[$key] ?? 0) + 1;
                        }
                    }
                });
        }

        if ($this->option('dry-run')) {
            $this->info('Dangling notifications: '.count($dead).'.');

            foreach ($byKey as $key => $count) {
                $this->line("  {$key}: {$count}");
            }

            return self::SUCCESS;
        }

        $deleted = 0;

        foreach (array_chunk(array_keys($dead), 500) as $ids) {
            $deleted += UserNotification::query()->whereIn('id', $ids)->delete();
        }

        $this->info("Pruned {$deleted} notifications whose message, call or conversation is gone.");

        foreach ($byKey as $key => $count) {
            $this->line("  {$key}: {$count}");
        }

        return self::SUCCESS;
    }
}
