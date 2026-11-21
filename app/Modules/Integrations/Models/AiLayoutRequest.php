<?php

namespace App\Modules\Integrations\Models;

use Illuminate\Database\Eloquent\Model;

class AiLayoutRequest extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_GENERATED = 'generated';

    public const STATUS_FALLBACK = 'fallback';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_GENERATED, self::STATUS_FALLBACK];

    public const SOURCE_AUTO = 'auto';

    public const SOURCE_MANUAL = 'manual';

    protected $table = 'ai_layout_requests';

    protected $fillable = [
        'target',
        'subject_id',
        'status',
        'source',
    ];

    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
            'attempts' => 'integer',
            'layout' => 'array',
            'applied_at' => 'datetime',
            'generated_at' => 'datetime',
        ];
    }

    public function isFinished(): bool
    {
        return $this->status !== self::STATUS_PENDING;
    }
}
