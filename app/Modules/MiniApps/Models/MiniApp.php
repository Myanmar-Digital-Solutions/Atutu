<?php

namespace App\Modules\MiniApps\Models;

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
            'capabilities' => 'array',
            'links' => 'array',
            'entities' => 'array',
            'related_apps' => 'array',
            'financial' => 'boolean',
            'synced_at' => 'datetime',
        ];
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
