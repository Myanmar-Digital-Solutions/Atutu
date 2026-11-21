<?php

namespace App\Modules\MiniApps\Http\Resources;

use App\Modules\MiniApps\Models\MiniApp;
use App\Modules\MiniApps\Support\MiniAppPalette;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MiniApp
 */
class MiniAppResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $theme = MiniAppPalette::themeFor($this->slug, $this->color);

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'description' => $this->description,
            'icon' => $this->icon,
            'color' => $theme['color'],
            'gradient' => $theme['gradient'],
            'position' => $this->position,
        ];
    }
}
