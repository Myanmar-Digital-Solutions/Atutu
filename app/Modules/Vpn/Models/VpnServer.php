<?php

declare(strict_types=1);

namespace App\Modules\Vpn\Models;

use App\Modules\Shared\Support\EncryptedValue;
use App\Modules\Users\Models\User;
use App\Modules\Vpn\Support\ShadowsocksLink;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A server the member exported from their own Shadowsocks installation.
 *
 * `link_cipher` is the only place the password exists, and it is read through `link()` on
 * the two paths that legitimately need it — handing the profile to a tunnel, and putting a
 * shareable link back in front of the owner. Everything a list, a search or a diagnostic
 * needs was parsed out into plain columns at save time, so the ordinary read path never
 * decrypts anything.
 */
class VpnServer extends Model
{
    public const MODE_VPN = 'vpn';

    public const MODE_PROXY = 'proxy';

    public const MODES = [self::MODE_VPN, self::MODE_PROXY];

    protected $table = 'vpn_servers';

    protected $fillable = [
        'user_id',
        'remark',
        'host',
        'port',
        'cipher',
        'transport',
        'is_ipv6',
        'password_length',
        'link_cipher',
        'mode',
        'bypass_local_networks',
        'dns_through_tunnel',
        'blocked_apps',
        'bypass_subnets',
        'is_default',
        'sort_order',
    ];

    protected $hidden = ['link_cipher'];

    protected function casts(): array
    {
        return [
            'port' => 'integer',
            'is_ipv6' => 'boolean',
            'password_length' => 'integer',
            'bypass_local_networks' => 'boolean',
            'dns_through_tunnel' => 'boolean',
            'is_default' => 'boolean',
            'sort_order' => 'integer',
            'connect_count' => 'integer',
            'blocked_apps' => 'array',
            'bypass_subnets' => 'array',
            'last_connected_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Scoped to one member, in the order they arranged it.
     */
    public function scopeFor(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->id);
    }

    /**
     * The member's own order first, save order second, so a list never reshuffles itself
     * while someone is looking at it.
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Rebuilt from the parsed columns rather than read from storage: the link is a password,
     * and a display string must not tempt a caller into logging or caching the real thing.
     */
    public function maskedLink(): string
    {
        $host = $this->is_ipv6 ? '['.$this->host.']' : $this->host;

        return 'ss://'.urlencode((string) $this->cipher).':••••@'.$host.':'.$this->port
            .($this->transport ? '?type='.$this->transport : '')
            .'#'.rawurlencode((string) $this->remark);
    }

    /**
     * The plaintext link, for the owner's tunnel, QR and export only. Null means the row
     * predates the envelope or the key rotated — an unusable profile the client is told
     * about rather than one it is asked to connect to.
     */
    public function link(): ?string
    {
        return EncryptedValue::decrypt($this->link_cipher);
    }

    /**
     * What the profile screen shows under this server. Read from the parsed columns rather
     * than the link, so listing a library never decrypts it.
     *
     * @return list<array{level: string, message: string}>
     */
    public function diagnostics(): array
    {
        return ShadowsocksLink::notesFor(
            (string) $this->cipher,
            $this->transport === null ? null : (string) $this->transport,
            (int) $this->password_length,
            (bool) $this->is_ipv6,
        );
    }

    /**
     * False means the column does not even hold an envelope — a row written before
     * encryption arrived, or one that was never saved through the vault. Whether the key
     * still opens it is a question for `reveal()`, which is the only place that tries.
     */
    public function isDecryptable(): bool
    {
        return str_starts_with((string) $this->link_cipher, EncryptedValue::PREFIX);
    }

    /**
     * Tunnel options as one object, so a client sends back exactly what it received when it
     * wants to change one switch.
     *
     * @return array<string, mixed>
     */
    public function tunnelOptions(): array
    {
        return [
            'mode' => (string) $this->mode,
            'bypass_local_networks' => (bool) $this->bypass_local_networks,
            'dns_through_tunnel' => (bool) $this->dns_through_tunnel,
            'blocked_apps' => array_values(array_map('strval', $this->blocked_apps ?? [])),
            'bypass_subnets' => array_values(array_map('strval', $this->bypass_subnets ?? [])),
        ];
    }
}
