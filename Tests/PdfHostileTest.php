<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use estuaries_modules\KnowledgeRepo\ImportRefused;
use estuaries_modules\KnowledgeRepo\Importer;
use estuaries_modules\KnowledgeRepo\PdfLayout;
use estuaries_modules\KnowledgeRepo\PdfReader;
use estuaries_modules\KnowledgeRepo\PdfText;
use PHPUnit\Framework\TestCase;
use estuaries_modules\KnowledgeRepo\Tests\Support\RawPdf;

/**
 * PDFs built to hurt (Knowledge Repo 3.14.0). An import is an upload from
 * anyone signed in, and running out of memory is a fatal no catch can hold,
 * so each of these must finish quickly, in bounded memory, and say what it
 * could. The bounds are generous, so a slow machine does not fail them; a
 * regression costs seconds or hundreds of megabytes, not a few percent.
 */
final class PdfHostileTest extends TestCase
{
    private float $started;

    protected function setUp(): void
    {
        memory_reset_peak_usage();
        $this->started = microtime(true);
    }

    /** Read it, within $seconds and $megabytes more than before. */
    private function read(RawPdf $pdf, float $seconds = 3.0, int $megabytes = 96): PdfReader
    {
        $bytes  = $pdf->build();
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $start  = microtime(true);
        $reader = new PdfReader($bytes);
        $html   = $reader->html();

        self::assertLessThan($seconds, microtime(true) - $start, 'it finishes in time');
        self::assertLessThan($megabytes * 1024 * 1024, memory_get_peak_usage() - $before, 'it stays in bounded memory');
        self::assertIsString($html);

        return $reader;
    }

    private static function line(string $text, float $y = 700): string
    {
        return "BT /F1 12 Tf 72 {$y} Td ({$text}) Tj ET\n";
    }

    /* ------------------------------------------- the interpreter's budget */

    /** A form that draws itself twenty times (with no resources, its name finds itself). */
    public function testAFormThatDrawsItselfIsNotFollowedForever(): void
    {
        $pdf  = new RawPdf();
        $form = $pdf->stream('/Type /XObject /Subtype /Form /BBox [0 0 10 10]', str_repeat("/Fm Do\n", 20) . "BT /F1 1 Tf (x) Tj ET\n");
        $pdf->page(self::line('Still read.') . "/Fm Do\n", ['Fm' => $form]);

        self::assertStringContainsString('Still read.', $this->read($pdf)->html());
    }

    /** Twenty copies of a form, each drawing the next level: re-entry is refused, fan-out is budgeted. */
    public function testAWideTreeOfFormsIsBudgeted(): void
    {
        $pdf   = new RawPdf();
        $inner = $pdf->stream('/Type /XObject /Subtype /Form /BBox [0 0 10 10] /Resources << /Font << /F1 3 0 R >> >>', "BT /F1 1 Tf (x) Tj ET\n");
        $level = $inner;
        for ($i = 0; $i < 6; $i++) {
            $level = $pdf->stream("/Type /XObject /Subtype /Form /BBox [0 0 10 10] /Resources << /XObject << /A {$level} 0 R >> /Font << /F1 3 0 R >> >>", str_repeat("/A Do\n", 20));
        }
        $pdf->page(self::line('Still read.') . "/Top Do\n", ['Top' => $level]);
        $reader = $this->read($pdf, 5.0, 160);

        self::assertStringContainsString('Still read.', $reader->html());
        self::assertNotSame([], $reader->notes(), 'the author is told the PDF was cut short');
    }

    /** Millions of operands with no operator, deflated to a few kilobytes. */
    public function testAFloodOfOperandsIsDropped(): void
    {
        $pdf = (new RawPdf())->page(str_repeat('1 ', 1_000_000) . self::line('After the flood.'), [], [], '', true);

        self::assertStringContainsString('After the flood.', $this->read($pdf)->html());
    }

    public function testAHugeTextArrayIsCapped(): void
    {
        $pdf = (new RawPdf())->page('BT /F1 12 Tf 72 700 Td [' . str_repeat('(a) -50 ', 1_000_000) . "] TJ ET\n" . self::line('After it.', 600), [], [], '', true);

        self::assertStringContainsString('After it.', $this->read($pdf, 5.0)->html());
    }

    public function testDeeplyNestedArraysAreCapped(): void
    {
        $pdf = (new RawPdf())->page(str_repeat('[', 1_000_000) . " TJ\n" . self::line('Still read.'), [], [], '', true);

        self::assertStringContainsString('Still read.', $this->read($pdf)->html());
    }

    /** Arrays of 9,999 numbers each, a thousand of them, and never an operator: what is held is counted at every depth. */
    public function testOperandsInsideArraysAreCountedToo(): void
    {
        $arr = '[' . str_repeat('1 ', 9999) . '] ';
        $pdf = (new RawPdf())->page(str_repeat($arr, 1000) . self::line('After the arrays.'), [], [], '', true);

        $reader = $this->read($pdf, 6.0, 128);
        self::assertNotSame([], $reader->notes(), 'the author is told the PDF was cut short');
    }

    /** The same with dictionaries. */
    public function testOperandsInsideDictionariesAreCountedToo(): void
    {
        $dict = '<<' . str_repeat('/a 1 ', 4999) . '>> ';
        $pdf  = (new RawPdf())->page(str_repeat($dict, 1000) . self::line('After the dictionaries.'), [], [], '', true);

        $this->read($pdf, 6.0, 128);
        $this->addToAssertionCount(1);
    }

    /** Arrays thirty deep, over and over, a number at every level. */
    public function testDeepArraysOverAndOverAreBounded(): void
    {
        $unit = str_repeat('[1 ', 31) . str_repeat('] ', 31);
        $pdf  = (new RawPdf())->page(str_repeat($unit, 100_000) . self::line('After them.'), [], [], '', true);

        $this->read($pdf, 6.0, 128);
        $this->addToAssertionCount(1);
    }

    /**
     * Distinct forms twenty wide and four deep, the leaf holding 64 KB of
     * numbers: 160,000 drawings of it are asked for. Operators are budgeted,
     * and now so is everything read to find them.
     */
    public function testAFanOfFormsWithLongDrawingsIsBudgeted(): void
    {
        $pdf  = new RawPdf();
        $prev = $pdf->stream('/Type /XObject /Subtype /Form /BBox [0 0 10 10] /Filter /FlateDecode', (string) gzcompress(str_repeat('1 ', 64 * 512) . "BT /F1 12 Tf 72 700 Td (leaf) Tj ET\n"));
        for ($d = 0; $d < 4; $d++) {
            $prev = $pdf->stream("/Type /XObject /Subtype /Form /BBox [0 0 10 10] /Resources << /XObject << /L {$prev} 0 R >> /Font << /F1 3 0 R >> >>", str_repeat("/L Do\n", 20));
        }
        $pdf->page(self::line('First.', 750) . str_repeat("/T Do\n", 20), ['T' => $prev]);
        $reader = $this->read($pdf, 6.0, 128);

        self::assertStringContainsString('First.', $reader->html());
        self::assertNotSame([], $reader->notes());
    }

    /** The same fan, the leaf showing one 64 KB string: text has a budget of its own. */
    public function testAFanOfFormsWithLongStringsIsBudgeted(): void
    {
        $pdf  = new RawPdf();
        $prev = $pdf->stream('/Type /XObject /Subtype /Form /BBox [0 0 10 10] /Filter /FlateDecode', (string) gzcompress('BT /F1 12 Tf 72 700 Td (' . str_repeat('A', 64 * 1024) . ") Tj ET\n"));
        for ($d = 0; $d < 4; $d++) {
            $prev = $pdf->stream("/Type /XObject /Subtype /Form /BBox [0 0 10 10] /Resources << /XObject << /L {$prev} 0 R >> /Font << /F1 3 0 R >> >>", str_repeat("/L Do\n", 20));
        }
        $pdf->page(self::line('First.', 750) . str_repeat("/T Do\n", 20), ['T' => $prev]);
        $reader = $this->read($pdf, 6.0, 192);

        self::assertStringContainsString('First.', $reader->html());
        self::assertNotSame([], $reader->notes());
    }

    /**
     * Seven forms, each drawing the next before 9 million tokens of its own:
     * the token budget is the document's while forms nest too, not each
     * drawing's own (a form read inside another started with the whole of it).
     */
    public function testTheTokenBudgetHoldsWhileFormsNest(): void
    {
        $pdf  = new RawPdf();
        $prev = null;
        for ($d = 0; $d < 7; $d++) {
            $body = ($prev !== null ? "/L Do\n" : '') . str_repeat('[', 9 * 1024 * 1024 - 64);
            $res  = $prev !== null ? "/Resources << /XObject << /L {$prev} 0 R >> >>" : '';
            $prev = $pdf->stream("/Type /XObject /Subtype /Form /BBox [0 0 10 10] {$res} /Filter /FlateDecode", (string) gzcompress($body));
        }
        $pdf->page(self::line('First.', 750) . "/T Do\n", ['T' => $prev]);
        $reader = $this->read($pdf, 6.0, 192);

        self::assertStringContainsString('First.', $reader->html());
        self::assertNotSame([], $reader->notes());

        //and what was spent: the document's budget, not seven of them
        $config = new \Smalot\PdfParser\Config();
        $doc    = (new \Smalot\PdfParser\Parser([], $config))->parseContent($pdf->build());
        PdfText::reset();
        new PdfText($doc->getPages()[0]);
        self::assertLessThanOrEqual(8_000_000, PdfText::spent()['tokens']);
        PdfText::reset();
    }

    /** Three hundred composite fonts, each with widths for all 65,536 codes: the document's widths have a budget. */
    public function testManyFontsWithFullWidthsAreBudgeted(): void
    {
        $pdf   = new RawPdf();
        $fonts = [];
        $draw  = '';
        for ($i = 0; $i < 300; $i++) {
            $cid           = $pdf->add("<< /Type /Font /Subtype /CIDFontType2 /BaseFont /X{$i} /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /W [0 65535 500] >>");
            $fonts["G{$i}"] = $pdf->add("<< /Type /Font /Subtype /Type0 /BaseFont /X{$i} /Encoding /Identity-H /DescendantFonts [{$cid} 0 R] >>");
            $draw          .= "BT /G{$i} 12 Tf 72 700 Td <0041> Tj ET\n";
        }
        $pdf->page($draw . self::line('The end.', 600), [], $fonts);

        self::assertStringContainsString('The end.', $this->read($pdf, 6.0, 128)->html());
    }

    /** One picture drawn a million times. */
    public function testAMillionDrawsOfOnePictureAreCapped(): void
    {
        $pdf = new RawPdf();
        $img = $pdf->image(1, 1, '/DeviceGray', 8, "\x80");
        $pdf->page(self::line('Text first.') . str_repeat("q 10 0 0 10 0 0 cm /Im Do Q\n", 1_000_000), ['Im' => $img], [], '', true);

        self::assertStringContainsString('Text first.', $this->read($pdf, 6.0)->html());
    }

    /** A composite font whose /W claims codes in the millions: one table of 65,536 at most. */
    public function testAFontsWidthsCoverNoMoreThanItsCodes(): void
    {
        $pdf = new RawPdf();
        $w   = '';
        for ($i = 0; $i < 400; $i++) {
            $w .= ($i * 65536) . ' ' . ($i * 65536 + 65535) . ' 500 ';
        }
        $cid = $pdf->add("<< /Type /Font /Subtype /CIDFontType2 /BaseFont /X /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /W [ {$w} ] >>");
        $t0  = $pdf->add("<< /Type /Font /Subtype /Type0 /BaseFont /X /Encoding /Identity-H /DescendantFonts [{$cid} 0 R] >>");
        $pdf->page("BT /F2 12 Tf 72 700 Td <00410042> Tj ET\n" . self::line('Plain text.', 600), [], ['F2' => $t0]);

        self::assertStringContainsString('Plain text.', $this->read($pdf, 3.0, 64)->html());
    }

    /** Numbers past float range (1e308 sizes, 1e400 in a matrix) spoil only their own text. */
    public function testOutOfRangeNumbersSpoilOnlyTheirOwnText(): void
    {
        $pdf = (new RawPdf())->page(
            "q 1e308 0 0 1e308 0 0 cm BT /F1 1e308 Tf 1e308 1e308 Td (hello) Tj ET Q\n"
            . "BT /F1 12 Tf 1e400 0 0 1 0 0 Tm (world) Tj ET\n"
            . self::line('The rest imports.')
        );

        self::assertStringContainsString('The rest imports.', $this->read($pdf)->html());
    }

    public function testBidiControlsAreStripped(): void
    {
        $pdf = (new RawPdf())->page(self::line("plain \xE2\x80\xAEreversed\xE2\x80\xAC text"));

        self::assertStringNotContainsString("\u{202E}", $this->read($pdf)->html());
    }

    /* ------------------------------------------------------------ links */

    public function testALinksAddressIsEscaped(): void
    {
        $pdf = (new RawPdf())->page(self::line('click here'), [], [], '/Annots [<< /Type /Annot /Subtype /Link /Rect [70 690 200 715] /A << /S /URI /URI (https://x.org/"><script>alert\(1\)</script>) >> >>]');
        $html = $this->read($pdf)->html();

        self::assertStringNotContainsString('<script', $html);
        self::assertStringContainsString('href="https://x.org/&quot;&gt;&lt;script&gt;', $html);
    }

    public function testAJavascriptLinkIsNoLink(): void
    {
        $pdf = (new RawPdf())->page(self::line('click here'), [], [], '/Annots [<< /Type /Annot /Subtype /Link /Rect [70 690 200 715] /A << /S /URI /URI (javascript:alert\(1\)) >> >>]');

        self::assertSame('<p>click here</p>', $this->read($pdf)->html());
    }

    /* ---------------------------------------------------------- pictures */

    /** A JPEG claiming 30000 × 30000 with a soft mask is not handed to GD (whose memory no limit counts). */
    public function testAHugeJpegIsNotDecoded(): void
    {
        $g = imagecreatetruecolor(8, 8);
        ob_start();
        imagejpeg($g);
        $jpeg = (string) ob_get_clean();
        $sof  = strpos($jpeg, "\xFF\xC0");
        $jpeg = substr_replace($jpeg, pack('n', 30000) . pack('n', 30000), $sof + 5, 4);

        $pdf  = new RawPdf();
        $mask = $pdf->image(1, 1, '/DeviceGray', 8, "\xFF");
        $img  = $pdf->stream("/Type /XObject /Subtype /Image /Width 30000 /Height 30000 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /SMask {$mask} 0 R", $jpeg);
        $pdf->page(self::line('Text.') . "q -100 0 0 100 100 0 cm /Im Do Q\n", ['Im' => $img]);
        $reader = $this->read($pdf, 1.0);

        self::assertSame([], $reader->images());
        self::assertSame(1, $reader->skipped_pictures());
    }

    /**
     * Thirty distinct 2000 × 2000 JPEGs, each with a soft mask: transparency
     * is laid on a pixel at a time, so a document has a budget for it; past
     * it the pictures are kept without, and the author told.
     */
    public function testTransparencyHasADocumentBudget(): void
    {
        $pdf  = new RawPdf();
        $mask = $pdf->image(1, 1, '/DeviceGray', 8, "\xFF");
        $x    = [];
        $draw = '';
        for ($i = 0; $i < 30; $i++) {
            $g = imagecreatetruecolor(2000, 2000);
            imagefill($g, 0, 0, $i * 5000);
            ob_start();
            imagejpeg($g, null, 50);
            $x["I{$i}"] = $pdf->stream("/Type /XObject /Subtype /Image /Width 2000 /Height 2000 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /SMask {$mask} 0 R", (string) ob_get_clean());
            $draw      .= "q 100 0 0 100 0 " . (20 * $i) . " cm /I{$i} Do Q\n";
        }
        $pdf->page(self::line('Text.') . $draw, $x);
        $reader = $this->read($pdf, 6.0, 192);

        self::assertCount(30, $reader->images(), 'every picture is kept');
        self::assertContains('transparency was left off some pictures: there were too many to apply it to', $reader->notes());
    }

    /* ------------------------------------------------------------ layout */

    /** One paragraph of forty thousand lines: joined in linear time. */
    public function testAVeryLongParagraphIsLinear(): void
    {
        $pdf = (new RawPdf())->page('BT /F1 1 Tf 72 199990 Td ' . str_repeat('0 -1.2 Td (word) Tj ', 40_000) . 'ET', [], [], '/MediaBox [0 0 612 200000]', true);

        self::assertStringStartsWith('<p>word word', $this->read($pdf, 5.0, 256)->html());
    }

    /** Two hundred thousand one-word lines on one page (10 KB packed): the page is cut, and the author told. */
    public function testAPageOfTwoHundredThousandLinesIsCut(): void
    {
        $pdf    = (new RawPdf())->page('BT /F1 1 Tf 72 199990 Td ' . str_repeat('0 -1.2 Td (word) Tj ', 200_000) . 'ET', [], [], '/MediaBox [0 0 612 200000]', true);
        $reader = $this->read($pdf, 6.0, 192);

        self::assertStringStartsWith('<p>word word', $reader->html());
        self::assertContains('a page held more text than an article could: the rest of it was left out', $reader->notes());
    }

    /** One line a megabyte long, ending in an address: whole, and the address linked (a pattern that gave up lost it). */
    public function testAVeryLongLineIsKeptWhole(): void
    {
        $text = str_repeat('word ', 200_000) . 'www.example.org';
        $html = PdfReader::layout([[['text' => $text, 'x' => 72.0, 'y' => 700.0, 'size' => 10.0, 'bold' => false, 'italic' => false]]]);

        self::assertStringStartsWith('<p>word word', $html);
        self::assertStringEndsWith('word <a href="https://www.example.org">www.example.org</a></p>', $html);
        self::assertSame(200_000, substr_count($html, 'word '));
    }

    /** Hand-made pages are held to the same cut. */
    public function testALayoutPageIsCutToItsLines(): void
    {
        $page = [];
        for ($i = 0; $i < 30_000; $i++) {
            $page[] = ['text' => "Line {$i}.", 'x' => 72.0, 'y' => 199_990.0 - 12 * $i, 'size' => 10.0, 'bold' => false, 'italic' => false];
        }
        $notes = [];
        $html  = PdfLayout::html([['items' => $page, 'height' => 400_000.0]], $chars, $notes);

        self::assertStringContainsString('Line 19999.', $html);
        self::assertStringNotContainsString('Line 20000.', $html);
        self::assertSame(['a page held more text than an article could: the rest of it was left out'], $notes);
    }

    /** Thousands of tight two-cell rows, each a table candidate refused: linear, not quadratic. */
    public function testManyTightRowsAreLinear(): void
    {
        $s = 'BT /F1 1 Tf ';
        for ($i = 0; $i < 8000; $i++) {
            $y  = 199990 - $i * 1.25;
            $s .= "1 0 0 1 72 {$y} Tm (aa) Tj 1 0 0 1 300 {$y} Tm (bb) Tj ";
        }
        $pdf = (new RawPdf())->page($s . 'ET', [], [], '/MediaBox [0 0 612 200000]', true);

        $this->read($pdf, 5.0, 256);
        $this->addToAssertionCount(1);
    }

    /* ---------------------------------------------- through the importer */

    /** Forty large masked pictures in a small file: refused before the parser unpacks them all at once. */
    public function testPicturesThatUnpackToGigabytesAreRefusedUnparsed(): void
    {
        $pdf = new RawPdf();
        $x   = [];
        for ($i = 0; $i < 40; $i++) {
            $mask     = $pdf->image(2000, 2000, '/DeviceGray', 8, 'x');
            $x["I{$i}"] = $pdf->image(2000, 2000, '/DeviceRGB', 8, 'x', "/SMask {$mask} 0 R");
        }
        $pdf->page(self::line('Text.'), $x);

        $this->expectExceptionMessage(Importer::PDF_TOO_COMPLEX);
        Importer::convert($pdf->build(), 'pictures.pdf');
    }

    public function testAPageOfPicturesIsWithinThePictureBudget(): void
    {
        $pdf = new RawPdf();
        $img = $pdf->image(2550, 3300, '/DeviceGray', 1, 'x');
        $jpg = $pdf->stream('/Type /XObject /Subtype /Image /Width 30000 /Height 30000 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode', 'x');
        $pdf->page(self::line('Text.'), ['A' => $img, 'B' => $jpg]);

        self::assertSame(intdiv(2550 * 3300, 8), Importer::pdf_pixel_bytes($pdf->build()), 'a scanned page at 1 bit counts its bits; a JPEG stays packed');
    }

    /** A page drawing nothing but pictures, a million times over: no slow fallback reading of it. */
    public function testALongDrawingWithNoTextIsNotReadTwice(): void
    {
        $pdf = new RawPdf();
        $img = $pdf->image(1, 1, '/DeviceGray', 8, "\x80");
        $pdf->page(str_repeat("q 10 0 0 10 0 0 cm /Im Do Q\n", 1_000_000), ['Im' => $img], [], '', true);

        $this->read($pdf, 6.0, 128);
        $this->addToAssertionCount(1);
    }

    /** What the last import() logged. */
    private static string $logged = '';

    /**
     * Through the importer, within $seconds and $megabytes more than before:
     * the answer, or the refusal's message. What it logs (a refusal's reason)
     * lands in self::$logged, not in the test run.
     */
    private static function import(string $bytes, float $seconds, int $megabytes): string
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'krepo-pdf-log');
        $was = ini_set('error_log', $log);
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $start = microtime(true);
        try {
            $answer = Importer::convert($bytes, 'hostile.pdf')->html;
        } catch (ImportRefused $e) {
            $answer = $e->getMessage();
        } finally {
            ini_set('error_log', $was === false ? '' : $was);
            self::$logged = (string) @file_get_contents($log);
            @unlink($log);
        }
        self::assertLessThan($seconds, microtime(true) - $start, 'it finishes in time');
        self::assertLessThan($megabytes * 1024 * 1024, memory_get_peak_usage() - $before, 'it stays in bounded memory');

        return $answer;
    }

    /** Megabytes of "/Subtype /Image" after the last stream: no search runs to the end of the file for each. */
    public function testImageNamesAfterTheLastStreamAreCountedQuickly(): void
    {
        $pdf   = (new RawPdf())->page(self::line('Text.'));
        $bytes = $pdf->build() . '%' . str_repeat('/Subtype/Image ', intdiv(4 * 1024 * 1024, 15)) . "\n";

        $start = microtime(true);
        Importer::pdf_pixel_bytes($bytes);
        self::assertLessThan(1.0, microtime(true) - $start);
        self::import($bytes, 2.0, 64);
    }

    /** Streams of nothing that inflate to 60 MB each, drawn by nothing: refused before the parser holds them all. */
    public function testStreamsThatUnpackPastTheBudgetAreRefusedUnparsed(): void
    {
        $blob = (string) gzcompress(str_repeat(' ', 60 * 1024 * 1024), 9);
        $pdf  = new RawPdf();
        for ($i = 0; $i < 12; $i++) {
            $pdf->stream('/Filter /FlateDecode', $blob);
        }
        $pdf->page(self::line('Text.'));

        self::assertSame(Importer::PDF_TOO_COMPLEX, self::import($pdf->build(), 5.0, 64));
        self::assertStringContainsString('it unpacks to more than', self::$logged);
    }

    /** Pictures that claim to be one pixel, over 60 MB of data each. */
    public function testPicturesThatLieAboutTheirSizeAreRefusedUnparsed(): void
    {
        $blob = (string) gzcompress(str_repeat("\x80", 60 * 1024 * 1024), 9);
        $pdf  = new RawPdf();
        $x    = [];
        for ($i = 0; $i < 12; $i++) {
            $x["I{$i}"] = $pdf->stream('/Type /XObject /Subtype /Image /Width 1 /Height 1 /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode', $blob);
        }
        $pdf->page(self::line('Text.') . "q 100 0 0 100 0 0 cm /I0 Do Q\n", $x);

        self::assertSame(Importer::PDF_TOO_COMPLEX, self::import($pdf->build(), 5.0, 64));
        self::assertStringContainsString('it unpacks to more than', self::$logged);
    }

    /** Forty large masked pictures whose sizes are given by reference: the data is measured, not the claim. */
    public function testPicturesSizedByReferenceAreMeasuredUnparsed(): void
    {
        $w     = 2000;
        $mask  = (string) gzcompress(str_repeat("\x80", $w * $w));
        $rgb   = (string) gzcompress(str_repeat("\x10", $w * $w * 3));
        $pdf   = new RawPdf();
        $width = $pdf->add((string) $w);
        $x     = [];
        for ($i = 0; $i < 40; $i++) {
            $m          = $pdf->stream("/Type /XObject /Subtype /Image /Width {$width} 0 R /Height {$width} 0 R /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode", $mask);
            $x["I{$i}"] = $pdf->stream("/Type /XObject /Subtype /Image /Width {$width} 0 R /Height {$width} 0 R /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /FlateDecode /SMask {$m} 0 R", $rgb);
        }
        $pdf->page(self::line('Text.'), $x);

        self::assertSame(Importer::PDF_TOO_COMPLEX, self::import($pdf->build(), 5.0, 64));
        self::assertStringContainsString('it unpacks to more than', self::$logged);
    }

    /** A ToUnicode range over four billion codes, in under a kilobyte: refused before the parser builds it. */
    public function testAToUnicodeRangeOverEveryCodeIsRefused(): void
    {
        $pdf  = new RawPdf();
        $map  = $pdf->stream('', "/CIDInit /ProcSet findresource begin 12 dict begin begincmap 1 begincodespacerange <0000> <FFFF> endcodespacerange\n1 beginbfrange <00000000> <FFFFFFFF> <0041>\nendbfrange endcmap end end\n");
        $font = $pdf->add("<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /ToUnicode {$map} 0 R >>");
        $pdf->page("BT /G 12 Tf 72 700 Td (hello) Tj ET\n", [], ['G' => $font]);

        self::assertSame(Importer::PDF_TOO_COMPLEX, self::import($pdf->build(), 1.0, 32));
        self::assertStringContainsString('a ToUnicode range of', self::$logged);
    }

    /** The same map packed, and hidden past eight megabytes of nothing. */
    public function testAPackedToUnicodeMapIsReadToo(): void
    {
        $pdf  = new RawPdf();
        $map  = $pdf->stream('/Filter /FlateDecode', (string) gzcompress(str_repeat(' ', 9 * 1024 * 1024) . "1 beginbfrange\n<0000> <FFFFFF> <0041>\nendbfrange\n"));
        $font = $pdf->add("<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /ToUnicode {$map} 0 R >>");
        $pdf->page("BT /G 12 Tf 72 700 Td (hello) Tj ET\n", [], ['G' => $font]);

        self::assertSame(Importer::PDF_TOO_COMPLEX, self::import($pdf->build(), 2.0, 48));
        self::assertStringContainsString('a ToUnicode map larger than', self::$logged);
    }

    /** A map of ordinary size (a full two-byte range, as a real one may have) is no reason to refuse. */
    public function testAnOrdinaryToUnicodeMapIsRead(): void
    {
        $pdf  = new RawPdf();
        $map  = $pdf->stream('/Filter /FlateDecode', (string) gzcompress("2 beginbfrange\n<0000> <FFFF> <0000>\n<0041> <0042> [<0058> <0059>]\nendbfrange\n"));
        $font = $pdf->add("<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /ToUnicode {$map} 0 R >>");
        $pdf->page("BT /G 12 Tf 72 700 Td (ABC) Tj ET\n", [], ['G' => $font]);

        //the second range overrides the first, as the parser reads them
        self::assertStringContainsString('XYC', self::import($pdf->build(), 3.0, 96));
    }

    public function testTheImporterRefusesNothingHereWithAFatal(): void
    {
        $pdf  = new RawPdf();
        $form = $pdf->stream('/Type /XObject /Subtype /Form /BBox [0 0 10 10]', str_repeat("/Fm Do\n", 20) . "BT /F1 1 Tf (x) Tj ET\n");
        $pdf->page(self::line('Imported.') . "/Fm Do\n", ['Fm' => $form]);

        self::assertStringContainsString('Imported.', Importer::convert($pdf->build(), 'loop.pdf')->html);
    }
}
