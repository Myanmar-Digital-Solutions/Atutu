<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Publishers;

use App\Modules\Harvest\Contracts\ContentPublisher;
use App\Modules\Harvest\Models\HarvestItem;
use App\Modules\Harvest\Publishers\Concerns\MapsPayload;
use App\Modules\Harvest\Support\HarvestSlugs;
use App\Modules\Harvest\Support\HarvestTargets;
use App\Modules\Harvest\Support\PublishResult;
use App\Modules\MiniApps\Models\Business;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/*
 * Writing an approved business into the directory.
 *
 * `rating`, `price_level`, `is_featured`, `is_active` and `average_cost` are not
 * here on purpose. Those are Atutu's opinions about a place, earned from members
 * or set by an admin, and a feed that claims four and a half stars is a feed
 * making them up. Everything written is something a member can act on: where it
 * is, when it opens, how to ring it.
 *
 * `last_verified_at` is what makes a re-harvest useful — the page can say when the
 * address was last seen somewhere else, which is a weaker claim than "correct" and
 * a truer one than silence.
 */
final class BusinessPublisher implements ContentPublisher
{
    use MapsPayload;

    private const FIELDS = [
        'name',
        'name_local',
        'category',
        'subcategory',
        'description',
        'phone',
        'whatsapp',
        'website_url',
        'facebook_url',
        'instagram_url',
        'address',
        'landmark',
        'latitude',
        'longitude',
        'opening_hours',
        'tags',
        'timezone',
    ];

    public function target(): string
    {
        return HarvestTargets::BUSINESS;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function findExisting(string $externalId, array $payload): ?Model
    {
        $name = $this->string($payload, 'name', 160);

        if ($name === null) {
            return null;
        }

        $slug = Str::slug($name);
        $osm = preg_match('#^(node|way|relation)/\d+$#', $externalId, $matches) === 1;
        $byMapId = $osm ? '%/'.$matches[1].'/'.$this->elementId($externalId) : null;

        return Business::query()
            ->where(static function ($query) use ($slug, $byMapId): void {
                $query->where('slug', $slug);

                // An OpenStreetMap id is the only external key that survives a rename,
                // so a business renamed on the map is updated rather than duplicated.
                if ($byMapId !== null) {
                    $query->orWhere('source_url', 'like', $byMapId);
                }
            })
            ->first();
    }

    public function publish(HarvestItem $item): PublishResult
    {
        $payload = (array) $item->payload;
        $fields = $this->only($payload, self::FIELDS);

        if (($fields['name'] ?? '') === '') {
            throw new \RuntimeException('A business needs a name before it can be published.');
        }

        $existing = $this->findExisting((string) $item->external_id, $payload);
        $provenance = array_filter([
            'source_url' => $this->clip($item->source_url, 500),
            'last_verified_at' => now(),
        ], static fn (mixed $value): bool => $value !== null);

        if ($existing !== null) {
            $existing->fill($fields + $provenance)->save();

            return PublishResult::updated(
                $existing,
                'Refreshed the listing for '.$existing->name.'; rating, price and featured flag were left alone.',
            );
        }

        $business = Business::create($fields + $provenance + [
            'slug' => HarvestSlugs::unique((string) $fields['name'], Business::class, limit: 180),
            'is_active' => true,
        ]);

        return PublishResult::created(
            $business,
            'New business from '.($item->source?->name ?? 'a harvested source').'.',
        );
    }

    private function elementId(string $externalId): string
    {
        return Str::after($externalId, '/');
    }
}
