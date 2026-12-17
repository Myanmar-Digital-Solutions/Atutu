<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * What an approval actually wrote.
 *
 * The subject is what the queue links to afterwards, and the note is the sentence
 * an operator wanted on the audit trail — "fare unchanged, hours corrected" is
 * worth more than a bare "approved" six months later.
 */
final class PublishResult
{
    public function __construct(
        public readonly Model $subject,
        public readonly string $action,
        public readonly ?string $note = null,
    ) {}

    public static function created(Model $subject, ?string $note = null): self
    {
        return new self($subject, 'create', $note);
    }

    public static function updated(Model $subject, ?string $note = null): self
    {
        return new self($subject, 'update', $note);
    }

    /**
     * The admin approved the proposal and the catalogue declined it: the word is
     * already curated, the commodity has no category. Recorded, not written.
     */
    public static function skipped(Model $subject, ?string $note = null): self
    {
        return new self($subject, 'skip', $note);
    }

    public function wasCreated(): bool
    {
        return $this->action === 'create';
    }

    public function wasSkipped(): bool
    {
        return $this->action === 'skip';
    }

    public function describe(): string
    {
        return $this->note !== null && trim($this->note) !== ''
            ? $this->note
            : match ($this->action) {
                'update' => 'Updated an existing record.',
                'skip' => 'Nothing was written to the catalogue.',
                default => 'Published as a new record.',
            };
    }
}
