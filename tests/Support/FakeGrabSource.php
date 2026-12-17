<?php

namespace Tests\Support;

use App\Modules\GrabIT\Contracts\ResolvedLink;
use App\Modules\GrabIT\Contracts\Source;
use App\Modules\GrabIT\Exceptions\GrabFailed;
use App\Modules\GrabIT\Support\Uris;

/**
 * A site that says what it is asked, without being asked anywhere.
 *
 * The paste path deserves testing as much as the transfer does — a link recorded, a
 * quality chosen, a queue row built from that choice — and every one of those steps
 * begins with a resolver. This is that step with the network taken out: it answers
 * with one file of one size and remembers what it was asked for, so a test can say
 * "the second paste did not go looking again" instead of hoping.
 */
class FakeGrabSource implements Source
{
    public int $resolves = 0;

    /** @var list<array{url: string, quality: string, mode: string}> */
    public array $asks = [];

    public ?GrabFailed $refusal = null;

    public bool $on = true;

    public function __construct(
        public string $bytesUrl = 'https://cdn.test/lesson-1.pdf',
        public int $size = 4096,
        public string $extension = 'pdf',
        public string $title = 'Lesson 1.pdf',
        public string $thumbnailUrl = '',
    ) {}

    public function resolver(): string
    {
        return 'direct';
    }

    public function displayName(): string
    {
        return 'The test host';
    }

    public function enabled(): bool
    {
        return $this->on;
    }

    /**
     * @return list<string>
     */
    public function hosts(): array
    {
        return ['paste.test'];
    }

    public function owns(string $url, string $host): bool
    {
        return $host === 'paste.test';
    }

    public function resolve(string $url, string $quality = '', string $mode = 'file'): ResolvedLink
    {
        $this->resolves++;
        $this->asks[] = ['url' => $url, 'quality' => $quality, 'mode' => $mode];

        if ($this->refusal !== null) {
            throw $this->refusal;
        }

        return ResolvedLink::make([
            'kind' => ResolvedLink::KIND_FILE,
            'sourceUrl' => $url,
            'webpageUrl' => $url,
            'url' => $this->bytesUrl,
            'resolver' => $this->resolver(),
            'host' => Uris::hostOf($this->bytesUrl),
            'title' => $this->title,
            'uploader' => 'Ministry of Education',
            'durationSeconds' => 0,
            'viewCount' => 1280,
            'publishedAt' => '2026-03-14',
            'thumbnailUrl' => $this->thumbnailUrl,
            'qualities' => [['value' => 'best', 'label' => 'Source', 'bytes' => $this->size, 'container' => $this->extension]],
            'file' => [
                'url' => $this->bytesUrl,
                'filename' => $this->title,
                'ext' => $this->extension,
                'size' => $this->size,
                'contentType' => 'application/pdf',
            ],
            'meta' => ['source' => 'fake'],
        ]);
    }
}
