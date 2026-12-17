<?php

namespace App\Modules\MiniApps\Models;

use App\Modules\MiniApps\Support\Bundle\BundleTier;
use Illuminate\Database\Eloquent\Model;

class MiniApp extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'slug',
        'name',
        'description',
        'icon',
        'color',
        'position',
        'is_active',
        'module',
        'version',
        'delivery',
        'downloadable',
        'min_host_version',
        'capabilities',
        'links',
        'entities',
        'related_apps',
        'status_provider',
        'financial',
        'synced_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'is_active' => 'boolean',
            'downloadable' => 'boolean',
            'capabilities' => 'array',
            'links' => 'array',
            'entities' => 'array',
            'related_apps' => 'array',
            'financial' => 'boolean',
            'synced_at' => 'datetime',
        ];
    }

    /**
     * Whether a phone has to fetch this app's screens before it can show them.
     *
     * The column is a projection of the manifest, and an older database may not have it
     * yet, so the tier is what answers when the row predates the release platform.
     */
    public function isDownloadable(): bool
    {
        return (bool) ($this->getAttributeValue('downloadable')
            ?? BundleTier::isRemote((string) ($this->getAttributeValue('delivery') ?? BundleTier::NATIVE)));
    }

    /**
     * The capabilities this tile publishes, as recorded by the last manifest sync.
     *
     * @return array{provides: list<string>, consumes: list<string>}
     */
    public function declaredCapabilities(): array
    {
        $capabilities = is_array($this->getAttributeValue('capabilities')) ? $this->getAttributeValue('capabilities') : [];

        return [
            'provides' => array_values(array_filter((array) ($capabilities['provides'] ?? []), 'is_string')),
            'consumes' => array_values(array_filter((array) ($capabilities['consumes'] ?? []), 'is_string')),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function declaredLinks(): array
    {
        $links = [];

        foreach ((array) $this->getAttributeValue('links') as $link) {
            if (is_array($link) && isset($link['key']) && is_string($link['key'])) {
                $links[$link['key']] = $link;
            }
        }

        return $links;
    }
}
