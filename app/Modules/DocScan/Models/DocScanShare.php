<?php

namespace App\Modules\DocScan\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Hash;

/**
 * A link handed to somebody without an Atutu account.
 *
 * Three independent ways a link stops working — a revoked flag, a date, and a use
 * count — because the reason a member shares a contract is usually specific: this
 * counterparty, this deal, this week. `token` is unguessable and the row id is never
 * in the URL, so a share can be deleted and recreated without a gap in what was sent.
 *
 * A password is stored as a hash and never as the phrase, and the check is deliberately
 * not counted as a page view: a guesser should not learn anything from the response.
 */
class DocScanShare extends Model
{

    protected $table = 'docscan_shares';
    public const MODE_VIEW = 'view';

    public const MODE_DOWNLOAD = 'download';

    /** @var list<string> */
    public const MODES = [self::MODE_VIEW, self::MODE_DOWNLOAD];

    /** @var list<string> */
    protected $fillable = [
        'document_id',
        'created_by',
        'token',
        'mode',
        'password_hash',
        'allow_download',
        'allow_comment',
        'expires_at',
        'max_uses',
        'note',
    ];

    /** @var list<string> */
    protected $hidden = ['password_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'allow_download' => 'boolean',
            'allow_comment' => 'boolean',
            'uses' => 'integer',
            'max_uses' => 'integer',
            'expires_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(DocScanDocument::class, 'document_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeUsable(Builder $query): Builder
    {
        return $query
            ->whereNull('revoked_at')
            ->where(fn (Builder $inner) => $inner
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>', now()));
    }

    public function requiresPassword(): bool
    {
        return filled($this->password_hash);
    }

    public function checkPassword(?string $plain): bool
    {
        if (! $this->requiresPassword()) {
            return true;
        }

        return filled($plain) && Hash::check($plain, (string) $this->password_hash);
    }

    /**
     * Whether this link may still serve content, ignoring the password.
     */
    public function isOpen(): bool
    {
        if ($this->revoked_at !== null) {
            return false;
        }

        if ($this->expires_at !== null && $this->expires_at->isPast()) {
            return false;
        }

        return $this->max_uses === null || $this->uses < $this->max_uses;
    }

    /**
     * Why a closed link is closed, phrased for the person holding the link rather
     * than for the member who made it — they already know.
     */
    public function closedReason(): string
    {
        if ($this->revoked_at !== null) {
            return 'This link was withdrawn by whoever shared it.';
        }

        if ($this->expires_at !== null && $this->expires_at->isPast()) {
            return 'This link has expired.';
        }

        return 'This link has reached its limit.';
    }

    /**
     * @return array<string, mixed>
     */
    public function publicArray(): array
    {
        return [
            'mode' => $this->mode,
            'allow_download' => (bool) $this->allow_download,
            'allow_comment' => (bool) $this->allow_comment,
            'locked' => $this->requiresPassword(),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'max_uses' => $this->max_uses,
            'uses' => (int) $this->uses,
            'note' => $this->note,
        ];
    }
}
