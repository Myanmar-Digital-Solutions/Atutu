<?php

namespace App\Modules\Organization\Models;

use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TeamMember extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'organization_team_members';

    protected $fillable = [
        'team_id',
        'member_id',
        'role',
        'joined_at',
    ];

    protected function casts(): array
    {
        return [
            'joined_at' => 'datetime',
        ];
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'team_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'member_id');
    }
}
