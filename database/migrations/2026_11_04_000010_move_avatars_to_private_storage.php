<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $disk = (string) config('atutu.avatars.disk', 'local');

        $this->moveTable('users', 'avatar_url', $disk);
        $this->moveTable('conversations', 'avatar_url', $disk);
    }

    public function down(): void
    {
        // Files intentionally stay off the public disk; restoring public URLs
        // would undo the privacy fix.
    }

    private function moveTable(string $table, string $column, string $disk): void
    {
        $public = Storage::disk('public');
        $private = Storage::disk($disk);

        DB::table($table)
            ->select(['id', $column])
            ->whereNotNull($column)
            ->where($column, 'like', '%/storage/%')
            ->chunkById(100, function ($rows) use ($table, $column, $public, $private): void {
                foreach ($rows as $row) {
                    $stored = (string) $row->{$column};
                    $path = Str::after($stored, '/storage/');

                    if ($path === '' || ! $public->exists($path)) {
                        continue;
                    }

                    try {
                        if (! $private->exists($path)) {
                            $stream = $public->readStream($path);

                            if ($stream === null) {
                                continue;
                            }

                            $private->writeStream($path, $stream);
                        }

                        $public->delete($path);

                        DB::table($table)
                            ->where('id', $row->id)
                            ->update([$column => $path]);
                    } catch (\Throwable) {
                        // Keep the row pointing at the public file when it
                        // cannot be copied, so no avatar is lost.
                    }
                }
            });
    }
};
