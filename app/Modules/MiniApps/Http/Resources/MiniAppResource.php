<?php

namespace App\Modules\MiniApps\Http\Resources;

use App\Modules\MiniApps\Models\MiniApp;
use App\Modules\MiniApps\Support\Bundle\BundleTier;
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

            /*
             * How the tile's screens reach the phone. A launcher that has to fetch a bundle
             * needs this on the same request as the tile, otherwise every download starts
             * with a second round trip to find out whether a download is even possible.
             */
            'delivery' => BundleTier::normalize($this->delivery),
            'downloadable' => $this->isDownloadable(),
            'version' => $this->version,
            'min_host_version' => $this->min_host_version,
        ];
    }
}
