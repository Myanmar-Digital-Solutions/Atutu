<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Models;

use App\Modules\Harvest\Support\HarvestTargets;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;

/**
 * A piece of the internet that wants to become catalogue content.
 *
 * This row is the review. `payload` is exactly what an approval will write, so
 * what an admin reads is what a member will see; `raw` is the slice of the source
 * that produced it, kept because "where did this phone number come from" has to be
 * answerable a month later. Nothing in here is visible to a member until
 * `HarvestReviewer` runs a publisher against it.
 */
class HarvestItem extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUS_FAILED = 'failed';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_SKIPPED,
        self::STATUS_FAILED,
    ];

    public const ACTION_CREATE = 'create';

    public const ACTION_UPDATE = 'update';

    public const ACTIONS = [
        self::ACTION_CREATE,
        self::ACTION_UPDATE,
    ];

    protected $fillable = [
        'harvest_source_id',
        'target',
        'external_id',
        'fingerprint',
        'action',
        'existing_id',
        'title',
        'summary',
        'payload',
        'raw',
        'source_url',
        'license',
        'attribution',
        'confidence',
        'status',
        'message',
        'auditable_type',
        'auditable_id',
        'reviewed_by',
        'reviewed_at',
        'rejection_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'raw' => 'array',
            'confidence' => 'integer',
            'reviewed_at' => 'datetime',
            'existing_id' => 'integer',
            'auditable_id' => 'integer',
        ];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(HarvestSource::class, 'harvest_source_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * The catalogue row an approval wrote — a business, a fixture, a clip.
     */
    public function subject(): MorphTo
    {
        return $this->morphTo('subject', 'auditable_type', 'auditable_id');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    public function scopeForTarget(Builder $query, string $target): Builder
    {
        return $query->where('target', $target);
    }

    public function scopeWithStatus(Builder $query, string $status): Builder
    {
        return $query->where('status', $status);
    }

    /**
     * The oldest unreviewed rows first: a queue is only fair if it drains in order.
     */
    public function scopeQueue(Builder $query): Builder
    {
        return $query->pending()->oldest('id');
    }

    public function targetLabel(): string
    {
        return HarvestTargets::label((string) $this->target);
    }

    public function actionLabel(): string
    {
        return (string) $this->action === self::ACTION_UPDATE ? 'Change' : 'New';
    }

    public function statusLabel(): string
    {
        return (string) match ((string) $this->status) {
            self::STATUS_APPROVED => 'Approved',
            self::STATUS_REJECTED => 'Rejected',
            self::STATUS_SKIPPED => 'Skipped',
            self::STATUS_FAILED => 'Failed',
            default => 'Waiting',
        };
    }

    /**
     * Confidence classes keep a reviewer's eye on the weak rows: a source that
     * named a business but nothing else is worth reading before approving.
     */
    public function confidenceTone(): string
    {
        return match (true) {
            (int) $this->confidence >= 75 => 'green',
            (int) $this->confidence >= 50 => 'blue',
            (int) $this->confidence >= 30 => 'amber',
            default => 'red',
        };
    }

    public function isWeak(): bool
    {
        return (int) $this->confidence < (int) config(
            "harvest.targets.{$this->target}.min_confidence",
            40,
        );
    }

    /**
     * Fields the queue lists under the title, in the target's own order.
     *
     * @return array<string, string>
     */
    public function preview(): array
    {
        $payload = (array) $this->payload;
        $rows = [];

        foreach (HarvestTargets::get((string) $this->target)['preview'] as $field) {
            if (! array_key_exists($field, $payload)) {
                continue;
            }

            $rows[$field] = $this->describe($payload[$field]);
        }

        return $rows;
    }

    /**
     * Every payload field, rendered the way a reviewer needs to read it.
     *
     * @return array<string, string>
     */
    public function fieldList(): array
    {
        $rows = [];

        foreach ((array) $this->payload as $field => $value) {
            $rows[(string) $field] = $this->describe($value);
        }

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    public function provenance(): array
    {
        return array_filter([
            'source' => (string) $this->source?->name,
            'url' => (string) $this->source_url,
            'license' => (string) $this->license,
            'attribution' => (string) $this->attribution,
            'fetched' => $this->created_at?->format('M j, Y H:i'),
        ], static fn (string $value): bool => trim($value) !== '');
    }

    public function rawJson(): string
    {
        return (string) json_encode(
            $this->raw ?? [],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    public function payloadJson(): string
    {
        return (string) json_encode(
            (array) $this->payload,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    /**
     * A re-run found newer content for the same thing, so this proposal is dead.
     */
    public function supersede(string $message): void
    {
        $this->forceFill([
            'status' => self::STATUS_SKIPPED,
            'message' => $message,
        ])->save();
    }

    private function describe(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }

        if ($value === null) {
            return '—';
        }

        if (is_array($value)) {
            $flat = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return Str::limit((string) $flat, 160);
        }

        return Str::limit((string) $value, 160);
    }
}
