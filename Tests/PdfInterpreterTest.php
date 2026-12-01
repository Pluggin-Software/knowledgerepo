<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use estuaries_modules\KnowledgeRepo\Importer;
use estuaries_modules\KnowledgeRepo\PdfReader;
use estuaries_modules\KnowledgeRepo\PdfText;
use PHPUnit\Framework\TestCase;
use estuaries_modules\KnowledgeRepo\Tests\Support\RawPdf;

/**
 * PDF import, read from PDFs written by hand (Knowledge Repo 3.14.0). dompdf
 * writes each run in its own BT … Td … Tj … ET, in reading order, with
 * simple fonts — the easy case. These are the PDFs real writers make: two
 * strings on one line (the second must start where the first ends), a
 * page-wide flip (Chrome, Google Docs, Pages), text inside a form, a picture
 * drawn after all the text, columns, running footers, encodings of pixels.
 */
final class PdfInterpreterTest extends TestCase
{
    private static function read(RawPdf $pdf): PdfReader
    {
        return new PdfReader($pdf->build());
    }

    /** A line of text at x, y (page space, y up) in Helvetica. */
    private static function text(string $text, float $x, float $y, float $size = 12): string
    {
        return "BT /F1 {$size} Tf {$x} {$y} Td (" . addcslashes($text, '()\\') . ") Tj ET\n";
    }

    public function testTwoStringsOnOneLineReadAsOneLine(): void
    {
        $pdf = (new RawPdf())->page("BT /F1 12 Tf 72 700 Td (Hello ) Tj (world) Tj 0 -14 Td (second line) Tj ET");

        self::assertSame('<p>Hello world second line</p>', self::read($pdf)->html());
    }

    /** Chrome and Google Docs flip the page with one cm and set their text upside down within it. */
    public function testAPageWideFlipIsFollowed(): void
    {
        $pdf = (new RawPdf())->page("1 0 0 -1 0 792 cm\nBT /F1 12 Tf 1 0 0 -1 72 92 Tm (Hello ) Tj (world) Tj 0 -14 Td (second line) Tj ET");

        self::assertSame('<p>Hello world second line</p>', self::read($pdf)->html());
    }

    public function testTextInsideAFormIsRead(): void
    {
        $pdf  = new RawPdf();
        $form = $pdf->stream(
            '/Type /XObject /Subtype /Form /BBox [0 0 612 792] /Resources << /Font << /F1 3 0 R >> >>',
            self::text('Inside a form', 72, 700)
        );
        $pdf->page("q /Fm0 Do Q\n", ['Fm0' => $form]);

        self::assertSame('<p>Inside a form</p>', self::read($pdf)->html());
    }

    /** Pages, Keynote and InDesign draw pictures after all the text: the picture goes where it stands. */
    public function testAPictureDrawnLastIsPlacedWhereItStands(): void
    {
        $pdf   = new RawPdf();
        $image = $pdf->image(2, 2, '/DeviceRGB', 8, str_repeat("\x10\x54\x60", 4));
        $pdf->page(
            self::text('The paragraph above the picture.', 72, 700)
            . self::text('The paragraph below the picture.', 72, 400)
            . "q 200 0 0 100 72 500 cm /Im0 Do Q\n",
            ['Im0' => $image]
        );

        self::assertSame(
            '<p>The paragraph above the picture.</p><p><img src="' . Importer::IMAGE_TOKEN . '0" alt=""></p><p>The paragraph below the picture.</p>',
            self::read($pdf)->html()
        );
    }

    /** Steps in a narrow column beside a screenshot: one item a step, not one a line; the picture in the last step. */
    public function testANarrowColumnBesideAPictureKeepsItsParagraphs(): void
    {
        $pdf   = new RawPdf();
        $image = $pdf->image(2, 2, '/DeviceRGB', 8, str_repeat("\x10\x54\x60", 4));
        $pdf->page(
            self::text('1.', 45, 700) . self::text('Open the settings page and', 60, 700)
            . self::text('find the account panel.', 60, 686)
            . self::text('2.', 45, 660) . self::text('Click the button marked', 60, 660)
            . self::text('Save, then wait a while.', 60, 646)
            . "q 260 0 0 120 300 600 cm /Im0 Do Q\n",
            ['Im0' => $image]
        );

        self::assertSame(
            '<ol><li>Open the settings page and find the account panel.</li><li>Click the button marked Save, then wait a while.'
            . '<p><img src="' . Importer::IMAGE_TOKEN . '0" alt=""></p></li></ol>',
            self::read($pdf)->html()
        );
    }

    public function testPageNumbersAndARunningFooterAreDropped(): void
    {
        $pdf = new RawPdf();
        foreach ([1, 2, 3] as $n) {
            $pdf->page(
                self::text("Body text of page {$n}, a sentence of its own.", 72, 700)
                . self::text((string) $n, 300, 30, 10)
                . self::text('Copyright 2026 Example Inc. All rights reserved.', 72, 15, 8)
            );
        }

        self::assertSame(
            '<p>Body text of page 1, a sentence of its own.</p><p>Body text of page 2, a sentence of its own.</p><p>Body text of page 3, a sentence of its own.</p>',
            self::read($pdf)->html()
        );
    }

    public function testRotatedTextIsSkippedNotSpelledOut(): void
    {
        $pdf = (new RawPdf())->page(
            self::text('Upright text that is read.', 72, 700)
            . "BT /F1 12 Tf 0 1 -1 0 40 300 Tm (SIDEWAYS) Tj ET\n"
        );

        self::assertSame('<p>Upright text that is read.</p>', self::read($pdf)->html());
    }

    /** A font that says nothing in its name, but whose descriptor says weight 700. */
    public function testBoldFromTheFontDescriptor(): void
    {
        $pdf  = new RawPdf();
        $desc = $pdf->add('<< /Type /FontDescriptor /FontName /ABCDEF+F7 /Flags 32 /FontWeight 700 /ItalicAngle 0 >>');
        $font = $pdf->add("<< /Type /Font /Subtype /Type1 /BaseFont /ABCDEF+F7 /Encoding /WinAnsiEncoding /FontDescriptor {$desc} 0 R >>");
        $pdf->page("BT /F1 12 Tf 72 700 Td (Plain and ) Tj /F7 12 Tf (heavy) Tj /F1 12 Tf ( words.) Tj ET", [], ['F7' => $font]);

        self::assertSame('<p>Plain and <strong>heavy</strong> words.</p>', self::read($pdf)->html());
    }

    public function testALinkAnnotationLinksItsText(): void
    {
        $pdf   = new RawPdf();
        $annot = $pdf->add('<< /Type /Annot /Subtype /Link /Rect [128 695 161 712] /A << /S /URI /URI (https://example.org/page) >> >>');
        $pdf->page("BT /F1 12 Tf 72 700 Td (Read the ) Tj 58 0 Td (guide) Tj 32 0 Td ( first.) Tj ET", [], [], "/Annots [{$annot} 0 R]");

        self::assertSame('<p>Read the <a href="https://example.org/page">guide</a> first.</p>', self::read($pdf)->html());
    }

    public function testLiteralStringsAreUnescaped(): void
    {
        $pdf = (new RawPdf())->page('BT /F1 12 Tf 72 700 Td (A \(bracketed\) word, \101\102C and a back\\\\slash) Tj ET');

        self::assertSame('<p>A (bracketed) word, ABC and a back\\slash</p>', self::read($pdf)->html());
    }

    /** An inline image's data may hold "EI" itself: only whitespace, EI, whitespace ends it. */
    public function testAnInlineImageIsSteppedOver(): void
    {
        $pdf = (new RawPdf())->page("q 10 0 0 10 72 600 cm BI /W 4 /H 1 /CS /G /BPC 8 ID EIx) EI Q\n" . self::text('After the inline image.', 72, 700));

        self::assertSame('<p>After the inline image.</p>', self::read($pdf)->html());
    }

    /** A name may spell a character as #xx: /F#31 is /F1. */
    public function testEscapedNamesAreDecoded(): void
    {
        $pdf = (new RawPdf())->page('BT /F#31 12 Tf 72 700 Td (Named with an escape.) Tj ET');

        self::assertSame('<p>Named with an escape.</p>', self::read($pdf)->html());
    }

    /** The ' and " operators move to the next line, " setting the spacing first. */
    public function testTheQuoteOperatorsShowOnTheNextLine(): void
    {
        $pdf = (new RawPdf())->page("BT /F1 12 Tf 14 TL 72 700 Td (first line of it) Tj (and the second) ' 0 0 (and the third.) \" ET");

        self::assertSame('<p>first line of it and the second and the third.</p>', self::read($pdf)->html());
    }

    /** A composite font (Identity-H, two bytes a code) read through its ToUnicode map, advanced by its /W widths. */
    public function testACompositeFontIsReadThroughItsMap(): void
    {
        $pdf  = new RawPdf();
        $cmap = $pdf->stream('', "/CIDInit /ProcSet findresource begin 12 dict begin begincmap /CMapName /X def\n1 begincodespacerange <0000> <FFFF> endcodespacerange\n2 beginbfchar <0001> <0048> <0002> <0069> endbfchar\nendcmap CMapName currentdict /CMap defineresource pop end end");
        $cid  = $pdf->add('<< /Type /Font /Subtype /CIDFontType2 /BaseFont /ABCDEF+Sans /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /DW 1000 /W [1 [600 300]] >>');
        $t0   = $pdf->add("<< /Type /Font /Subtype /Type0 /BaseFont /ABCDEF+Sans /Encoding /Identity-H /DescendantFonts [{$cid} 0 R] /ToUnicode {$cmap} 0 R >>");
        $pdf->page("BT /F2 12 Tf 72 700 Td <00010002> Tj /F1 12 Tf ( there) Tj ET", [], ['F2' => $t0]);

        self::assertSame('<p>Hi there</p>', self::read($pdf)->html());
    }

    /** A TJ adjustment wide enough is a space between words; a kerning one is not. */
    public function testATextArraysGapsAreSpacesOnlyWhenWide(): void
    {
        $pdf = (new RawPdf())->page('BT /F1 12 Tf 72 700 Td [(Hel) -20 (lo) -300 (world)] TJ ET');

        self::assertSame('<p>Hello world</p>', self::read($pdf)->html());
    }

    /** A page turned a quarter (/Rotate 90) reads upright. */
    public function testATurnedPageReadsUpright(): void
    {
        $pdf = (new RawPdf())->page('BT /F1 12 Tf 0 1 -1 0 300 100 Tm (Turned page) Tj ET', [], [], '/Rotate 90');

        self::assertSame('<p>Turned page</p>', self::read($pdf)->html());
    }

    /** Horizontal scaling (Tz) stretches the advance; a rise (Ts) stays on its line. */
    public function testScalingAndRiseKeepTheLine(): void
    {
        $pdf = (new RawPdf())->page('BT /F1 12 Tf 72 700 Td 150 Tz (Wide) Tj 100 Tz 4 Ts (2) Tj 0 Ts ( words) Tj ET');

        self::assertSame('<p>Wide2 words</p>', self::read($pdf)->html());
    }

    /** A picture drawn mirrored is stored the way it is seen. */
    public function testAMirroredPictureIsStoredAsSeen(): void
    {
        $pdf = new RawPdf();
        $gd  = self::one_picture_drawn($pdf, $pdf->image(2, 1, '/DeviceRGB', 8, "\xFF\x00\x00\x00\x00\xFF"), '-100 0 0 50 172 500');

        self::assertSame([0, 0, 255], self::rgb($gd, 0, 0), 'the blue right half is seen on the left');
        self::assertSame([255, 0, 0], self::rgb($gd, 1, 0));
    }

    private static function one_picture_drawn(RawPdf $pdf, int $image, string $cm): \GdImage
    {
        $pdf->page(self::text('A picture follows.', 72, 700) . "q {$cm} cm /Im0 Do Q\n", ['Im0' => $image]);
        $images = self::read($pdf)->images();
        self::assertCount(1, $images);

        return imagecreatefromstring($images[0]['bytes']);
    }

    public function testLigaturesAndAppleLigaturesAreSpelledOut(): void
    {
        self::assertSame('file flow', PdfText::visible("\u{FB01}le \u{F002}ow"));
    }

    /* ---------------------------------------------------------- pixels */

    private static function one_picture(RawPdf $pdf, int $image): \GdImage
    {
        $pdf->page(self::text('A picture follows.', 72, 700) . "q 100 0 0 100 72 500 cm /Im0 Do Q\n", ['Im0' => $image]);
        $images = self::read($pdf)->images();
        self::assertCount(1, $images);

        return imagecreatefromstring($images[0]['bytes']);
    }

    private static function rgb(\GdImage $gd, int $x, int $y): array
    {
        $c = imagecolorsforindex($gd, imagecolorat($gd, $x, $y));

        return [$c['red'], $c['green'], $c['blue']];
    }

    public function testCmykPixelsBecomeRgb(): void
    {
        $pdf = new RawPdf();
        $gd  = self::one_picture($pdf, $pdf->image(1, 1, '/DeviceCMYK', 8, "\xFF\x00\x00\x00"));

        self::assertSame([0, 255, 255], self::rgb($gd, 0, 0));
    }

    /** One-bit gray with /Decode [1 0], as scans are often stored: black and white the right way round. */
    public function testAnInvertedOneBitPictureIsTurnedBack(): void
    {
        $pdf = new RawPdf();
        $gd  = self::one_picture($pdf, $pdf->image(8, 1, '/DeviceGray', 1, "\xF0", '/Decode [1 0]'));

        self::assertSame([0, 0, 0], self::rgb($gd, 0, 0), 'a 1 sample, decoded inverted, is black');
        self::assertSame([255, 255, 255], self::rgb($gd, 7, 0));
    }

    public function testAJpegWithASoftMaskKeepsItsTransparency(): void
    {
        $img = imagecreatetruecolor(4, 4);
        imagefill($img, 0, 0, imagecolorallocate($img, 200, 30, 30));
        ob_start();
        imagejpeg($img, null, 95);
        $jpeg = (string) ob_get_clean();

        $pdf   = new RawPdf();
        $mask  = $pdf->image(4, 4, '/DeviceGray', 8, str_repeat("\x00\x00\xFF\xFF", 4));
        $image = $pdf->stream("/Type /XObject /Subtype /Image /Width 4 /Height 4 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /SMask {$mask} 0 R", $jpeg);
        $gd    = self::one_picture($pdf, $image);

        self::assertSame(127, (imagecolorat($gd, 0, 1) >> 24) & 0x7F, 'the masked half is clear');
        self::assertSame(0, (imagecolorat($gd, 3, 1) >> 24) & 0x7F, 'the other half is opaque');
    }

    public function testAPictureDrawnOnEveryPageIsKeptOnce(): void
    {
        $pdf  = new RawPdf();
        $logo = $pdf->image(2, 2, '/DeviceRGB', 8, str_repeat("\x10\x54\x60", 4));
        foreach ([1, 2, 3] as $n) {
            $pdf->page("q 60 0 0 30 500 750 cm /Im0 Do Q\n" . self::text("Page {$n} says something of its own here.", 72, 600), ['Im0' => $logo]);
        }
        $reader = self::read($pdf);

        self::assertCount(1, $reader->images());
        self::assertSame(1, substr_count($reader->html(), Importer::IMAGE_TOKEN), 'a running logo is shown once');
    }

    /** One picture drawn at two widths: stored once, each placement at its own width. */
    public function testEachPlacementKeepsItsOwnWidth(): void
    {
        $pdf = new RawPdf();
        $img = $pdf->image(2, 2, '/DeviceRGB', 8, str_repeat("\x10\x54\x60", 4));
        $pdf->page(
            self::text('Above the first.', 72, 740) . "q 300 0 0 100 72 600 cm /Im0 Do Q\n"
            . self::text('Above the second.', 72, 560) . "q 150 0 0 50 72 450 cm /Im0 Do Q\n",
            ['Im0' => $img]
        );
        $reader = self::read($pdf);

        self::assertCount(1, $reader->images());
        self::assertSame(400, $reader->images()[0]['width'], 'the picture: its first width, 300 pt');
        self::assertSame(
            '<p>Above the first.</p><p><img src="' . Importer::IMAGE_TOKEN . '0" alt=""></p>'
            . '<p>Above the second.</p><p><img src="' . Importer::IMAGE_TOKEN . '0" alt="" width="200"></p>',
            $reader->html()
        );
    }

    /** A rule drawn as a picture (a receipt's divider) is decoration, not a picture. */
    public function testARuleDrawnAsAPictureIsLeftOut(): void
    {
        $pdf = new RawPdf();
        $img = $pdf->image(2, 2, '/DeviceRGB', 8, str_repeat("\x10\x54\x60", 4));
        $pdf->page(self::text('Text.', 72, 700) . "q 500 0 0 3 72 600 cm /Im0 Do Q\nq 400 0 0 6 72 500 cm /Im0 Do Q\n", ['Im0' => $img]);
        $reader = self::read($pdf);

        self::assertSame('<p>Text.</p>', $reader->html());
        self::assertSame(0, $reader->skipped_pictures());
    }

    public function testAStencilMaskIsCountedNotKept(): void
    {
        $pdf   = new RawPdf();
        $image = $pdf->stream('/Type /XObject /Subtype /Image /Width 8 /Height 1 /ImageMask true /BitsPerComponent 1', "\xF0");
        $pdf->page(self::text('Text.', 72, 700) . "q 100 0 0 100 72 500 cm /Im0 Do Q\n", ['Im0' => $image]);
        $reader = self::read($pdf);

        self::assertSame([], $reader->images());
        self::assertSame(1, $reader->skipped_pictures());
    }
}
