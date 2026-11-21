<?php

namespace App\Modules\Jobs\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class JobScreeningQuestion extends Model
{
    public const TYPE_TEXT = 'text';

    public const TYPE_CHOICE = 'choice';

    public const TYPE_YES_NO = 'yes_no';

    public const TYPES = [
        self::TYPE_TEXT,
        self::TYPE_CHOICE,
        self::TYPE_YES_NO,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'job_posting_id',
        'prompt',
        'type',
        'options',
        'required',
        'position',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'options' => 'array',
            'required' => 'boolean',
            'position' => 'integer',
        ];
    }

    public function posting(): BelongsTo
    {
        return $this->belongsTo(JobPosting::class, 'job_posting_id');
    }

    public function answers(): HasMany
    {
        return $this->hasMany(JobApplicationAnswer::class);
    }
}
