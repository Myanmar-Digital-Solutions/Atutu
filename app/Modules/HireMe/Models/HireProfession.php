<?php

namespace App\Modules\HireMe\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HireProfession extends Model
{
    public const GROUPS = [
        'education' => 'Education',
        'health' => 'Health',
        'legal' => 'Legal',
        'engineering' => 'Engineering',
        'trades' => 'Trades & repairs',
        'technology' => 'Technology',
        'creative' => 'Creative',
        'hospitality' => 'Hospitality',
        'language' => 'Language',
        'finance' => 'Finance',
        'transport' => 'Transport',
        'home_services' => 'Home services',
        'work' => 'Work & earning',
        'other' => 'Other',
    ];

    /**
     * Icon keys are resolved to Material icons by the mobile app.
     *
     * @var array<string, string>
     */
    public const ICONS = [
        'school' => 'Education',
        'engineering' => 'Engineering',
        'palette' => 'Art',
        'medical_services' => 'Medical',
        'gavel' => 'Legal',
        'health_and_safety' => 'Health',
        'electrical_services' => 'Electrical',
        'plumbing' => 'Plumbing',
        'car_repair' => 'Mechanic',
        'code' => 'Software',
        'brush' => 'Design',
        'photo_camera' => 'Photography',
        'restaurant' => 'Culinary',
        'translate' => 'Translation',
        'calculate' => 'Finance',
        'directions_car' => 'Driving',
        'cleaning_services' => 'Cleaning',
        'work' => 'Earning',
        'handyman' => 'General',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name_en',
        'name_mm',
        'icon',
        'group',
        'description',
        'requires_license',
        'commission_bps',
        'sort_order',
        'is_active',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'requires_license' => 'boolean',
            'commission_bps' => 'integer',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function profiles(): HasMany
    {
        return $this->hasMany(HireProfile::class, 'profession', 'code');
    }

    public function serviceRequests(): HasMany
    {
        return $this->hasMany(HireServiceRequest::class, 'profession', 'code');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name_en');
    }

    public function label(string $locale = 'en'): string
    {
        if ($locale === 'my' && filled($this->name_mm)) {
            return (string) $this->name_mm;
        }

        return (string) $this->name_en;
    }

    public function commissionPercent(): ?float
    {
        return $this->commission_bps === null ? null : round($this->commission_bps / 100, 2);
    }

    /**
     * @return list<string>
     */
    public static function codes(bool $activeOnly = false): array
    {
        return static::query()
            ->when($activeOnly, fn (Builder $query) => $query->active())
            ->ordered()
            ->pluck('code')
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function options(bool $activeOnly = true): array
    {
        return static::query()
            ->when($activeOnly, fn (Builder $query) => $query->active())
            ->ordered()
            ->get()
            ->map(fn (HireProfession $profession) => [
                'value' => $profession->code,
                'label' => $profession->name_en,
                'label_mm' => $profession->name_mm,
                'icon' => $profession->icon,
                'group' => $profession->group,
                'requires_license' => (bool) $profession->requires_license,
                'commission_bps' => $profession->commission_bps,
                'commission_percent' => $profession->commissionPercent(),
            ])
            ->all();
    }
}
