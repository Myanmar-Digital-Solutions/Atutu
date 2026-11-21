<?php

namespace App\Modules\Chat\Models;

use App\Modules\Calls\Models\Call;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Conversation extends Model
{
    use HasFactory;

    public const ROLE_OWNER = 'owner';

    public const ROLE_ADMIN = 'admin';

    public const ROLE_MEMBER = 'member';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'type',
        'title',
        'description',
        'avatar_url',
        'direct_key',
        'created_by',
        'last_message_id',
        'last_message_at',
        'pinned_message_id',
        'pinned_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_message_at' => 'datetime',
            'pinned_at' => 'datetime',
        ];
    }

    public static function directKeyFor(int $firstUserId, int $secondUserId): string
    {
        return min($firstUserId, $secondUserId).':'.max($firstUserId, $secondUserId);
    }

    public function isGroup(): bool
    {
        return $this->type === 'group';
    }

    public function participantRole(int $userId): ?string
    {
        $participant = $this->participants()
            ->whereKey($userId)
            ->first();

        return $participant?->pivot?->role;
    }

    public function participants(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->withPivot([
                'role',
                'last_read_message_id',
                'last_delivered_message_id',
                'muted_until',
                'archived_at',
                'pinned_at',
                'draft',
                'draft_updated_at',
            ])
            ->withTimestamps();
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function calls(): HasMany
    {
        return $this->hasMany(Call::class);
    }

    public function lastMessage(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'last_message_id');
    }

    public function pinnedMessage(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'pinned_message_id');
    }
}
