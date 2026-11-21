<?php

namespace App\Modules\Learning\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CourseEnrollment extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'course_id',
        'user_id',
        'payment_id',
        'price_paid',
        'currency',
        'last_lesson_id',
        'progress_percent',
        'enrolled_at',
        'completed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price_paid' => 'integer',
            'progress_percent' => 'integer',
            'enrolled_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lessonProgress(): HasMany
    {
        return $this->hasMany(CourseLessonProgress::class);
    }

    public function certificate(): HasOne
    {
        return $this->hasOne(CourseCertificate::class);
    }

    public function isComplete(): bool
    {
        return $this->completed_at !== null;
    }
}
