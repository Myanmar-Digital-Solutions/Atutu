<?php

namespace Database\Seeders\Support;

use ZipArchive;

/**
 * The EPUB half of the demo shelf.
 *
 * Most of the catalogue is PDF, but the reader has to be able to say "this one is an
 * EPUB, so we hand it to your own reader app" — and that path can only be exercised if
 * some rows really are EPUBs. A valid one is a ZIP with an uncompressed `mimetype` first,
 * a container that points at a package document, a spine and some XHTML, so this writes
 * exactly that and nothing more.
 *
 * The prose is the same excerpt the PDF prints, split into one chapter per few paragraphs.
 */
final class DemoBookEpub
{
    private const PARAGRAPHS_PER_CHAPTER = 3;

    /**
     * @param  list<string>  $paragraphs
     */
    public static function build(string $title, string $author, array $paragraphs, string $identifier): string
    {
        $chapters = array_values(array_chunk($paragraphs, self::PARAGRAPHS_PER_CHAPTER)) ?: [[]];
        $file = tempnam(sys_get_temp_dir(), 'atutu-book-');
        $zip = new ZipArchive;
        $zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        // The mimetype entry has to be first and stored, or readers reject the package.
        $zip->addFromString('mimetype', 'application/epub+zip');
        $zip->setCompressionName('mimetype', ZipArchive::CM_STORE);

        $zip->addFromString('META-INF/container.xml', <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container">
          <rootfiles>
            <rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/>
          </rootfiles>
        </container>
        XML);

        $zip->addFromString('OEBPS/content.opf', self::package($title, $author, $chapters, $identifier));
        $zip->addFromString('OEBPS/nav.xhtml', self::nav($title, $chapters));
        $zip->addFromString('OEBPS/style.css', self::STYLE);

        foreach ($chapters as $index => $paragraphs) {
            $zip->addFromString(
                'OEBPS/chapter-'.($index + 1).'.xhtml',
                self::chapter($title, $index === 0 ? $author : null, $paragraphs, $index + 1, count($chapters)),
            );
        }

        $zip->close();
        $bytes = (string) file_get_contents($file);
        @unlink($file);

        return $bytes;
    }

    /**
     * @param  list<list<string>>  $chapters
     */
    private static function package(string $title, string $author, array $chapters, string $identifier): string
    {
        $manifest = ['<item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>',
            '<item id="style" href="style.css" media-type="text/css"/>', ];
        $spine = [];

        foreach ($chapters as $index => $unused) {
            $number = $index + 1;
            $manifest[] = '<item id="chapter-'.$number.'" href="chapter-'.$number.'.xhtml" media-type="application/xhtml+xml"/>';
            $spine[] = '<itemref idref="chapter-'.$number.'"/>';
        }

        $manifest = implode("\n    ", $manifest);
        $spine = implode("\n    ", $spine);
        $escapedTitle = self::esc($title);
        $escapedAuthor = self::esc($author);
        $uuid = 'urn:uuid:'.self::uuid($identifier);
        $modified = date('Y-m-d\TH:i:s\Z');

        return <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="pub-id" xml:lang="my">
          <metadata xmlns:dc="http://purl.org/dc/elements/1.1/">
            <dc:identifier id="pub-id">{$uuid}</dc:identifier>
            <dc:title>{$escapedTitle}</dc:title>
            <dc:creator>{$escapedAuthor}</dc:creator>
            <dc:language>my</dc:language>
            <meta property="dcterms:modified">{$modified}</meta>
          </metadata>
          <manifest>
            {$manifest}
          </manifest>
          <spine>
            {$spine}
          </spine>
        </package>
        XML;
    }

    /**
     * @param  list<list<string>>  $chapters
     */
    private static function nav(string $title, array $chapters): string
    {
        $items = '';

        foreach ($chapters as $index => $unused) {
            $number = $index + 1;
            $label = $number === 1 ? 'Opening' : 'Part '.$number;
            $items .= '<li><a href="chapter-'.$number.'.xhtml">'.$label.'</a></li>'."\n";
        }

        $escapedTitle = self::esc($title);

        return <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops" xml:lang="my">
        <head><title>{$escapedTitle}</title></head>
        <body>
          <nav epub:type="toc" id="toc">
            <h1>{$escapedTitle}</h1>
            <ol>
        {$items}      </ol>
          </nav>
        </body>
        </html>
        XML;
    }

    /**
     * @param  list<string>  $paragraphs
     */
    private static function chapter(string $title, ?string $author, array $paragraphs, int $number, int $total): string
    {
        $body = '';

        foreach ($paragraphs as $paragraph) {
            $body .= '<p>'.self::esc($paragraph).'</p>'."\n";
        }

        $heading = $number === 1 ? self::esc($title) : 'Part '.$number;
        $byline = $author === null ? '' : '<p class="byline">'.self::esc($author).'</p>';
        $escapedTitle = self::esc($title);

        return <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <html xmlns="http://www.w3.org/1999/xhtml" xml:lang="my">
        <head>
          <title>{$escapedTitle} - {$number}</title>
          <link rel="stylesheet" type="text/css" href="style.css"/>
        </head>
        <body>
          <h1>{$heading}</h1>
          {$byline}
        {$body}    <p class="foot">Atutu Books demo sample — page {$number} of {$total}.</p>
        </body>
        </html>
        XML;
    }

    private static function uuid(string $seed): string
    {
        $hex = md5('atutu-books-'.$seed);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20, 12);
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private const STYLE = <<<'CSS'
    body { font-family: serif; line-height: 1.6; margin: 5%; }
    h1 { font-size: 1.4em; }
    .byline { font-style: italic; color: #6b7280; }
    .foot { margin-top: 2em; font-size: 0.8em; color: #9ca3af; }
    CSS;
}
