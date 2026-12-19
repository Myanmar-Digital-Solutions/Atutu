<?php

namespace App\Modules\Calls\Models;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CallRecording extends Model
{
    public const STATUS_RECORDING = 'recording';

    public const STATUS_PENDING = 'pending';

    public const STATUS_READY = 'ready';

    public const STATUS_UNAVAILABLE = 'unavailable';

    public const STATUS_EXPIRED = 'expired';

    public const STOPPED_BY_RECORDER = 'recorder';

    public const STOPPED_BY_PARTICIPANT = 'participant';

    public const STOPPED_CALL_ENDED = 'call_ended';

    public const STOPPED_NEVER_UPLOADED = 'never_uploaded';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'call_id',
        'conversation_id',
        'recorder_id',
        'status',
        'media',
        'started_at',
        'stopped_at',
        'available_at',
        'expires_at',
        'disk',
        'path',
        'mime',
        'size_bytes',
        'duration_seconds',
        'stop_reason',
        'stopped_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'stopped_at' => 'datetime',
            'available_at' => 'datetime',
            'expires_at' => 'datetime',
            'size_bytes' => 'integer',
            'duration_seconds' => 'integer',
        ];
    }

    public function call(): BelongsTo
    {
        return $this->belongsTo(Call::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorder_id');
    }

    public function stopper(): BelongsTo
    {
        return $this->belongsTo(User::class, 'stopped_by');
    }

    public function isRecording(): bool
    {
        return $this->status === self::STATUS_RECORDING;
    }

    public function isReady(): bool
    {
        return $this->status === self::STATUS_READY;
    }

    public function isDownloadable(): bool
    {
        return $this->isReady() && $this->path !== null && $this->disk !== null;
    }

    public function hasExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * Whether the row still owes an upload. A recording that was stopped but never
     * delivered is not a lost file — nothing was ever promised to the server, since
     * capture happens on the recorder's device and the call can die before the
     * upload does. The grace window only decides when to stop waiting.
     */
    public function isAwaitingUpload(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }
}
