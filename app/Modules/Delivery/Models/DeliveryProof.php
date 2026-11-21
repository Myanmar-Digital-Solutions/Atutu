<?php

namespace App\Modules\Delivery\Models;

use App\Modules\Delivery\Support\DeliveryProofStorage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryProof extends Model
{
    /**
     * @var list<string>
     */
    public const KIND_PHOTO = 'photo';

    public const KIND_SIGNATURE = 'signature';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'delivery_id',
        'kind',
        'path',
        'mime',
        'size',
        'width',
        'height',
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
        ];
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    public function url(): ?string
    {
        return app(DeliveryProofStorage::class)->url($this);
    }
}
