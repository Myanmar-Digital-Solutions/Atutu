<?php

namespace App\Modules\Meetup\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class MeetupEventResponse extends Model
{
    public const STATUS_GOING = 'going';

    public const STATUS_WAITLIST = 'waitlist';

    public const STATUS_INTERESTED = 'interested';

    public const STATUS_DECLINED = 'declined';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_GOING,
        self::STATUS_WAITLIST,
        self::STATUS_INTERESTED,
        self::STATUS_DECLINED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'event_id',
        'user_id',
        'status',
        'is_saved',
        'guests',
        'note',
        'responded_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_saved' => 'boolean',
            'responded_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(MeetupEvent::class, 'event_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Only `going` fills a seat, and it carries the guest count the member asked for.
     */
    public function occupiesSeat(): bool
    {
        return $this->status === self::STATUS_GOING;
    }

    public function seatCount(): int
    {
        return $this->occupiesSeat() ? 1 + max(0, (int) $this->guests) : 0;
    }

    public function mark(string $status): self
    {
        $this->status = $status;
        $this->responded_at = Carbon::now();

        return $this;
    }
}
