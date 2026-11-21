<?php

namespace App\Modules\Jobs\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JobCandidateExperience extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'job_candidate_profile_id',
        'title',
        'company',
        'job_company_id',
        'location',
        'starts_at',
        'ends_at',
        'is_current',
        'description',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'date:Y-m-d',
            'ends_at' => 'date:Y-m-d',
            'is_current' => 'boolean',
        ];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(JobCandidateProfile::class, 'job_candidate_profile_id');
    }

    public function companyProfile(): BelongsTo
    {
        return $this->belongsTo(JobCompany::class, 'job_company_id');
    }
}
