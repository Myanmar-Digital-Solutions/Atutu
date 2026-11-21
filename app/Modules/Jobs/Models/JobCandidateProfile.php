<?php

namespace App\Modules\Jobs\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class JobCandidateProfile extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'headline',
        'location',
        'about',
        'skills',
        'links',
        'resume_path',
        'resume_name',
        'resume_uploaded_at',
        'open_to_work',
        'open_to_categories',
        'open_to_types',
        'open_to_workplaces',
        'salary_expectation_min',
        'salary_expectation_max',
        'currency',
        'is_discoverable',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'skills' => 'array',
            'links' => 'array',
            'resume_uploaded_at' => 'datetime',
            'open_to_work' => 'boolean',
            'open_to_categories' => 'array',
            'open_to_types' => 'array',
            'open_to_workplaces' => 'array',
            'salary_expectation_min' => 'integer',
            'salary_expectation_max' => 'integer',
            'is_discoverable' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function experiences(): HasMany
    {
        return $this->hasMany(JobCandidateExperience::class)
            ->orderByDesc('is_current')
            ->orderByDesc('starts_at')
            ->orderByDesc('id');
    }

    public function educations(): HasMany
    {
        return $this->hasMany(JobCandidateEducation::class)
            ->orderByDesc('end_year')
            ->orderByDesc('start_year')
            ->orderByDesc('id');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(JobApplication::class, 'user_id', 'user_id');
    }

    /**
     * Members a recruiter may surface in talent search: they opted into
     * "open to work" and left their profile discoverable.
     */
    public function scopeDiscoverable(Builder $query): Builder
    {
        return $query->where('open_to_work', true)
            ->where('is_discoverable', true);
    }

    public function hasResume(): bool
    {
        return $this->resume_path !== null && trim((string) $this->resume_path) !== '';
    }
}
