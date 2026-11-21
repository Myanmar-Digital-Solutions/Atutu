<?php

namespace App\Modules\Jobs\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\Rule;

class JobSavedSearch extends Model
{
    /**
     * Filter keys that define a search. Anything else is display-only so two
     * identical searches cannot be created by changing the sort order.
     *
     * @var list<string>
     */
    public const SIGNATURE_KEYS = [
        'q',
        'skill',
        'category',
        'type',
        'location',
        'remote',
        'workplace',
        'seniority',
        'company_id',
        'posted',
        'salary_min',
        'easy_apply',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'label',
        'signature',
        'filters',
        'notify',
        'last_seen_at',
        'last_notified_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'filters' => 'array',
            'notify' => 'boolean',
            'last_seen_at' => 'datetime',
            'last_notified_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeNotifying(Builder $query): Builder
    {
        return $query->where('notify', true);
    }

    /**
     * Validation rules for the LinkedIn search facets. Shared by the jobs
     * search endpoint and saved searches so both accept the same filters.
     *
     * @return array<string, list<string>>
     */
    public static function filterRules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'skill' => ['nullable', 'string', 'max:40'],
            'category' => ['nullable', Rule::in(JobPosting::CATEGORIES)],
            'type' => ['nullable', Rule::in(JobPosting::EMPLOYMENT_TYPES)],
            'location' => ['nullable', 'string', 'max:120'],
            'remote' => ['nullable', 'boolean'],
            'workplace' => ['nullable', Rule::in(JobPosting::WORKPLACE_TYPES)],
            'seniority' => ['nullable', Rule::in(JobPosting::SENIORITY_LEVELS)],
            'company_id' => ['nullable', 'integer', 'min:1'],
            'posted' => ['nullable', Rule::in(JobPosting::POSTED_WINDOWS)],
            'salary_min' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'easy_apply' => ['nullable', 'boolean'],
            'featured' => ['nullable', 'boolean'],
            'following' => ['nullable', 'boolean'],
            'exclude_applied' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public static function onlyFilters(array $filters): array
    {
        return array_intersect_key($filters, array_flip(self::SIGNATURE_KEYS));
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public static function signatureFor(array $filters): string
    {
        $relevant = [];

        foreach (self::SIGNATURE_KEYS as $key) {
            $value = $filters[$key] ?? null;

            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            $relevant[$key] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
        }

        ksort($relevant);

        return hash('sha256', json_encode($relevant, JSON_UNESCAPED_UNICODE) ?: '');
    }
}
