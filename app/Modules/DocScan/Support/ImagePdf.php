<?php

namespace App\Modules\DocScan\Support;

use InvalidArgumentException;

/**
 * A PDF 1.4 writer that puts existing JPEG bytes in front of a viewer untouched.
 *
 * `SimplePdf` draws text with the base-14 fonts; a scan is the opposite case — the
 * pixels are already the document, and re-encoding them into a lossy raster inside a
 * PDF would soften exactly the edges the member cropped to get. So each page becomes a
 * `/Subtype /Image` XObject with `/Filter /DCTDecode`, which the spec defines as "the
 * JPEG data, verbatim". Nothing is decoded, nothing is resampled: the file bytes are
 * copied between two markers.
 *
 * Hand-rolled because the project ships without a PDF library, and the useful subset of
 * PDF for this job is about eighty bytes of object syntax plus an offset table.
 *
 * Only JPEG is accepted, deliberately. A PNG or WebP page would need its own filter and
 * colour-space handling, and the scanner's own pipeline produces JPEG at a chosen
 * quality anyway — so the honest constraint is "give me the photo you took".
 */
final class ImagePdf
{
    /** Markers that carry a start-of-frame, and therefore the size and colour depth. */
    private const SOF_MARKERS = [0xC0, 0xC1, 0xC2, 0xC3, 0xC5, 0xC6, 0xC7, 0xC9, 0xCA, 0xCB, 0xCD, 0xCE, 0xCF];

    /** @var list<array{path: string, rotate: int}> */
    private array $pages = [];

    private string $title = '';

    private string $author = '';

    private string $subject = '';

    private int $qualityHint = 0;

    private function __construct() {}

    public static function make(): self
    {
        return new self;
    }

    /**
     * @param  int  $rotate  quarter turn clockwise, one of 0/90/180/270
     */
    public function page(string $jpegPath, int $rotate = 0): self
    {
        $clone = clone $this;
        $clone->pages[] = ['path' => $jpegPath, 'rotate' => ((int) $rotate) % 360];

        return $clone;
    }

    /**
     * @param  list<string>  $paths
     */
    public function pages(array $paths, int $rotate = 0): self
    {
        $clone = $this;

        foreach ($paths as $path) {
            $clone = $clone->page($path, $rotate);
        }

        return $clone;
    }

    public function title(string $title): self
    {
        $clone = clone $this;
        $clone->title = $title;

        return $clone;
    }

    public function author(string $author): self
    {
        $clone = clone $this;
        $clone->author = $author;

        return $clone;
    }

    public function subject(string $subject): self
    {
        $clone = clone $this;
        $clone->subject = $subject;

        return $clone;
    }

    /**
     * Assemble the document.
     *
     * @throws InvalidArgumentException when a page is missing, empty or not a JPEG
     */
    public function render(): string
    {
        if ($this->pages === []) {
            throw new InvalidArgumentException('ImagePdf needs at least one page.');
        }

        $decoded = [];

        foreach ($this->pages as $page) {
            $decoded[] = $this->readJpeg($page['path'], $page['rotate']);
        }

        return $this->assemble($decoded);
    }

    /**
     * @return array{bytes: string, width: int, height: int, components: int, rotate: int}
     */
    private function readJpeg(string $path, int $rotate): array
    {
        if (! is_readable($path)) {
            throw new InvalidArgumentException("Scan page [{$path}] cannot be read.");
        }

        $bytes = (string) file_get_contents($path);

        if ($bytes === '') {
            throw new InvalidArgumentException("Scan page [{$path}] is empty.");
        }

        if (substr($bytes, 0, 2) !== "\xFF\xD8") {
            throw new InvalidArgumentException("Scan page [{$path}] is not a JPEG.");
        }

        [$width, $height, $components] = $this->frame($bytes, $path);

        return [
            'bytes' => $bytes,
            'width' => $width,
            'height' => $height,
            'components' => $components,
            'rotate' => $rotate,
        ];
    }

    /**
     * Walk the marker chain to the first start-of-frame segment.
     *
     * The dimensions are taken from the frame rather than `getimagesize()` because the
     * latter also reads EXIF and reports the *display* size, while a PDF MediaBox has to
     * match the raster the decoder will actually produce — `/Rotate` handles the rest.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private function frame(string $bytes, string $path): array
    {
        $length = strlen($bytes);
        $offset = 2;

        while ($offset + 9 < $length) {
            if ($bytes[$offset] !== "\xFF") {
                $offset++;

                continue;
            }

            $marker = ord($bytes[$offset + 1]);

            // Padding bytes and the standalone markers carry no payload.
            if ($marker === 0xFF || $marker === 0x00 || ($marker >= 0xD0 && $marker <= 0xD9)) {
                $offset += 2;

                continue;
            }

            if ($marker === 0xDA || $marker === 0xD9) {
                break;
            }

            $size = unpack('n', substr($bytes, $offset + 2, 2))[1] ?? 0;

            if ($size < 2) {
                break;
            }

            if (in_array($marker, self::SOF_MARKERS, true)) {
                $frame = unpack('N', "\x00".substr($bytes, $offset + 5, 3));
                $height = ((ord($bytes[$offset + 5]) & 0xFF) << 8) | ord($bytes[$offset + 6]);
                $width = ((ord($bytes[$offset + 7]) & 0xFF) << 8) | ord($bytes[$offset + 8]);
                $components = ord($bytes[$offset + 9] ?? "\x03");

                unset($frame);

                if ($width > 0 && $height > 0) {
                    return [$width, $height, max(1, min(4, $components))];
                }

                break;
            }

            $offset += 2 + $size;
        }

        throw new InvalidArgumentException("Scan page [{$path}] has no readable JPEG frame.");
    }

    /**
     * @param  list<array{bytes: string, width: int, height: int, components: int, rotate: int}>  $pages
     */
    private function assemble(array $pages): string
    {
        // Object 1 catalog, object 2 page tree, then three objects per page: page,
        // content stream and image. Reserving them up front keeps the numbering flat
        // so the offset table can be written in the order the body was.
        $catalog = 1;
        $tree = 2;
        $first = 3;
        $count = count($pages);
        $info = $first + ($count * 3);

        $kids = [];

        for ($i = 0; $i < $count; $i++) {
            $kids[] = ($first + ($i * 3)).' 0 R';
        }

        $objects = [];
        $objects[$catalog] = '<< /Type /Catalog /Pages '.$tree.' 0 R '
            .'/ViewerPreferences << /DisplayDocTitle true /FitWindow true >> >>';
        $objects[$tree] = '<< /Type /Pages /Count '.$count.' /Kids ['.implode(' ', $kids).'] >>';

        for ($i = 0; $i < $count; $i++) {
            $page = $pages[$i];
            $pageNumber = $first + ($i * 3);
            $content = $pageNumber + 1;
            $image = $pageNumber + 2;
            $width = (int) $page['width'];
            $height = (int) $page['height'];

            // A page drawn at its own pixel size with 1 unit = 1 point is what a
            // printer and a phone viewer agree on; a scan is a photograph, not a
            // letter-sized sheet with a picture pasted onto it.
            $objects[$pageNumber] = '<< /Type /Page /Parent '.$tree.' 0 R'
                .' /MediaBox [0 0 '.$width.' '.$height.']'
                .($page['rotate'] !== 0 ? ' /Rotate '.$page['rotate'] : '')
                .' /Resources << /XObject << /Im0 '.$image.' 0 R >> /ProcSet [/PDF /ImageC] >>'
                .' /Contents '.$content.' 0 R >>';

            $stream = 'q '.$width.' 0 0 '.$height.' 0 0 cm /Im0 Do Q';
            $objects[$content] = $this->stream($stream);

            $objects[$image] = '<< /Type /XObject /Subtype /Image'
                .' /Width '.$width.' /Height '.$height
                .' /ColorSpace '.$this->colourSpace((int) $page['components'])
                .' /BitsPerComponent 8 /Filter /DCTDecode'
                .' /Length '.strlen($page['bytes']).' >>'
                ."\nstream\n".$page['bytes']."\nendstream";
        }

        $meta = [];

        if ($this->title !== '') {
            $meta[] = '/Title '.$this->literal($this->title);
        }

        if ($this->author !== '') {
            $meta[] = '/Author '.$this->literal($this->author);
        }

        if ($this->subject !== '') {
            $meta[] = '/Subject '.$this->literal($this->subject);
        }

        $meta[] = '/Producer (Atutu DocScan)';
        $meta[] = '/CreationDate '.$this->literal($this->date());
        $objects[$info] = '<< '.implode(' ', $meta).' >>';

        return $this->seal($objects, $info);
    }

    /**
     * @param  array<int, string>  $objects
     */
    private function seal(array $objects, int $info): string
    {
        ksort($objects);

        $body = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        $max = 0;

        foreach ($objects as $number => $payload) {
            $offsets[$number] = strlen($body);
            $body .= $number." 0 obj\n".$payload."\nendobj\n";
            $max = max($max, $number);
        }

        $start = strlen($body);
        $table = "xref\n0 ".($max + 1)."\n0000000000 65535 f \n";

        for ($number = 1; $number <= $max; $number++) {
            $table .= sprintf("%010d 00000 n \n", $offsets[$number] ?? 0);
        }

        $id = md5($body.$start);

        $trailer = 'trailer'
            ."\n<< /Size ".($max + 1).' /Root 1 0 R /Info '.$info.' 0 R'
            .' /ID [<'.$id.'> <'.$id.'>] >>'
            ."\nstartxref\n".$start."\n%%EOF\n";

        return $body.$table.$trailer;
    }

    private function stream(string $payload): string
    {
        return '<< /Length '.strlen($payload)." >>\nstream\n".$payload."\nendstream";
    }

    /**
     * CMYK frames additionally need a reversed decode array: JPEG stores Adobe CMYK
     * top-down while PDF paints it bottom-up.
     */
    private function colourSpace(int $components): string
    {
        return match ($components) {
            1 => '/DeviceGray',
            4 => '/DeviceCMYK [/Decode [1 0 1 0 1 0 1 0]]',
            default => '/DeviceRGB',
        };
    }

    private function literal(string $value): string
    {
        $clean = preg_replace('/[^\x20-\x7E]/u', '', $value) ?? '';

        return '('.str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $clean).')';
    }

    private function date(): string
    {
        return 'D:'.date('YmdHis').date('O');
    }
}
