<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use estuaries_modules\KnowledgeRepo\Importer;
use estuaries_modules\KnowledgeRepo\ImportRefused;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Importer (Knowledge Repo 3.14.0): a dropped file in, a title and HTML out.
 * Pure — no database and no Core — so every format is tested from bytes.
 */
final class ImporterTest extends TestCase
{
    private function refusal(string $bytes, string $name): string
    {
        try {
            Importer::convert($bytes, $name);
        } catch (ImportRefused $e) {
            return $e->getMessage();
        }
        self::fail("{$name} was not refused");
    }

    /** @return array<string, array{string, string}> */
    public static function titles(): array
    {
        return [
            'extension dropped'      => ['Budget memo FY27.docx', 'Budget memo FY27'],
            'underscores are spaces' => ['VPN_setup_guide.md', 'VPN setup guide'],
            'only the last dot'      => ['v2.1 notes.txt', 'v2.1 notes'],
            'nothing left'           => ['.txt', 'Imported file'],
        ];
    }

    #[DataProvider('titles')]
    public function testTheTitleIsTheFileName(string $name, string $title): void
    {
        self::assertSame($title, Importer::title_from_name($name));
    }

    /** A name that is not valid UTF-8 is no reason to refuse a readable document. */
    public function testANameThatIsNotUtf8FallsBackToImportedFile(): void
    {
        self::assertSame('Imported file', Importer::title_from_name("caf\xE9 notes.txt"));
        self::assertSame('Imported file', Importer::convert('Hello', "caf\xE9 notes.txt")->title);
    }

    public function testTextBecomesParagraphsAndStaysText(): void
    {
        $r = Importer::convert("First line\nsame paragraph\n\n<script>alert(1)</script> & more\n", 'notes.txt');

        self::assertSame('notes', $r->title);
        self::assertSame('<p>First line<br>same paragraph</p><p>&lt;script&gt;alert(1)&lt;/script&gt; &amp; more</p>', $r->html);
    }

    public function testTextThatIsNotUtf8IsReadAsWindows1252(): void
    {
        $r = Importer::convert("caf\xE9 \x93quoted\x94", 'old.txt');

        //Windows-1252's 0x93/0x94 are curly quotes; escapes so no editor straightens them
        self::assertSame("<p>caf\u{E9} \u{201C}quoted\u{201D}</p>", $r->html);
    }

    public function testAByteOrderMarkIsDropped(): void
    {
        self::assertSame('<p>Hi</p>', Importer::convert("\xEF\xBB\xBFHi", 'bom.txt')->html);
    }

    public function testMarkdownConvertsAndRawHtmlAndUnsafeLinksDoNot(): void
    {
        $r = Importer::convert("# VPN\n\n- one\n- **two**\n\n<script>x</script>\n\n[bad](javascript:alert(1))\n", 'VPN_setup.md');

        self::assertSame('VPN setup', $r->title);
        self::assertStringContainsString('<h1>VPN</h1>', $r->html);
        self::assertStringContainsString('<li><strong>two</strong></li>', $r->html);
        self::assertStringContainsString('&lt;script&gt;', $r->html);
        self::assertStringNotContainsString('javascript:', $r->html);
    }

    /** @return array<string, array{string, string}> */
    public static function refused(): array
    {
        return [
            'old Word' => ['x.doc', 'Old Word format. Open it in Word and save as .docx.'],
            'other'    => ['x.xlsx', "Can't import .xlsx files."],
            'none'     => ['README', "Can't import files without an extension."],
        ];
    }

    #[DataProvider('refused')]
    public function testFormatsNotTakenAreRefusedWithTheirMessage(string $name, string $message): void
    {
        self::assertSame($message, $this->refusal('anything', $name));
        self::assertSame($message, Importer::refusal_for(Importer::extension($name)));
    }

    public function testAnEmptyFileHasNothingToImport(): void
    {
        self::assertSame('Nothing in it to import.', $this->refusal("  \n\n ", 'blank.txt'));
        self::assertSame('Nothing in it to import.', $this->refusal('', 'blank.md'));
    }

    public function testTooBigIsRefusedBeforeAnythingIsRead(): void
    {
        $message = $this->refusal(str_repeat('a', Importer::MAX_BYTES + 1), 'big.txt');

        self::assertStringStartsWith('Too big (', $message);
    }

    /** PHP drops an oversized upload before it can report a size: 0 means unknown, not "0 MB". */
    public function testTooBigWithNoKnownSizeNamesOnlyTheLimit(): void
    {
        self::assertStringStartsWith('Too big (the limit is', Importer::too_big(0));
    }

    public function testIniSizesAreRead(): void
    {
        self::assertSame(8 * 1024 * 1024, Importer::ini_bytes('8M'));
        self::assertSame(2 * 1024 * 1024 * 1024, Importer::ini_bytes('2G'));
        self::assertSame(512 * 1024, Importer::ini_bytes('512k'));
        self::assertSame(PHP_INT_MAX, Importer::ini_bytes('0'));
        self::assertLessThanOrEqual(Importer::MAX_BYTES, Importer::max_bytes());
    }

    private static string $dir;

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/krepo-import-' . bin2hex(random_bytes(4));
        mkdir(self::$dir);

        $was = \PhpOffice\PhpWord\Settings::isOutputEscapingEnabled();
        \PhpOffice\PhpWord\Settings::setOutputEscapingEnabled(true);
        set_error_handler(static fn(): bool => true);
        try {
            $w = new \PhpOffice\PhpWord\PhpWord();
            $w->addTitleStyle(1, ['bold' => true, 'size' => 16]);
            $s = $w->addSection();
            $s->addTitle('Printer setup', 1);
            $run = $s->addTextRun();
            $run->addText('Plain and ');
            $run->addText('bold', ['bold' => true]);
            $run->addText(' & <tags>.');
            $s->addListItem('First step', 0);
            $s->addListItem('Second step', 0);
            $table = $s->addTable();
            $table->addRow();
            $table->addCell(2000)->addText('Model');
            $table->addCell(2000)->addText('Room');

            $img = imagecreatetruecolor(4, 4);
            ob_start();
            imagepng($img);
            file_put_contents(self::$dir . '/p.png', (string) ob_get_clean());
            $s->addImage(self::$dir . '/p.png', ['width' => 40]);

            foreach (['Word2007' => 'docx', 'ODText' => 'odt', 'RTF' => 'rtf'] as $writer => $ext) {
                \PhpOffice\PhpWord\IOFactory::createWriter($w, $writer)->save(self::$dir . "/sample.{$ext}");
            }
        } finally {
            restore_error_handler();
            \PhpOffice\PhpWord\Settings::setOutputEscapingEnabled($was);
        }
    }

    public static function tearDownAfterClass(): void
    {
        array_map('unlink', glob(self::$dir . '/*') ?: []);
        rmdir(self::$dir);
    }

    private static function fixture(string $ext): string
    {
        return (string) file_get_contents(self::$dir . "/sample.{$ext}");
    }

    public function testWordKeepsHeadingsListsTablesAndPictures(): void
    {
        $r = Importer::convert(self::fixture('docx'), 'Printer_setup.docx');

        self::assertSame('Printer setup', $r->title);
        self::assertStringContainsString('<h1>Printer setup</h1>', $r->html);
        self::assertStringContainsString('&amp; &lt;tags&gt;.', $r->html, 'escaped once, never twice');
        self::assertStringNotContainsString('&amp;amp;', $r->html);
        self::assertMatchesRegularExpression('~<ul><li>First step</li><li>Second step</li></ul>~', $r->html);
        self::assertStringContainsString('<td>', $r->html);
        self::assertCount(1, $r->images);
        self::assertSame('image/png', $r->images[0]['mime']);
        self::assertSame('png', $r->images[0]['ext']);
        self::assertStringContainsString('src="krepo-import-img:0"', $r->html);
        self::assertStringNotContainsString('base64', $r->html);
    }

    /**
     * A list item with a bold phrase or a superscript in it is one line.
     * PhpWord's HTML writer gives every styled piece of a list item its own
     * <p> (it only keeps TextRun pieces inline), which broke the line around
     * each bold phrase and put a footnote-style "1" on a line of its own.
     */
    public function testAListItemWithStyledTextStaysOneLine(): void
    {
        $was = \PhpOffice\PhpWord\Settings::isOutputEscapingEnabled();
        \PhpOffice\PhpWord\Settings::setOutputEscapingEnabled(true);
        set_error_handler(static fn(): bool => true);
        try {
            $w    = new \PhpOffice\PhpWord\PhpWord();
            $item = $w->addSection()->addListItemRun(0);
            $item->addText('Deliver ');
            $item->addText('written recommendations', ['bold' => true]);
            $item->addText('1', ['superScript' => true]);
            $item->addText(' about the site.');
            \PhpOffice\PhpWord\IOFactory::createWriter($w, 'Word2007')->save(self::$dir . '/styled-item.docx');
        } finally {
            restore_error_handler();
            \PhpOffice\PhpWord\Settings::setOutputEscapingEnabled($was);
        }

        $html = Importer::convert((string) file_get_contents(self::$dir . '/styled-item.docx'), 'a.docx')->html;

        self::assertSame(
            '<ul><li>Deliver <span style="font-weight: bold;">written recommendations</span>'
            . '<span style="vertical-align: super;">1</span> about the site.</li></ul>',
            $html
        );
    }

    /**
     * A picture keeps the width it is shown at in Word: the drawing's extent
     * (EMU, 9525 a pixel), not the picture's own pixel size, which is what
     * PhpWord's HTML writer gives (601px for a picture shown at 235).
     */
    public function testWordPicturesKeepTheirShownWidth(): void
    {
        $r = Importer::convert(self::fixture('docx'), 'a.docx');

        //the fixture's picture is a VML shape 40pt wide: 53px
        self::assertSame(53, $r->images[0]['width'] ?? null);
    }

    public function testOpenDocumentKeepsItsHeadingAndText(): void
    {
        $r = Importer::convert(self::fixture('odt'), 'sample.odt');

        self::assertStringContainsString('<h1>Printer setup</h1>', $r->html);
        self::assertStringContainsString('Plain and', $r->html);
    }

    public function testRtfKeepsItsText(): void
    {
        $r = Importer::convert(self::fixture('rtf'), 'sample.rtf');

        self::assertStringContainsString('Printer setup', $r->html);
        self::assertStringContainsString('First step', $r->html);
    }

    public function testTheExportSettingIsPutBack(): void
    {
        \PhpOffice\PhpWord\Settings::setOutputEscapingEnabled(true);
        Importer::convert(self::fixture('docx'), 'a.docx');

        self::assertTrue(\PhpOffice\PhpWord\Settings::isOutputEscapingEnabled());
    }

    /** @return array<string, array{string, string}> */
    public static function mislabelled(): array
    {
        return [
            'a docx called rtf'  => ['docx', 'x.rtf'],
            'an rtf called docx' => ['rtf', 'x.docx'],
            'a docx called odt'  => ['docx', 'x.odt'],
        ];
    }

    #[DataProvider('mislabelled')]
    public function testTheContentMustMatchTheExtension(string $really, string $name): void
    {
        self::assertSame("Couldn't read this file.", $this->refusal(self::fixture($really), $name));
    }

    public function testACorruptDocumentCannotBeRead(): void
    {
        self::assertSame("Couldn't read this file.", $this->refusal("PK\x03\x04 not really a zip", 'broken.docx'));
    }

    /* ------------------------------------------------------------- email */

    private const EML = <<<'EML'
From: Annalise Kenney <ak@example.org>
To: Staff <staff@example.org>
Date: Mon, 2 Nov 2026 09:15:00 -0500
Subject: Fwd: RE: Updated Mental Health Care Resources
MIME-Version: 1.0
Content-Type: multipart/mixed; boundary="MIX"

--MIX
Content-Type: multipart/related; boundary="REL"

--REL
Content-Type: multipart/alternative; boundary="ALT"

--ALT
Content-Type: text/plain; charset=utf-8

Hello all, see below.

--ALT
Content-Type: text/html; charset=utf-8
Content-Transfer-Encoding: quoted-printable

<html><head><style>p{color:red}</style></head><body><p>Hello all, see <b>below</b>.</p><p><img src=3D"cid:logo1"></p></body></html>
--ALT--
--REL
Content-Type: image/png
Content-ID: <logo1>
Content-Transfer-Encoding: base64
Content-Disposition: inline; filename="logo.png"

iVBORw0KGgoAAAANSUhEUgAAAAQAAAAECAIAAAAmkwkpAAAAEElEQVR4nGNgGAWjYBQMBAAEBAABVpRGbwAAAABJRU5ErkJggg==
--REL--
--MIX
Content-Type: application/pdf; name="Benefits.pdf"
Content-Disposition: attachment; filename="Benefits.pdf"
Content-Transfer-Encoding: base64

JVBERi0xLjQK
--MIX--
EML;

    public function testAnEmailTakesItsSubjectAndSaysWhoSentIt(): void
    {
        $r = Importer::convert(str_replace("\n", "\r\n", self::EML), 'message.eml');

        self::assertSame('Updated Mental Health Care Resources', $r->title, 'Fwd:/RE: removed');
        self::assertStringContainsString('<strong>From:</strong> Annalise Kenney &lt;ak@example.org&gt;', $r->html);
        self::assertStringContainsString('<strong>Date:</strong> 2 Nov 2026', $r->html);
        self::assertStringContainsString('<strong>To:</strong> Staff &lt;staff@example.org&gt;', $r->html);
        self::assertStringContainsString('<p>Hello all, see <b>below</b>.</p>', $r->html, 'the HTML part, not the text');
        self::assertStringNotContainsString('color:red', $r->html, 'nothing from <head>');
        self::assertCount(1, $r->images);
        self::assertStringContainsString('src="krepo-import-img:0"', $r->html);
        self::assertSame(['Benefits.pdf'], $r->attachments);
        self::assertStringContainsString('Attachments (not imported):</strong> Benefits.pdf', $r->html);
    }

    public function testAPlainTextEmailIsTreatedAsText(): void
    {
        $eml = "From: a@b.org\r\nSubject: Note\r\nContent-Type: text/plain\r\n\r\nLine one\r\n\r\n<b>not bold</b>\r\n";
        $r   = Importer::convert($eml, 'x.eml');

        self::assertSame('Note', $r->title);
        self::assertStringContainsString('<p>&lt;b&gt;not bold&lt;/b&gt;</p>', $r->html);
    }

    public function testAnEmailWithNoSubjectIsNamedAfterItsFile(): void
    {
        self::assertSame('Weekly note', Importer::convert("From: a@b.org\r\n\r\nHi\r\n", 'Weekly note.eml')->title);
    }

    public function testSomethingThatIsNotAnEmailCannotBeRead(): void
    {
        self::assertSame("Couldn't read this file.", $this->refusal('not an email at all', 'x.eml'));
    }

    /* ------------------------------------------------ final review fixes */

    private static ?string $noisy = null;

    /** A PNG that will not compress small: 900x900 of noise, well over 1 MB. */
    private static function noisy_png(): string
    {
        if (self::$noisy === null) {
            $img = imagecreatetruecolor(900, 900);
            for ($y = 0; $y < 900; $y++) {
                for ($x = 0; $x < 900; $x++) {
                    imagesetpixel($img, $x, $y, mt_rand(0, 0xFFFFFF));
                }
            }
            ob_start();
            imagepng($img, null, 0);
            self::$noisy = (string) ob_get_clean();
        }

        return self::$noisy;
    }

    private static function eml_html(string $body, string $headers = '', string $from = 'a@b.org'): string
    {
        return "From: {$from}\r\nSubject: Pictures\r\n{$headers}MIME-Version: 1.0\r\nContent-Type: text/html; charset=utf-8\r\n\r\n"
            . "<html><body>{$body}</body></html>\r\n";
    }

    public function testABigPictureInAWordFileComesOutAsOnePictureWithItsText(): void
    {
        $png = self::noisy_png();
        self::assertGreaterThan(1024 * 1024, strlen($png));
        file_put_contents(self::$dir . '/big.png', $png);

        $was = \PhpOffice\PhpWord\Settings::isOutputEscapingEnabled();
        \PhpOffice\PhpWord\Settings::setOutputEscapingEnabled(true);
        set_error_handler(static fn(): bool => true);
        try {
            $w = new \PhpOffice\PhpWord\PhpWord();
            $s = $w->addSection();
            $s->addText('Before the photo');
            $s->addImage(self::$dir . '/big.png', ['width' => 200]);
            $s->addText('After the photo');
            \PhpOffice\PhpWord\IOFactory::createWriter($w, 'Word2007')->save(self::$dir . '/big.docx');
        } finally {
            restore_error_handler();
            \PhpOffice\PhpWord\Settings::setOutputEscapingEnabled($was);
        }

        $r = Importer::convert((string) file_get_contents(self::$dir . '/big.docx'), 'Photo.docx');

        self::assertCount(1, $r->images);
        self::assertSame('image/png', $r->images[0]['mime']);
        self::assertStringContainsString('Before the photo', $r->html);
        self::assertStringContainsString('After the photo', $r->html);
        self::assertStringContainsString('src="krepo-import-img:0"', $r->html);
    }

    public function testABigInlinePictureInAnEmailKeepsTheBody(): void
    {
        $src = 'data:image/png;base64,' . base64_encode(self::noisy_png());
        $r   = Importer::convert(self::eml_html('<p>Above it</p><p><img alt="x" src="' . $src . '"></p><p>Below it</p>'), 'x.eml');

        self::assertCount(1, $r->images);
        self::assertStringContainsString('Above it', $r->html);
        self::assertStringContainsString('Below it', $r->html);
        self::assertStringNotContainsString('base64', $r->html);
    }

    public function testUnquotedPictureAddressesAreLiftedOrDropped(): void
    {
        $png = base64_encode((string) file_get_contents(self::$dir . '/p.png'));
        $r   = Importer::convert(self::eml_html(
            '<p>Hi</p><img src=https://tracker.example/p.gif width=1><img src=data:image/png;base64,' . $png . '>'
        ), 'x.eml');

        self::assertStringNotContainsString('https://tracker', $r->html);
        self::assertStringNotContainsString('base64', $r->html);
        self::assertCount(1, $r->images);
        self::assertSame(1, $r->skipped_images);
    }

    public function testAnyPictureLeftWithoutAStoredAddressIsDropped(): void
    {
        $r = Importer::convert(self::eml_html('<p>Hi</p><img data-x="1" srcset="https://tracker.example/p.gif 1x">'), 'x.eml');

        self::assertStringNotContainsString('<img', $r->html);
        self::assertStringNotContainsString('tracker', $r->html);
    }

    public function testAWebpPictureIsKeptAsAPng(): void
    {
        if (!function_exists('imagewebp')) {
            self::markTestSkipped('GD here has no WebP');
        }
        $img = imagecreatetruecolor(4, 4);
        ob_start();
        imagewebp($img);
        $webp = (string) ob_get_clean();

        $r = Importer::convert(self::eml_html('<p>Hi</p><img src="data:image/webp;base64,' . base64_encode($webp) . '">'), 'x.eml');

        self::assertCount(1, $r->images);
        self::assertSame('image/png', $r->images[0]['mime']);
        self::assertSame('png', $r->images[0]['ext']);
        self::assertSame('image/png', getimagesizefromstring($r->images[0]['bytes'])['mime']);
    }

    public function testAnEncodedSenderNameIsDecoded(): void
    {
        $r = Importer::convert(self::eml_html('<p>Hi</p>', "To: =?UTF-8?Q?Ren=C3=A9e?= <r@x.org>, b@x.org\r\n", '=?UTF-8?Q?Jos=C3=A9_P=C3=A9rez?= <jp@x.org>'), 'x.eml');

        self::assertStringContainsString("<strong>From:</strong> Jos\u{E9} P\u{E9}rez &lt;jp@x.org&gt;", $r->html);
        self::assertStringContainsString("<strong>To:</strong> Ren\u{E9}e &lt;r@x.org&gt;, b@x.org", $r->html);
        self::assertStringNotContainsString('=?UTF-8?', $r->html);
    }

    public function testLongTitlesLeaveRoomForANumber(): void
    {
        self::assertSame(244, mb_strlen(Importer::title_from_name(str_repeat('a', 300) . '.txt')));

        $r = Importer::convert("From: a@b.org\r\nSubject: " . str_repeat('b', 300) . "\r\n\r\nHi\r\n", 'x.eml');
        self::assertSame(244, mb_strlen($r->title));
    }

    public function testADocumentThatUnpacksTooLargeIsRefused(): void
    {
        $tmp = self::$dir . '/bomb.docx';
        copy(self::$dir . '/sample.docx', $tmp);
        $zip = new \ZipArchive();
        $zip->open($tmp);
        $zip->addFromString('padding.bin', 'x');
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        unlink($tmp);

        //claim, in the central directory, that padding.bin unpacks to 200 MB
        $at = 0;
        while (($at = strpos($bytes, "PK\x01\x02", $at)) !== false) {
            if (substr($bytes, $at + 46, 11) === 'padding.bin') {
                $bytes = substr_replace($bytes, pack('V', 200 * 1024 * 1024), $at + 24, 4);
                break;
            }
            $at += 4;
        }
        self::assertNotFalse($at, 'padding.bin found in the central directory');

        $log = self::$dir . '/error.log';
        $was = ini_set('error_log', $log);
        try {
            self::assertSame("Couldn't read this file.", $this->refusal($bytes, 'bomb.docx'));
        } finally {
            ini_set('error_log', (string) $was);
        }
        self::assertStringContainsString('would unpack to over', (string) file_get_contents($log));
    }
}

