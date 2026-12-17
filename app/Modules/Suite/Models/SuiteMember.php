<?php

namespace App\Modules\Suite\Models;

use App\Modules\Shared\Models\Concerns\KeepsPlatformConnection;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person's seat inside a workspace and what they may do there.
 *
 * `app_roles` overrides the workspace role per suite app, so an accountant can be
 * a manager in Books while staying a viewer everywhere else.
 */
class SuiteMember extends Model
{
    use KeepsPlatformConnection;

    public const ROLE_OWNER = 'owner';

    public const ROLE_ADMIN = 'admin';

    public const ROLE_MANAGER = 'manager';

    public const ROLE_AGENT = 'agent';

    public const ROLE_VIEWER = 'viewer';

    /**
     * Ascending authority; a higher index satisfies every lower requirement.
     *
     * @var list<string>
     */
    public const ROLES = [
        self::ROLE_VIEWER,
        self::ROLE_AGENT,
        self::ROLE_MANAGER,
        self::ROLE_ADMIN,
        self::ROLE_OWNER,
    ];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INVITED = 'invited';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_INVITED, self::STATUS_SUSPENDED];

    protected $table = 'suite_members';

    protected $fillable = [
        'workspace_id',
        'user_id',
        'role',
        'status',
        'job_title',
        'app_roles',
        'invited_by',
        'joined_at',
    ];

    protected function casts(): array
    {
        return [
            'app_roles' => 'array',
            'joined_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function isOwner(): bool
    {
        return $this->role === self::ROLE_OWNER;
    }

    /**
     * The role held inside one app, falling back to the workspace role. An
     * override both narrows and raises what a seat may do in that app, so an
     * agent can run Books while staying an agent everywhere else. Ownership is
     * never granted per app: it belongs to the workspace, not one screen.
     */
    public function roleFor(string $app): string
    {
        $override = (string) ($this->app_roles[$app] ?? '');

        if ($override !== '' && $override !== self::ROLE_OWNER && in_array($override, self::ROLES, true)) {
            return $override;
        }

        return $this->role;
    }

    public function atLeast(string $role): bool
    {
        return self::rank($this->role) >= self::rank($role);
    }

    public function canInApp(string $app, string $role): bool
    {
        return self::rank($this->roleFor($app)) >= self::rank($role);
    }

    public static function rank(string $role): int
    {
        $index = array_search($role, self::ROLES, true);

        return $index === false ? -1 : $index;
    }
}
