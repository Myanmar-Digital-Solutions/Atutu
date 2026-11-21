<?php

namespace App\Modules\Moments\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MomentMedia extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'moment_id',
        'path',
        'mime',
        'type',
        'size',
        'width',
        'height',
        'position',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'position' => 'integer',
        ];
    }

    public function moment(): BelongsTo
    {
        return $this->belongsTo(Moment::class);
    }
}
