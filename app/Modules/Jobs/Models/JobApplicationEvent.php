<?php

namespace App\Modules\Jobs\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JobApplicationEvent extends Model
{
    public const TYPE_SUBMITTED = 'submitted';

    public const TYPE_STATUS = 'status';

    public const TYPE_NOTE = 'note';

    public const TYPE_INTERVIEW = 'interview';

    public const TYPE_WITHDRAWN = 'withdrawn';

    public const TYPE_ANSWERED = 'answered';

    public const TYPE_MESSAGE = 'message';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'job_application_id',
        'actor_id',
        'type',
        'from_status',
        'to_status',
        'message',
    ];

    public function application(): BelongsTo
    {
        return $this->belongsTo(JobApplication::class, 'job_application_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
