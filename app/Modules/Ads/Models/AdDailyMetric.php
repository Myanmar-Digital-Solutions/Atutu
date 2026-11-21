<?php

namespace App\Modules\Ads\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdDailyMetric extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'ad_campaign_id',
        'day',
        'impressions',
        'reach',
        'clicks',
        'spend',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'day' => 'date:Y-m-d',
            'impressions' => 'integer',
            'reach' => 'integer',
            'clicks' => 'integer',
            'spend' => 'integer',
        ];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(AdCampaign::class, 'ad_campaign_id');
    }
}
