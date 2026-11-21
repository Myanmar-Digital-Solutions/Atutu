<?php

namespace App\Modules\Security\Console\Commands;

use App\Modules\Security\Support\BlindIndexGuard;
use App\Modules\Shared\Support\BlindIndex;
use App\Modules\Users\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Recomputes every user's blind indexes from the decrypted values under the
 * key that is configured right now.
 *
 * Use it only when the key is intentionally rotated. If APP_KEY itself is
 * lost, decryption fails and this command reports the affected users instead
 * of writing unusable indexes.
 */
class ReindexIdentity extends Command
{
    protected $signature = 'identity:reindex
        {--dry-run : Report the rows that would change without writing}
        {--chunk=500 : Rows per batch}';

    protected $description = 'Recompute stored PII blind indexes with the current key';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $chunk = max(50, (int) $this->option('chunk'));

        $scanned = 0;
        $changed = 0;
        $failed = 0;

        User::withTrashed()
            ->select([
                'id',
                'phone',
                'username',
                'email',
                'name',
                'phone_index',
                'username_index',
                'email_index',
                'name_index',
            ])
            ->orderBy('id')
            ->chunkById($chunk, function ($users) use (&$scanned, &$changed, &$failed, $dryRun): void {
                foreach ($users as $user) {
                    $scanned++;

                    try {
                        $fresh = [
                            'phone_index' => BlindIndex::phone($user->phone),
                            'username_index' => BlindIndex::username($user->username),
                            'email_index' => BlindIndex::email($user->email),
                            'name_index' => BlindIndex::name($user->name),
                        ];
                    } catch (\Throwable $exception) {
                        $failed++;
                        $this->warn("User {$user->id}: cannot decrypt ({$exception->getMessage()})");

                        continue;
                    }

                    $updates = [];

                    foreach ($fresh as $column => $value) {
                        if ((string) $user->getRawOriginal($column) !== (string) ($value ?? '')) {
                            $updates[$column] = $value;
                        }
                    }

                    if ($updates === []) {
                        continue;
                    }

                    $changed++;

                    if (! $dryRun) {
                        DB::table('users')->where('id', $user->id)->update($updates);
                    }
                }
            });

        $this->line("Scanned {$scanned} users, ".($dryRun ? 'would change' : 'changed')." {$changed}, failed {$failed}.");

        if ($dryRun) {
            return $failed === 0 ? self::SUCCESS : self::FAILURE;
        }

        $problem = BlindIndexGuard::problem();

        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }

        $this->info('Blind indexes now match the configured key.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
