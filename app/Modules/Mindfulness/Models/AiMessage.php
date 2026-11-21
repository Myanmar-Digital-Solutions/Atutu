<?php

namespace App\Modules\Mindfulness\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiMessage extends Model
{
    public const ROLE_USER = 'user';

    public const ROLE_ASSISTANT = 'assistant';

    public const ROLES = [self::ROLE_USER, self::ROLE_ASSISTANT];

    public const FEEDBACK_HELPFUL = 'helpful';

    public const FEEDBACK_NOT_HELPFUL = 'not_helpful';

    public const FEEDBACK = [self::FEEDBACK_HELPFUL, self::FEEDBACK_NOT_HELPFUL];

    protected $table = 'mindfulness_ai_messages';

    protected $fillable = [
        'conversation_id',
        'role',
        'content',
        'language',
        'citations',
        'is_saved',
        'feedback',
    ];

    protected function casts(): array
    {
        return [
            'citations' => 'array',
            'is_saved' => 'boolean',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'conversation_id');
    }

    public function scopeSaved(Builder $query): Builder
    {
        return $query->where('is_saved', true);
    }
}
