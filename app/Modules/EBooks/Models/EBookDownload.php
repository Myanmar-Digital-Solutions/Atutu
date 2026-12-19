<?php

namespace App\Modules\EBooks\Models;

use App\Modules\Shop\Models\Product;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A record that a member took a title onto their phone for the bus. The file lives on the
 * device; this row exists so a quota can be answered from the server instead of trusting a
 * client that gains nothing by lying but loses nothing either, and so "which of my saved
 * audio books is using my ten slots" has an answer after a reinstall.
 */
class EBookDownload extends Model
{
    protected $table = 'ebook_downloads';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'product_id',
        'file_id',
        'kind',
        'device_label',
        'bytes',
        'downloaded_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'bytes' => 'integer',
            'downloaded_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(EBookFile::class, 'file_id');
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return [
            'id' => (int) $this->id,
            'product_id' => (int) $this->product_id,
            'file_id' => $this->file_id === null ? null : (int) $this->file_id,
            'kind' => $this->kind,
            'device_label' => $this->device_label,
            'bytes' => $this->bytes === null ? null : (int) $this->bytes,
            'downloaded_at' => optional($this->downloaded_at)->toIso8601String(),
        ];
    }
}
