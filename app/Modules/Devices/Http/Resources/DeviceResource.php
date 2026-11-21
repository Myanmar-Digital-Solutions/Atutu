<?php

namespace App\Modules\Devices\Http\Resources;

use App\Modules\Devices\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Device
 */
class DeviceResource extends JsonResource
{
    private bool $withSecret = false;

    public function withSecret(): static
    {
        $this->withSecret = true;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $data = [
            'id' => $this->id,
            'install_id' => $this->install_id,
            'platform' => $this->platform,
            'device_name' => $this->device_name,
            'device_model' => $this->device_model,
            'manufacturer' => $this->manufacturer,
            'os_version' => $this->os_version,
            'app_version' => $this->app_version,
            'app_build' => $this->app_build,
            'locale' => $this->locale,
            'timezone' => $this->timezone,
            'is_tablet' => (bool) $this->is_tablet,
            'has_push_token' => $this->hasPushToken(),
            'claimed' => $this->isClaimed(),
            'first_seen_at' => optional($this->first_seen_at)->toIso8601String(),
            'last_seen_at' => optional($this->last_seen_at)->toIso8601String(),
            'last_login_at' => optional($this->last_login_at)->toIso8601String(),
            'uninstalled_at' => optional($this->uninstalled_at)->toIso8601String(),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];

        if ($this->resource->relationLoaded('events')) {
            $data['events_count'] = $this->events->count();
        } elseif (isset($this->events_count)) {
            $data['events_count'] = (int) $this->events_count;
        }

        if ($this->withSecret) {
            $data['uninstall_secret'] = $this->uninstall_secret;
        }

        return $data;
    }
}
