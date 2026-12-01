<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use estuaries_modules\KnowledgeRepo\Importer;
use estuaries_modules\KnowledgeRepo\RtfReader;
use PHPUnit\Framework\TestCase;

/**
 * RtfReader (Knowledge Repo 3.14.0): RTF as TextEdit and Word write it.
 * PhpWord's reader ran every paragraph together, dropped lists, doubled font
 * sizes and printed TextEdit's list marker ("disc;;") as text.
 */
final class RtfReaderTest extends TestCase
{
    /** The shape TextEdit (Cocoa) writes: header tables, "\" line ends, \ls lists with {\listtext}. */
    private const TEXTEDIT = <<<'RTF'
{\rtf1\ansi\ansicpg1252\cocoartf2907
\cocoatextscaling0\cocoaplatform0{\fonttbl\f0\froman\fcharset0 Times-Roman;}
{\colortbl;\red255\green255\blue255;\red0\green0\blue0;}
{\*\expandedcolortbl;;\cssrgb\c0\c0\c0;}
{\*\listtable{\list\listtemplateid1\listhybrid{\listlevel\levelnfc23\levelnfcn23\leveljc0\leveljcn0\levelfollow0\levelstartat0\levelspace360\levelindent0{\*\levelmarker \{disc\}}{\leveltext\leveltemplateid1\'01\uc0舦 ;}{\levelnumbers;}\fi-360\li720\lin720 }{\listname ;}\listid1}}
{\*\listoverridetable{\listoverride\listid1\listoverridecount0\ls1}}
\margl1440\margr1440\vieww34460\viewh11180\viewkind0
\deftab720
\pard\pardeftab720\partightenfactor0

\f0\fs24 \cf0 \expnd0\expndtw0\kerning0
Some notes on the site:\
\pard\tx220\tx720\pardeftab720\li720\fi-720\partightenfactor0
\ls1\ilvl0\cf0 \kerning1\expnd0\expndtw0 {\listtext	\uc0舦 	}\expnd0\expndtw0\kerning0
First point, with \b bold\b0  and \i italic\i0 .\
\ls1\ilvl0\kerning1\expnd0\expndtw0 {\listtext	\uc0舦 	}\expnd0\expndtw0\kerning0
Second point \'93quoted\'94 caf\'e9.\
\pard\pardeftab720\partightenfactor0
\cf0 Thanks!}
RTF;

    public function testTextEditParagraphsAndBulletsComeThrough(): void
    {
        self::assertSame(
            '<p>Some notes on the site:</p>'
            . '<ul><li>First point, with <strong>bold</strong> and <em>italic</em>.</li>'
            . "<li>Second point \u{201C}quoted\u{201D} caf\u{E9}.</li></ul>"
            . '<p>Thanks!</p>',
            RtfReader::to_html(self::TEXTEDIT)
        );
    }

    public function testNothingFromTheHeaderTablesLeaks(): void
    {
        $html = RtfReader::to_html(self::TEXTEDIT);

        foreach (['disc', 'Times-Roman', ';;', 'listname', '24pt'] as $leak) {
            self::assertStringNotContainsString($leak, $html);
        }
    }

    /** The shape Word writes: \par paragraphs, {\*\generator}, {\pntext} bullets, \u with a fallback character. */
    public function testWordParagraphsBulletsAndUnicodeComeThrough(): void
    {
        $rtf = '{\rtf1\ansi\ansicpg1252\deff0{\fonttbl{\f0 Calibri;}}{\*\generator Microsoft Word 16;}\uc1'
            . '\pard\plain Line one\par'
            . '{\pntext\f1\\\'b7\tab}\pard\ls2 Bullet \ul under\ulnone  it\par'
            . '\pard\plain Don' . chr(92) . 'u8217?t stop\line next line\par}';

        self::assertSame(
            "<p>Line one</p><ul><li>Bullet <u>under</u> it</li></ul><p>Don\u{2019}t stop<br>next line</p>",
            RtfReader::to_html($rtf)
        );
    }

    /** Raw 8-bit text (some writers skip \'hh) is read in the document's code page, UTF-8 kept whole. */
    public function testRawEightBitTextIsDecoded(): void
    {
        self::assertSame("<p>caf\u{E9}</p>", RtfReader::to_html("{\\rtf1\\ansi\\ansicpg1252 caf\xE9\\par}"), 'Windows-1252 bytes');
        self::assertSame("<p>na\u{EF}ve</p>", RtfReader::to_html("{\\rtf1\\ansi\\ansicpg1252 na\xC3\xAFve\\par}"), 'UTF-8 bytes kept whole');
    }

    public function testEscapedCharactersAreText(): void
    {
        self::assertSame(
            '<p>a {brace} and \\slash &amp; &lt;tag&gt;</p>',
            RtfReader::to_html('{\rtf1 a \{brace\} and \\\\slash & <tag>\par}')
        );
    }

    public function testPicturesAreCountedNotPrinted(): void
    {
        $reader = new RtfReader('{\rtf1 Before{\pict\pngblip 89504e47}After\par}');

        self::assertSame('<p>BeforeAfter</p>', $reader->html());
        self::assertSame(1, $reader->skipped_pictures());
    }

    public function testAnImportedRtfUsesIt(): void
    {
        $r = Importer::convert(self::TEXTEDIT, 'Site_notes.rtf');

        self::assertStringContainsString('<ul><li>First point', $r->html);
        self::assertStringNotContainsString('disc', $r->html);
    }
}
