<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use estuaries_modules\KnowledgeRepo\Importer;
use estuaries_modules\KnowledgeRepo\ImportRefused;
use estuaries_modules\KnowledgeRepo\PdfFilters;
use estuaries_modules\KnowledgeRepo\PdfPrecheck;
use estuaries_modules\KnowledgeRepo\PdfTooLarge;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use estuaries_modules\KnowledgeRepo\Tests\Support\RawPdf;

/**
 * What the parser may unpack and build (Knowledge Repo 3.14.0): small files
 * that ask for gigabytes before the interpreter's budgets ever run. Two
 * layers: PdfPrecheck refuses what it can see in the bytes, cheaply; the
 * parser's own filters (PdfFilters) hold a document budget whatever the
 * precheck misses. Each case must be refused cleanly, quickly, in bounded
 * memory; the bounds are generous.
 *
 * Each test runs in its own process: the hostile documents need about 250 MB
 * of headroom, and on top of everything the rest of the suite has already
 * allocated in one process they pushed a full run past phpunit.xml.dist's
 * 512M memory_limit (host PHP 8.5). A child process starts from the bootstrap
 * with that same limit and nothing else held.
 */
#[RunTestsInSeparateProcesses]
final class PdfParseBudgetTest extends TestCase
{
    private static ?string $sixty = null;

    /** 60 MB of spaces, Flate: built once. */
    private static function sixty(): string
    {
        return self::$sixty ??= (string) gzcompress(str_repeat(' ', 60 * 1024 * 1024), 9);
    }

    private static function line(): string
    {
        return "BT /F1 12 Tf 72 700 Td (hi) Tj ET\n";
    }

    /** The importer's answer (or refusal) for these bytes, within bounds; what it logged in $log. */
    private static function import(string $bytes, float $seconds = 3.0, int $megabytes = 64, ?string &$log = null): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'krepo-pdf-log');
        $was  = ini_set('error_log', $file);
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $start = microtime(true);
        try {
            $answer = Importer::convert($bytes, 'hostile.pdf')->html;
        } catch (ImportRefused $e) {
            $answer = $e->getMessage();
        } finally {
            ini_set('error_log', $was === false ? '' : $was);
            $log = (string) @file_get_contents($file);
            @unlink($file);
        }
        self::assertLessThan($seconds, microtime(true) - $start, 'it finishes in time');
        self::assertLessThan($megabytes * 1024 * 1024, memory_get_peak_usage() - $before, 'it stays in bounded memory');

        return $answer;
    }

    /* ------------------------------------------- the precheck reads as the parser does */

    /** @return iterable<string, array{string}> twelve 60 MB streams, each written to slip past a looser reading */
    public static function bypasses(): iterable
    {
        yield 'spaces before the end of line' => ['speol'];
        yield 'a name holding "obj" after the filter' => ['objname'];
        yield 'a nested dictionary naming another filter' => ['nestfilter'];
        yield 'the filter more than 4 KB before the stream' => ['longdict'];
        yield 'a stored block holding "endstream", the length true' => ['planted'];
    }

    private static function bypass(string $case): string
    {
        $pdf = new RawPdf();
        $big = self::sixty();
        for ($i = 0; $i < 12; $i++) {
            match ($case) {
                'speol'      => $pdf->add("<< /Filter /FlateDecode /Length " . strlen($big) . " >>\nstream \n{$big}\nendstream"),
                'objname'    => $pdf->stream('/Filter /FlateDecode /N /obj', $big),
                'nestfilter' => $pdf->stream('/Filter /FlateDecode /X << /Filter /DCTDecode >>', $big),
                'longdict'   => $pdf->stream('/Filter /FlateDecode /Pad (' . str_repeat('x', 5000) . ')', $big),
                'planted'    => $pdf->stream('/Filter /FlateDecode', self::planted()),
            };
        }
        $pdf->page(self::line());

        return $pdf->build();
    }

    private static ?string $planted = null;

    /** 60 MB of spaces after a stored block holding "endstream\n": a stream "ends" early to a reader that looks for the word. */
    private static function planted(): string
    {
        if (self::$planted === null) {
            $first   = "endstream\n";
            $payload = str_repeat(' ', 60 * 1024 * 1024);
            $stored  = "\x00" . pack('v', strlen($first)) . pack('v', 0xFFFF ^ strlen($first)) . $first;
            self::$planted = "\x78\xDA" . $stored . gzdeflate($payload, 9) . hash('adler32', $first . $payload, true);
        }

        return self::$planted;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('bypasses')]
    public function testThePrecheckReadsStreamsAsTheParserDoes(string $case): void
    {
        $bytes = self::bypass($case);

        self::assertNotNull(PdfPrecheck::problem($bytes), 'the precheck itself sees it');
        self::assertSame(Importer::PDF_TOO_COMPLEX, self::import($bytes));
    }

    /* ------------------------------------------- the parser's own budget */

    /** The filters count what they unpack, every stream together, and stop the parse past the budget. */
    public function testTheFiltersHoldADocumentBudget(): void
    {
        $filters = new PdfFilters(8 * 1024 * 1024);
        $six     = (string) gzcompress(str_repeat(' ', 6 * 1024 * 1024));

        self::assertSame(6 * 1024 * 1024, strlen($filters->decodeFilter('FlateDecode', $six, 64 * 1024 * 1024)));
        $this->expectException(PdfTooLarge::class);
        $filters->decodeFilter('FlateDecode', $six, 64 * 1024 * 1024);
    }

    /** One stream never unpacks past what is left of the budget, so a refusal costs no more than the budget. */
    public function testAStreamIsCutAtWhatIsLeft(): void
    {
        $filters = new PdfFilters(4 * 1024 * 1024);
        $packed  = self::sixty();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        try {
            $filters->decodeFilter('FlateDecode', $packed, 64 * 1024 * 1024);
            self::fail('past the budget');
        } catch (PdfTooLarge) {
            self::assertLessThan(24 * 1024 * 1024, memory_get_peak_usage() - $before);
        }
    }

    /**
     * Straight to the reader, no precheck: the parser stops itself past the
     * budget, in no more memory than the budget; and the importer turns that
     * into "too large", not "couldn't read".
     */
    public function testTheParserStopsWhatThePrecheckMisses(): void
    {
        $pdf = new RawPdf();
        for ($i = 0; $i < 12; $i++) {
            $pdf->stream('/Filter /FlateDecode', self::sixty());
        }
        $pdf->page(self::line());
        $bytes = $pdf->build();

        memory_reset_peak_usage();
        $before = memory_get_usage();
        try {
            new \estuaries_modules\KnowledgeRepo\PdfReader($bytes);
            self::fail('read past the budget');
        } catch (PdfTooLarge) {
            self::assertLessThan(PdfFilters::MAX_UNPACKED + 96 * 1024 * 1024, memory_get_peak_usage() - $before);
        }

        $source = \Tests\Support\SourceOf::method(Importer::class, 'pdf');
        self::assertMatchesRegularExpression('~catch \(PdfTooLarge \$e\)\s*\{[^}]*PDF_TOO_COMPLEX~s', $source);
    }

    /* ------------------------------------------- ToUnicode maps, by what they build */

    /** One range of 65,536 codes, each mapped to a 2,049-character string (9 KB): what each code maps to counts. */
    public function testALongDestinationCounts(): void
    {
        $pdf = new RawPdf();
        $map = $pdf->stream('', "begincmap 1 beginbfrange <0000> <FFFF> <" . str_repeat('4E00', 2048) . "0041> endbfrange endcmap\n");
        $cid = $pdf->add('<< /Type /Font /Subtype /CIDFontType2 /BaseFont /X /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /W [0 [500]] >>');
        $f   = $pdf->add("<< /Type /Font /Subtype /Type0 /BaseFont /X /Encoding /Identity-H /DescendantFonts [{$cid} 0 R] /ToUnicode {$map} 0 R >>");
        $pdf->page("BT /G 12 Tf 72 700 Td <0041> Tj ET\n", [], ['G' => $f]);

        self::assertSame(Importer::PDF_TOO_COMPLEX, self::import($pdf->build(), 2.0, 32, $log));
        self::assertStringContainsString('ToUnicode', $log);
    }

    /** Fifteen fonts, one full range each, every code mapped to 161 characters (18 KB): under the code count, over what it builds. */
    public function testManyRangesWithMiddlingDestinationsCount(): void
    {
        $pdf   = new RawPdf();
        $fonts = [];
        $draw  = '';
        $text  = "begincmap 1 beginbfrange <0000> <FFFF> <" . str_repeat('4E00', 160) . "0041> endbfrange endcmap\n";
        for ($i = 0; $i < 15; $i++) {
            $map           = $pdf->stream('', $text);
            $cid           = $pdf->add("<< /Type /Font /Subtype /CIDFontType2 /BaseFont /X{$i} /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /W [0 [500]] >>");
            $fonts["G{$i}"] = $pdf->add("<< /Type /Font /Subtype /Type0 /BaseFont /X{$i} /Encoding /Identity-H /DescendantFonts [{$cid} 0 R] /ToUnicode {$map} 0 R >>");
            $draw          .= "BT /G{$i} 12 Tf 72 700 Td <0041> Tj ET\n";
        }
        $pdf->page($draw, [], $fonts);

        self::assertSame(Importer::PDF_TOO_COMPLEX, self::import($pdf->build(), 2.0, 32));
    }

    /** 300,000 entries in one map (669 KB packed): counted without holding a match for each. */
    public function testABigMapIsCountedInLittleMemory(): void
    {
        $body = '';
        for ($k = 0; $k < 300_000; $k++) {
            $body .= sprintf("<%04X> <41>\n", $k & 0xFFFF);
        }
        $pdf = new RawPdf();
        $map = $pdf->stream('/Filter /FlateDecode', (string) gzcompress("begincmap 1 beginbfchar\n{$body} endbfchar endcmap\n"));
        $f   = $pdf->add("<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /ToUnicode {$map} 0 R >>");
        $pdf->page("BT /G 12 Tf 72 700 Td (hello) Tj ET\n", [], ['G' => $f]);
        $bytes = $pdf->build();

        memory_reset_peak_usage();
        $before = memory_get_usage();
        PdfPrecheck::problem($bytes);
        self::assertLessThan(40 * 1024 * 1024, memory_get_peak_usage() - $before, 'the precheck holds no match per entry');
        self::import($bytes, 3.0, 128);
    }

    /* ------------------------------------------- the object graph */

    /** @return iterable<string, array{string}> a few megabytes the parser would make millions of objects of */
    public static function graphs(): iterable
    {
        yield 'an array of 1.5 million numbers' => ['[' . str_repeat('0 ', 1_500_000) . ']'];
        yield 'a font with two million widths' => ['<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /FirstChar 0 /LastChar 255 /Widths [' . str_repeat('500 ', 2_000_000) . '] >>'];
        yield 'an encoding with two million differences' => ['<< /Type /Encoding /Differences [0 ' . str_repeat('/a ', 2_000_000) . '] >>'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('graphs')]
    public function testAHugeObjectGraphIsRefusedUnparsed(string $object): void
    {
        $pdf = new RawPdf();
        $pdf->add($object);
        $pdf->page(self::line());

        self::assertSame(Importer::PDF_TOO_COMPLEX, self::import($pdf->build(), 3.0, 64, $log));
        self::assertStringContainsString('tokens', $log);
    }
}
