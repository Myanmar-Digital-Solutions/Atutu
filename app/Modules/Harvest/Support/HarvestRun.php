<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Support;

use App\Modules\Harvest\Models\HarvestSource;

/**
 * What one source run did.
 *
 * The queue is where the interesting failures are: a feed that returned four
 * hundred rows and made nobody propose anything is a feed whose shape changed, and
 * that is visible here as `fetched` against `queued` rather than in a log file the
 * operator has to go looking for.
 */
final class HarvestRun
{
    /**
     * @param  array<string, int>  $counts
     */
    public function __construct(
        public readonly HarvestSource $source,
        public readonly string $status,
        public readonly array $counts = [],
        public readonly ?string $error = null,
        public readonly ?string $origin = null,
        public readonly bool $dryRun = false,
    ) {}

    public static function failed(HarvestSource $source, string $error, ?string $origin = null): self
    {
        return new self($source, HarvestSource::RUN_FAILED, [], $error, $origin);
    }

    /**
     * @param  array<string, int>  $counts
     */
    public static function completed(HarvestSource $source, array $counts, string $origin, bool $dryRun = false): self
    {
        $fetched = (int) ($counts['fetched'] ?? 0);
        $seen = (int) ($counts['queued'] ?? 0) + (int) ($counts['published'] ?? 0)
            + (int) ($counts['unchanged'] ?? 0) + (int) ($counts['ignored'] ?? 0)
            + (int) ($counts['failed'] ?? 0);

        $status = match (true) {
            $fetched === 0 => HarvestSource::RUN_FAILED,
            $seen === 0 => HarvestSource::RUN_PARTIAL,
            (int) ($counts['failed'] ?? 0) > 0 || $seen < $fetched => HarvestSource::RUN_PARTIAL,
            default => HarvestSource::RUN_OK,
        };

        return new self(
            $source,
            $status,
            $counts,
            $fetched === 0 ? 'The source returned nothing usable.' : null,
            $origin,
            $dryRun,
        );
    }

    public function succeeded(): bool
    {
        return $this->status !== HarvestSource::RUN_FAILED;
    }

    public function total(string $key): int
    {
        return (int) ($this->counts[$key] ?? 0);
    }

    /**
     * One line for a command or a source list: enough to decide whether to open
     * the queue, not enough to need a second screen.
     */
    public function describe(): string
    {
        if ($this->error !== null) {
            return $this->source->name.': '.$this->error;
        }

        $bits = [];

        foreach (['fetched' => 'read', 'queued' => 'queued', 'published' => 'auto-published',
            'unchanged' => 'unchanged', 'ignored' => 'kept as published', 'unreadable' => 'not usable',
            'failed' => 'failed'] as $key => $label) {
            $count = $this->total($key);

            if ($count > 0) {
                $bits[] = $count.' '.$label;
            }
        }

        return $this->source->name.': '.($bits === [] ? 'nothing to report' : implode(', ', $bits));
    }
}
