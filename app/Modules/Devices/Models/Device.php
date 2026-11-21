<?php

namespace App\Modules\Devices\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Device extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'install_id',
        'platform',
        'device_name',
        'device_model',
        'manufacturer',
        'os_version',
        'app_version',
        'app_build',
        'locale',
        'timezone',
        'is_tablet',
        'push_token',
        'ip_address',
        'user_agent',
        'uninstall_secret',
        'first_seen_at',
        'last_seen_at',
        'last_login_at',
        'uninstalled_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'uninstall_secret',
        'push_token',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_tablet' => 'boolean',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'last_login_at' => 'datetime',
            'uninstalled_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(DeviceEvent::class);
    }

    public function locations(): HasMany
    {
        return $this->hasMany(DeviceLocation::class);
    }

    public function installLocation(): HasOne
    {
        return $this->hasOne(DeviceLocation::class)->where('screen', 'install')->oldest('id');
    }

    public function isUninstalled(): bool
    {
        return $this->uninstalled_at !== null;
    }

    public function isClaimed(): bool
    {
        return $this->user_id !== null;
    }

    public function hasPushToken(): bool
    {
        return $this->push_token !== null && $this->push_token !== '';
    }
}
