<?php

namespace App\Modules\Jobs\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JobTeamMember extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'team_id',
        'user_id',
        'role',
        'title',
        'skills',
        'availability',
        'hourly_rate',
        'payout_bps',
        'is_public',
        'completed_count',
        'status',
        'joined_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'skills' => 'array',
            'availability' => 'array',
            'hourly_rate' => 'integer',
            'payout_bps' => 'integer',
            'is_public' => 'boolean',
            'completed_count' => 'integer',
            'joined_at' => 'datetime',
        ];
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(JobTeam::class, 'team_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isOwner(): bool
    {
        return $this->role === JobTeam::ROLE_OWNER;
    }

    public function isActive(): bool
    {
        return $this->status === JobTeam::STATUS_ACTIVE;
    }
}
