<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Support;

/**
 * What a source is proposing, before any table has agreed to it.
 *
 * The draft is deliberately boring: an id the source stands behind, a title a
 * reviewer can read, the fields an approval would write, and the provenance that
 * makes the claim checkable. Immutability with `with()` keeps a normalizer from
 * half-editing a proposal it already handed out.
 */
final class HarvestDraft
{
    /**
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public readonly string $externalId,
        public readonly string $title,
        public readonly array $fields = [],
        public readonly array $raw = [],
        public readonly ?string $summary = null,
        public readonly ?string $sourceUrl = null,
        public readonly ?string $license = null,
        public readonly ?string $attribution = null,
        public readonly int $confidence = 0,
    ) {}

    /**
     * A stable identity for a thing a source describes across many runs.
     *
     * Bus lines and events have no primary key on the open web, so their identity
     * is built out of what the source states — and if that is longer than the
     * column, a hash of it takes the place of the tail rather than truncating two
     * different lines into one.
     *
     * @param  list<string|int|null>  $parts
     */
    public static function id(string $prefix, string ...$parts): string
    {
        $slug = trim(preg_replace('/[^\p{L}\p{N}]+/u', '-', implode('/', $parts)) ?? '');
        $slug = strtolower(rtrim($slug, '-'));

        if ($slug === '') {
            $slug = 'row';
        }

        $id = $prefix.'/'.$slug;

        if (mb_strlen($id) <= 180) {
            return $id;
        }

        return $prefix.'/'.substr(hash('sha1', $id), 0, 12).'/'.mb_substr($slug, 0, 150);
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>  $raw
     */
    public static function make(string $externalId, string $title, array $fields = [], array $raw = []): self
    {
        return new self(
            externalId: $externalId,
            title: $title,
            fields: $fields,
            raw: $raw,
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    public function with(array $overrides): self
    {
        return new self(
            externalId: $overrides['external_id'] ?? $this->externalId,
            title: $overrides['title'] ?? $this->title,
            fields: $overrides['fields'] ?? $this->fields,
            raw: $overrides['raw'] ?? $this->raw,
            summary: array_key_exists('summary', $overrides) ? $overrides['summary'] : $this->summary,
            sourceUrl: array_key_exists('source_url', $overrides) ? $overrides['source_url'] : $this->sourceUrl,
            license: array_key_exists('license', $overrides) ? $overrides['license'] : $this->license,
            attribution: array_key_exists('attribution', $overrides) ? $overrides['attribution'] : $this->attribution,
            confidence: $overrides['confidence'] ?? $this->confidence,
        );
    }

    /**
     * Fields with nothing in them are dropped, so an approval never blanks a
     * column because a feed left a key empty.
     *
     * @return array<string, mixed>
     */
    public function filledFields(): array
    {
        return array_filter(
            $this->fields,
            static fn (mixed $value): bool => $value !== null
                && $value !== ''
                && $value !== [],
        );
    }

    public function confidenceRaisedBy(int $delta): self
    {
        return $this->with(['confidence' => max(0, min(100, $this->confidence + $delta))]);
    }

    public function fingerprint(): string
    {
        return HarvestFingerprint::of($this->fields);
    }

    /**
     * Only the slice of the source response a reviewer needs; a raw element can
     * carry megabytes of geometry nobody will read.
     *
     * @param  list<string>  $keys
     */
    public static function slice(array $raw, array $keys, int $limit = 600): array
    {
        $slice = [];

        foreach ($keys as $key) {
            if (! array_key_exists($key, $raw)) {
                continue;
            }

            $value = $raw[$key];

            if (is_string($value)) {
                $value = mb_strlen($value) > $limit ? mb_substr($value, 0, $limit).'…' : $value;
            } elseif (is_array($value)) {
                $value = array_slice($value, 0, 20, true);
            }

            $slice[$key] = $value;
        }

        return $slice;
    }
}
