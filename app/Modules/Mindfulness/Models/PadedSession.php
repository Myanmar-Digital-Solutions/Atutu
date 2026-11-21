<?php

namespace App\Modules\Mindfulness\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PadedSession extends Model
{
    public const BEADS_PER_ROUND = [7, 9, 21, 27, 54, 108];

    public const MAX_TARGET_ROUNDS = 108;

    protected $table = 'mindfulness_paded_sessions';

    protected $fillable = [
        'user_id',
        'client_uuid',
        'beads_per_round',
        'target_rounds',
        'completed_rounds',
        'bead_count',
        'duration_seconds',
        'is_completed',
        'note',
        'started_at',
        'ended_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'beads_per_round' => 'integer',
            'target_rounds' => 'integer',
            'completed_rounds' => 'integer',
            'bead_count' => 'integer',
            'duration_seconds' => 'integer',
            'is_completed' => 'boolean',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
