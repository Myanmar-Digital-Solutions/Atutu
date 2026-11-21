<?php

namespace App\Modules\Simulation\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * One synthetic person: the `User` account plus the interior life that drives it.
 *
 * The account is real — a wallet, a profile, a row members can open. What makes it
 * simulated is this record: the persona (who they are), their needs (what they
 * want right now) and their routine (when they want it). Nothing in the platform
 * reads these columns; only the simulation engine does.
 */
class SimCitizen extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_RETIRED = 'retired';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'status',
        'seed',
        'persona',
        'needs',
        'routine',
        'assets',
        'stats',
        'last_act_at',
    ];

    protected function casts(): array
    {
        return [
            'persona' => 'array',
            'needs' => 'array',
            'routine' => 'array',
            'assets' => 'array',
            'stats' => 'array',
            'last_act_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function actions(): HasMany
    {
        return $this->hasMany(SimAction::class, 'citizen_id')->latest('sim_at');
    }

    /**
     * The job this citizen currently holds, if a business citizen hired them.
     */
    public function employment(): HasOne
    {
        return $this->hasOne(SimEmployment::class, 'citizen_id')->where('status', SimEmployment::STATUS_ACTIVE);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function personaValue(string $key, mixed $default = null): mixed
    {
        return $this->persona[$key] ?? $default;
    }

    public function routineValue(string $key, mixed $default = null): mixed
    {
        return $this->routine[$key] ?? $default;
    }

    public function need(string $key): int
    {
        return (int) round((float) ($this->needs[$key] ?? 0));
    }

    public function asset(string $key, mixed $default = null): mixed
    {
        return $this->assets[$key] ?? $default;
    }

    public function putAsset(string $key, mixed $value): void
    {
        $assets = (array) ($this->assets ?? []);
        $assets[$key] = $value;
        $this->assets = $assets;
    }

    public function stat(string $key): int
    {
        return (int) ($this->stats[$key] ?? 0);
    }

    /**
     * Adds to a lifetime counter without re-reading the journal.
     */
    public function bumpStat(string $key, int $by = 1): void
    {
        $stats = (array) ($this->stats ?? []);
        $stats[$key] = (int) ($stats[$key] ?? 0) + $by;
        $this->stats = $stats;
    }

    public function hasActedOn(Carbon $clock): bool
    {
        return $this->last_act_at !== null && $this->last_act_at->toDateString() === $clock->toDateString();
    }

    /**
     * How often this citizen already chose each action on the given simulated day.
     *
     * Keyed by the world clock instead of the wall clock so a replayed Tuesday
     * counts like the original one, and so `sim:day` rolls the counters over at
     * simulated midnight exactly as a live stream of ticks would.
     *
     * @return array<string, int>
     */
    public function todayCounts(Carbon $clock): array
    {
        $today = (array) ($this->stats['today'] ?? []);

        if ((string) ($today['date'] ?? '') !== $clock->toDateString()) {
            return [];
        }

        return array_map('intval', (array) ($today['counts'] ?? []));
    }

    /**
     * @param  array<string, int>  $counts
     */
    public function putTodayCounts(Carbon $clock, array $counts): void
    {
        $stats = (array) ($this->stats ?? []);
        $stats['today'] = ['date' => $clock->toDateString(), 'counts' => (object) $counts];
        $this->stats = $stats;
    }

    /**
     * Citizens who have been idle longest get picked up first, so a capped tick
     * never leaves one person acting three times while another never wakes up.
     */
    public function scopeNeedy(Builder $query): void
    {
        $query->where('status', self::STATUS_ACTIVE)
            ->orderByRaw('case when last_act_at is null then 0 else 1 end')
            ->orderBy('last_act_at');
    }
}
