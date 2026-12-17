<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A customer's read-only window onto their own account.
 *
 * The link is minted once and shown once. What reaches the database is a digest,
 * so the row can be dumped, backed up and read by an auditor without producing a
 * single usable credential — which is the whole reason it is a link and not a
 * login.
 */
class PortalLink extends Model
{
    public const SCOPE_DOCUMENTS = 'documents';

    public const SCOPE_STATEMENT = 'statement';

    public const SCOPES = [self::SCOPE_DOCUMENTS, self::SCOPE_STATEMENT];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'accounting_portal_links';

    protected $fillable = [
        'workspace_id',
        'party_id',
        'label',
        'token_hash',
        'scopes',
        'expires_at',
        'revoked_at',
        'last_seen_at',
        'seen_count',
        'created_by',
        'revoked_by',
    ];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'seen_count' => 'integer',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'party_id');
    }

    /**
     * @return array{link: string, hash: string}
     */
    public static function mint(): array
    {
        $token = (string) Str::random(40);

        return ['link' => $token, 'hash' => hash('sha256', $token)];
    }

    public static function hashOf(string $token): string
    {
        return hash('sha256', $token);
    }

    public function isLive(): bool
    {
        return $this->revoked_at === null
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function sees(string $scope): bool
    {
        return in_array($scope, (array) ($this->scopes ?? [self::SCOPE_DOCUMENTS]), true);
    }
}
