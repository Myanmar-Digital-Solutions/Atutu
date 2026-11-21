<?php

namespace App\Modules\Shop\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductRoyaltySplit extends Model
{
    public const ROLE_AUTHOR = 'author';

    public const ROLE_CO_AUTHOR = 'co_author';

    public const ROLE_TRANSLATOR = 'translator';

    public const ROLE_EDITOR = 'editor';

    public const ROLE_ILLUSTRATOR = 'illustrator';

    public const ROLE_PUBLISHER = 'publisher';

    public const ROLE_OTHER = 'other';

    /**
     * @var list<string>
     */
    public const ROLES = [
        self::ROLE_AUTHOR,
        self::ROLE_CO_AUTHOR,
        self::ROLE_TRANSLATOR,
        self::ROLE_EDITOR,
        self::ROLE_ILLUSTRATOR,
        self::ROLE_PUBLISHER,
        self::ROLE_OTHER,
    ];

    /**
     * @var array<string, string>
     */
    public const ROLE_LABELS = [
        self::ROLE_AUTHOR => 'Author',
        self::ROLE_CO_AUTHOR => 'Co-author',
        self::ROLE_TRANSLATOR => 'Translator',
        self::ROLE_EDITOR => 'Editor',
        self::ROLE_ILLUSTRATOR => 'Illustrator',
        self::ROLE_PUBLISHER => 'Publisher',
        self::ROLE_OTHER => 'Creator',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'product_id',
        'role',
        'user_id',
        'publisher_id',
        'display_name',
        'share_bps',
        'position',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'publisher_id' => 'integer',
            'share_bps' => 'integer',
            'position' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(Publisher::class);
    }

    public function displayName(): string
    {
        $name = trim((string) $this->display_name);

        if ($name !== '') {
            return $name;
        }

        return $this->user?->name
            ?? $this->publisher?->name
            ?? (self::ROLE_LABELS[$this->role] ?? 'Creator');
    }

    public function roleLabel(): string
    {
        return self::ROLE_LABELS[$this->role] ?? 'Creator';
    }

    public function sharePercent(): float
    {
        return round($this->share_bps / 100, 2);
    }

    /**
     * The wallet owner who is paid for this credit. A publisher credit is paid
     * to the publisher's linked Atutu account.
     */
    public function recipientUserId(): ?int
    {
        return $this->user_id ?? $this->publisher?->user_id;
    }
}
