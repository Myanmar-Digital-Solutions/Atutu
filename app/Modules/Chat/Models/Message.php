<?php

namespace App\Modules\Chat\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

class Message extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'conversation_id',
        'user_id',
        'reply_to_id',
        'body',
        'type',
        'client_id',
        'edited_at',
        'attachment_path',
        'attachment_name',
        'attachment_mime',
        'attachment_size',
        'attachment_duration',
        'attachment_width',
        'attachment_height',
        'reference_type',
        'reference_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'edited_at' => 'datetime',
            'attachment_size' => 'integer',
            'attachment_duration' => 'integer',
            'attachment_width' => 'integer',
            'attachment_height' => 'integer',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reply_to_id')->withTrashed();
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(MessageReaction::class);
    }

    public function reference(): MorphTo
    {
        return $this->morphTo();
    }

    public function isSystem(): bool
    {
        return $this->type === 'system';
    }

    public function hasAttachment(): bool
    {
        return $this->attachment_path !== null;
    }

    public function attachmentUrl(): ?string
    {
        if ($this->attachment_path === null) {
            return null;
        }

        $storage = Storage::disk((string) config('atutu.conversations.media_disk', 'local'));

        if (! $storage->exists($this->attachment_path)) {
            return null;
        }

        try {
            $ttl = max(60, (int) config('atutu.conversations.media_url_ttl', 21600));

            return $storage->temporaryUrl($this->attachment_path, now()->addSeconds($ttl));
        } catch (\Throwable) {
            return null;
        }
    }
}
