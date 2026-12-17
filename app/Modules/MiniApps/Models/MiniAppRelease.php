<?php

namespace App\Modules\MiniApps\Models;

use App\Modules\MiniApps\Support\Bundle\BundleTier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One immutable version of one mini app's downloadable bundle.
 *
 * A release is never edited into a different bundle: the signature covers the bytes, so
 * shipping a fix means a new row. That is also what makes a rollback cheap — the old
 * release is still published until someone retires it.
 */
class MiniAppRelease extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_RETIRED = 'retired';

    public const CHANNEL_STABLE = 'stable';

    public const CHANNEL_BETA = 'beta';

    public const CHANNEL_INTERNAL = 'internal';

    /**
     * @var list<string>
     */
    public const CHANNELS = [self::CHANNEL_STABLE, self::CHANNEL_BETA, self::CHANNEL_INTERNAL];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'slug',
        'version',
        'tier',
        'channel',
        'artifact_path',
        'artifact_bytes',
        'sha256',
        'signature',
        'signing_key_id',
        'manifest',
        'capabilities',
        'min_host_version',
        'rollout_percent',
        'constraints',
        'status',
        'notes',
        'published_at',
        'published_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'manifest' => 'array',
            'capabilities' => 'array',
            'constraints' => 'array',
            'artifact_bytes' => 'integer',
            'rollout_percent' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeDownloadable(Builder $query): Builder
    {
        return $query->published()
            ->whereIn('tier', BundleTier::REMOTE)
            ->whereNotNull('artifact_path')
            ->whereNotNull('sha256');
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    /**
     * The release a phone would install, minus anything it must not be told about yet.
     *
     * @return array<string, mixed>
     */
    public function toClientArray(): array
    {
        return [
            'slug' => $this->slug,
            'version' => $this->version,
            'tier' => $this->tier,
            'channel' => $this->channel,
            'bytes' => (int) $this->artifact_bytes,
            'sha256' => $this->sha256,
            'signature' => $this->signature,
            'key_id' => $this->signing_key_id,
            'min_host_version' => $this->min_host_version,
            'entry' => $this->manifest['entry'] ?? null,
            // The screens this release publishes. A phone opens a module by link
            // key, so it needs the key-to-page table to draw a tile and to ask the
            // spec endpoint for anything but the entry page.
            'links' => array_values(array_map(
                static fn (array $link): array => array_filter([
                    'key' => $link['key'] ?? null,
                    'screen' => $link['screen'] ?? null,
                    'spec' => $link['spec'] ?? null,
                    'label' => $link['label'] ?? null,
                    'params' => array_values((array) ($link['params'] ?? [])),
                ], static fn ($value): bool => $value !== null && $value !== []),
                array_values(array_filter((array) ($this->manifest['links'] ?? []), 'is_array')),
            )),
            'capabilities' => array_values((array) ($this->capabilities ?? [])),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
