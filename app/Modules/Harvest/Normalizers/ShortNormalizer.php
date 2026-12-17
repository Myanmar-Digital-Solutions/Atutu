<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Normalizers;

use App\Modules\Harvest\Contracts\ContentNormalizer;
use App\Modules\Harvest\Models\HarvestSource;
use App\Modules\Harvest\Services\HarvestAi;
use App\Modules\Harvest\Support\HarvestCategories;
use App\Modules\Harvest\Support\HarvestDraft;
use App\Modules\Harvest\Support\HarvestReader;
use Illuminate\Support\Str;

/*
 * A clip that somebody else has already licensed.
 *
 * Shorts are the one target where harvesting copies bytes onto Atutu's own disk,
 * because the player only serves files this app holds — there is no external
 * embed. That makes the licence the whole question: a Wikimedia Commons file with
 * a stated licence may be copied and shown, and the artist's name and the page it
 * came from go into the caption so the credit is on screen, not in a table nobody
 * reads. A file with no licence, or a video from a site that has not agreed to be
 * re-hosted, is not harvested at all — connector-side, and again here.
 *
 * The bytes are fetched when an admin approves, not now, so a queue of a hundred
 * proposals is a hundred rows and not a hundred downloads.
 */
final class ShortNormalizer implements ContentNormalizer
{
    public function __construct(private readonly HarvestAi $ai) {}

    public function target(): string
    {
        return 'shorts';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function normalize(array $row, HarvestSource $source): ?HarvestDraft
    {
        $videoUrl = HarvestReader::url($row, ['video_url', 'file_url', 'url', 'download_url']);
        $mime = HarvestReader::text($row, ['mime', 'content_type', 'mimetype'], 120);
        $license = HarvestReader::text($row, ['license', 'licence', 'license_short_name'], 80);

        if ($videoUrl === null || $license === null || ! Str::startsWith((string) $mime, 'video/')) {
            return null;
        }

        $size = HarvestReader::number($row, ['size', 'file_size', 'bytes'], 1, (int) config('harvest.media.max_bytes', 26214400));

        // A file over the disk cap would be approved, then fail to copy.
        if ($size === null) {
            return null;
        }

        $artist = $this->artist(HarvestReader::text($row, ['artist', 'author', 'credit', 'attribution'], 200));
        $caption = $this->caption($row, $source);

        if ($caption === null) {
            return null;
        }

        $topic = HarvestCategories::shortTopic(implode(' ', array_filter([
            HarvestReader::text($row, ['topic', 'category', 'keywords'], 60),
            $caption,
        ])));

        $fields = array_filter([
            'caption' => Str::limit($caption, 500, ''),
            'topic' => $topic,
            'tags' => HarvestReader::list($row, ['tags', 'keywords', 'categories'], 8) ?: null,
            'video_url' => $videoUrl,
            'video_mime' => $mime,
            'video_size' => $size,
            'duration_seconds' => HarvestReader::number($row, ['duration_seconds', 'duration', 'length'], 1, 3600),
            'width' => HarvestReader::number($row, ['width'], 1, 8192),
            'height' => HarvestReader::number($row, ['height'], 1, 8192),
            'poster_url' => HarvestReader::url($row, ['poster_url', 'thumburl', 'thumbnail_url', 'cover_url']),
            'license' => $license,
            'attribution' => $artist,
            'page_url' => HarvestReader::url($row, ['descriptionurl', 'page_url', 'file_page', 'source_page']),
        ], static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);

        $confidence = HarvestReader::completeness([
            'caption' => $caption,
            'licence' => $license,
            'artist' => $artist,
            'file page' => $fields['page_url'] ?? null,
            'topic' => $topic,
            'duration' => $fields['duration_seconds'] ?? null,
            'poster' => $fields['poster_url'] ?? null,
            'dimensions' => $fields['width'] ?? null,
        ], 30, 95);

        return HarvestDraft::make(
            externalId: (string) ($row['_external_id'] ?? HarvestDraft::id('clip', $videoUrl)),
            title: Str::limit($caption, 120, '…'),
            fields: $fields,
            raw: HarvestDraft::slice($row, [
                'title', 'url', 'thumburl', 'descriptionurl', 'mime', 'size', 'width',
                'height', 'license', 'artist', 'attribution_required', 'duration',
            ]),
        )->with([
            'summary' => $license.($artist !== null ? ' · '.$artist : '')
                .' · '.round($size / 1048576, 1).' MB to copy',
            'source_url' => $fields['page_url'] ?? $videoUrl,
            'license' => $license,
            'attribution' => $artist,
            'confidence' => $confidence,
        ]);
    }

    /**
     * Commons file titles are "File:Sunset over Inle Lake 2024.webm"; a caption is
     * the same thing without the machinery, and the assistant is asked only when
     * the file page says nothing usable.
     *
     * @param  array<string, mixed>  $row
     */
    private function caption(array $row, HarvestSource $source): ?string
    {
        $stated = HarvestReader::text($row, ['caption', 'description', 'abstract', 'title', 'name'], 500);

        if ($stated !== null) {
            $clean = (string) preg_replace('/^File:/iu', '', trim($stated));
            $clean = (string) preg_replace('/\.(webm|mp4|ogv|mov|m4v|avi)$/iu', '', trim($clean));

            // An HTML description block from a file page arrives as markup.
            $clean = trim((string) preg_replace('/<[^>]+>/u', ' ', $clean));
            $clean = trim((string) preg_replace('/\s+/u', ' ', $clean));

            if (mb_strlen($clean) >= 8) {
                return $clean;
            }
        }

        if ($source->kind !== HarvestSource::KIND_COMMONS) {
            return $stated;
        }

        $rows = $this->ai->rows(
            (string) ($row['description'] ?? $row['abstract'] ?? $row['title'] ?? ''),
            ['caption' => 'one short social-media caption in English for this video, 4-16 words, no hashtags'],
            'caption',
        );

        $answer = HarvestReader::text($rows[0] ?? [], ['caption'], 300);

        return $answer ?? $stated;
    }

    /**
     * The artist field on Commons is free HTML: links, "Photo by", categories.
     */
    private function artist(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $clean = trim((string) preg_replace('/<[^>]+>/u', ' ', $raw));
        $clean = trim((string) preg_replace('/\s+/u', ' ', $clean));
        $clean = (string) preg_replace('/^(photo|image|video) by\s+/iu', '', $clean);

        return $clean === '' ? null : Str::limit(trim($clean, ' ,;.-'), 200, '');
    }
}
