<?php

namespace App\Modules\Jobs\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JobCandidateEducation extends Model
{
    /**
     * "Education" is uncountable for the inflector, so the table name has to
     * be stated instead of derived.
     */
    protected $table = 'job_candidate_educations';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'job_candidate_profile_id',
        'school',
        'degree',
        'field',
        'start_year',
        'end_year',
        'description',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_year' => 'integer',
            'end_year' => 'integer',
        ];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(JobCandidateProfile::class, 'job_candidate_profile_id');
    }
}
