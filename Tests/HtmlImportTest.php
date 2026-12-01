<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use estuaries_modules\KnowledgeRepo\Importer;
use estuaries_modules\KnowledgeRepo\ImportRefused;
use PHPUnit\Framework\TestCase;

/**
 * Web pages (Knowledge Repo 3.14.0): a lone .html, or a .zip holding one page
 * and its pictures (what Google Docs' "Download → Web page" gives). Pictures
 * inside the page are lifted, pictures beside it come from the zip, pictures
 * on the web are fetched through the caller's fetcher (Export::fetch_image()
 * in the handler), and anything else is left out and counted.
 */
final class HtmlImportTest extends TestCase
{
    private static function png(int $w = 3): string
    {
        $img = imagecreatetruecolor($w, $w);
        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    private static function zip(array $entries): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'kz');
        $zip  = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $bytes) {
            $zip->addFromString($name, $bytes);
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    /** The shape of a Google Docs page: formatting in <style> classes, pictures in images/. */
    private const GOOGLE = '<html><head><meta content="text/html; charset=UTF-8" http-equiv="content-type">'
        . '<style type="text/css">.c1{font-weight:700}.c2{font-style:italic}.c3{color:#000000;font-size:11pt}'
        . '.c4{text-decoration:underline}.c5{vertical-align:super}</style><title>Ignored</title></head>'
        . '<body class="c3"><h1>Plan</h1><p class="c3"><span class="c3 c1">Bold</span> and '
        . '<span class="c2">italic</span> and <span class="c4">under</span><span class="c5">1</span></p>'
        . '<p><img alt="" src="images/image1.png" style="width: 20px"></p>'
        . '<script>alert(1)</script></body></html>';

    public function testAGoogleDocsZipKeepsItsFormattingAndPictures(): void
    {
        $r = Importer::convert(self::zip(['Plan.html' => self::GOOGLE, 'images/image1.png' => self::png()]), 'Project_plan.zip');

        self::assertSame('Project plan', $r->title, 'the zip is named after the document');
        self::assertStringContainsString('<h1>Plan</h1>', $r->html);
        self::assertMatchesRegularExpression('~<span[^>]*style="[^"]*font-weight:\s*700[^"]*"[^>]*>Bold</span>~', $r->html);
        self::assertMatchesRegularExpression('~<span[^>]*style="[^"]*font-style:\s*italic[^"]*"[^>]*>italic</span>~', $r->html);
        self::assertMatchesRegularExpression('~<span[^>]*style="[^"]*text-decoration:\s*underline[^"]*"[^>]*>under</span>~', $r->html);
        self::assertMatchesRegularExpression('~<span[^>]*style="[^"]*vertical-align:\s*super[^"]*"[^>]*>1</span>~', $r->html);
        self::assertStringNotContainsString('color:#000000', $r->html, 'only bold, italic, underline and super/sub are carried');
        self::assertCount(1, $r->images);
        self::assertStringContainsString('src="' . Importer::IMAGE_TOKEN . '0"', $r->html);
        self::assertStringNotContainsString('Ignored', $r->html);
        self::assertStringNotContainsString('alert', $r->html);
    }

    public function testRelativePathsResolveAgainstThePagesFolder(): void
    {
        $page = '<p><img src="./pics/a%20b.png"><img src="../top.png"></p>';
        $r    = Importer::convert(self::zip(['site/page.htm' => $page, 'site/pics/a b.png' => self::png(), 'top.png' => self::png(4)]), 'site.zip');

        self::assertCount(2, $r->images);
        self::assertSame(0, $r->skipped_images);
    }

    public function testALoneHtmlSaysItsPicturesWereNotInTheFile(): void
    {
        $r = Importer::convert('<p>Text <img src="images/a.png"> <img src="images/b.png"></p>', 'page.html');

        self::assertSame([], $r->images);
        self::assertSame(0, $r->skipped_images, 'said once, by the note, not again as skipped');
        self::assertSame(["2 pictures weren't in the file: import the .zip instead"], $r->notes);
    }

    public function testWebPicturesAreFetchedThroughTheFetcher(): void
    {
        $asked = [];
        $fetch = function (string $url) use (&$asked): ?string {
            $asked[] = $url;

            return str_contains($url, 'good') ? self::png() : null;
        };
        $html = '<p><img src="https://example.org/good.png"><img src="//example.org/good2.png"><img src="http://example.org/bad.png"></p>';
        $r    = Importer::convert($html, 'web.html', $fetch);

        self::assertSame(['https://example.org/good.png', 'https://example.org/good2.png', 'http://example.org/bad.png'], $asked);
        self::assertCount(2, $r->images);
        self::assertSame(1, $r->skipped_images);
    }

    public function testWithoutAFetcherWebPicturesAreSkipped(): void
    {
        $r = Importer::convert('<p>x<img src="https://example.org/a.png"></p>', 'web.html');

        self::assertSame(1, $r->skipped_images);
        self::assertStringNotContainsString('example.org', $r->html);
    }

    public function testAPathFromSomeoneElsesSiteRootIsSkipped(): void
    {
        $r = Importer::convert(self::zip(['p.html' => '<p>x<img src="/wp-content/a.png"></p>']), 'p.zip');

        self::assertSame(1, $r->skipped_images);
        self::assertSame([], $r->notes, 'not a missing file the .zip could have held');
    }

    public function testAWindows1252PageIsRead(): void
    {
        self::assertStringContainsString("caf\u{E9}", Importer::convert("<p>caf\xE9</p>", 'old.htm')->html);
    }

    public function testAZipNeedsExactlyOnePage(): void
    {
        foreach ([
            'none' => [['a.png' => self::png()], 'There is no web page (.html) in this .zip.'],
            'two'  => [['a.html' => '<p>a</p>', 'b.html' => '<p>b</p>'], 'This .zip holds more than one web page. Import them one at a time.'],
        ] as $case => [$entries, $message]) {
            try {
                Importer::convert(self::zip($entries), 'x.zip');
                self::fail("{$case}: not refused");
            } catch (ImportRefused $e) {
                self::assertSame($message, $e->getMessage(), $case);
            }
        }
    }

    public function testMacFolderLitterIsNotAPage(): void
    {
        $r = Importer::convert(self::zip(['p.html' => '<p>real</p>', '__MACOSX/._p.html' => 'junk', '.hidden.html' => 'x']), 'p.zip');

        self::assertStringContainsString('real', $r->html);
    }

    public function testSomethingThatIsNotAZipCannotBeRead(): void
    {
        $this->expectExceptionMessage("Couldn't read this file.");
        Importer::convert('not a zip', 'x.zip');
    }

    /** A page's own picture width (style px or a width attribute) is kept; a percentage is not a size. */
    public function testAPagesPictureWidthsAreKept(): void
    {
        $png  = 'data:image/png;base64,' . base64_encode(self::png());
        $html = '<p><img style="width: 312.5px; height: 100px" src="' . $png . '">'
            . '<img width="200" src="' . $png . '"><img style="width: 50%" src="' . $png . '"><img src="' . $png . '"></p>';
        $r = Importer::convert($html, 'p.html');

        self::assertSame([313, 200, null, null], array_map(static fn(array $i) => $i['width'] ?? null, $r->images));
    }
}
