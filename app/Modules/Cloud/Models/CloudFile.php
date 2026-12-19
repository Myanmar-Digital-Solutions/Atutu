<?php

namespace App\Modules\Cloud\Models;

use App\Modules\Shared\Uploads\UploadRules;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One file a member keeps on the platform, and the row that owes rent for it.
 *
 * `bytes` is what the allowance is charged, and it is written from the filesystem
 * after the put succeeds rather than from what the client claimed: an upload that
 * said 1 MB and landed as 4 MB would otherwise spend someone's quota on a number
 * that was never real.
 *
 * `disk` and `path` are hidden. Every read goes back through the owner check, so a
 * URL that leaves the app cannot outlive the account it was minted for.
 *
 * A purged file keeps its row. The bytes are gone, the name and size are not, and a
 * member who comes back to find space missing is owed an explanation that says which
 * file and when rather than a silent shortening of the list.
 */
class CloudFile extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_TRASHED = 'trashed';

    /** Readable, not growable: held over an allowance that no longer covers it. */
    public const STATUS_LOCKED = 'locked';

    public const STATUS_PURGED = 'purged';

    /**
     * Everything the member can still get at. A locked file counts toward the
     * allowance it exceeded, because deleting it would be the way to escape the
     * debt without paying it.
     *
     * @var list<string>
     */
    public const COUNTED_STATUSES = [self::STATUS_ACTIVE, self::STATUS_TRASHED, self::STATUS_LOCKED];

    public const SOURCE_UPLOAD = 'upload';

    public const SOURCE_CHAT = 'chat';

    public const SOURCE_DOCSCAN = 'docscan';

    public const SOURCE_GRABIT = 'grabit';

    public const SOURCE_MOMENT = 'moment';

    public const SOURCE_VOICE = 'voice';

    public const SOURCE_SHOP = 'shop';

    /**
     * @var list<string>
     */
    public const SOURCES = [
        self::SOURCE_UPLOAD,
        self::SOURCE_CHAT,
        self::SOURCE_DOCSCAN,
        self::SOURCE_GRABIT,
        self::SOURCE_MOMENT,
        self::SOURCE_VOICE,
        self::SOURCE_SHOP,
    ];

    /**
     * @var list<string>
     */
    public const KINDS = ['image', 'video', 'audio', 'document'];

    protected $table = 'cloud_files';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'folder_id',
        'name',
        'disk',
        'path',
        'mime',
        'kind',
        'bytes',
        'sha256',
        'source',
        'source_type',
        'source_id',
        'status',
        'is_favorite',
        'trashed_at',
        'locked_at',
        'purged_at',
        'access_count',
        'last_access_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = ['path', 'disk'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'bytes' => 'integer',
            'is_favorite' => 'boolean',
            'access_count' => 'integer',
            'trashed_at' => 'datetime',
            'locked_at' => 'datetime',
            'purged_at' => 'datetime',
            'last_access_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(CloudFolder::class, 'folder_id');
    }

    public function scopeCounted(Builder $query): Builder
    {
        return $query->whereIn('status', self::COUNTED_STATUSES);
    }

    /**
     * Rows a member may see: everything except what the platform already took back.
     *
     * @param  list<string>|null  $statuses
     */
    public function scopeListed(Builder $query, ?array $statuses = null): Builder
    {
        return $query->whereIn('status', $statuses ?? self::COUNTED_STATUSES);
    }

    public function occupies(): int
    {
        return $this->status === self::STATUS_PURGED ? 0 : max(0, (int) $this->bytes);
    }

    public function isReadable(): bool
    {
        return $this->status !== self::STATUS_PURGED;
    }

    /**
     * The tab a file lands under. The bytes decide, not the extension the sender
     * typed, because the file was already validated against its sniffed type.
     */
    public static function kindFor(?string $mime): string
    {
        return UploadRules::familyFor($mime);
    }
}
