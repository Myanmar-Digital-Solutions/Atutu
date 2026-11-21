<?php

namespace App\Modules\Shared\Uploads\Models;

use Illuminate\Database\Eloquent\Model;

class MediaScan extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_CLEAN = 'clean';

    public const STATUS_INFECTED = 'infected';

    public const STATUS_ERROR = 'error';

    public const STATUS_SKIPPED = 'skipped';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'disk',
        'path',
        'status',
        'signature',
        'scanner',
        'size',
        'scanned_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'scanned_at' => 'datetime',
        ];
    }

    public function isInfected(): bool
    {
        return $this->status === self::STATUS_INFECTED;
    }
}
