<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use estuaries_modules\KnowledgeRepo\Importer;
use estuaries_modules\KnowledgeRepo\ImportRefused;
use estuaries_modules\KnowledgeRepo\PdfReader;
use PHPUnit\Framework\TestCase;

/**
 * PDF import (Knowledge Repo 3.14.0). A PDF has no paragraphs, only text drawn
 * at positions, so PdfReader rebuilds the reading. The first half drives its
 * layout rules with pieces made by hand (no PDF, every number chosen); the
 * second runs real PDFs, written by dompdf, through the whole reader.
 */
final class PdfReaderTest extends TestCase
{
    /* ------------------------------------------------- layout, by hand */

    /** One piece of text as the reader sees it: drawn at x, y in a size. */
    private static function piece(string $text, float $x, float $y, float $size = 10.0, bool $bold = false, bool $italic = false, ?float $w = null): array
    {
        return ['text' => $text, 'x' => $x, 'y' => $y, 'size' => $size, 'bold' => $bold, 'italic' => $italic, 'w' => $w];
    }

    /**
     * A word drawn a letter at a time, as designed PDFs do, 5 units a letter:
     * words of letters of one width (no i, l, t, r, f, j, capitals or m/w),
     * as a proportional face would set them at size 10.
     */
    private static function letters(string $word, float $x, float $y, float $size = 10.0): array
    {
        $out = [];
        foreach (mb_str_split($word) as $i => $c) {
            $out[] = self::piece($c, $x + 5 * $i, $y, $size);
        }

        return $out;
    }

    private static function layout(array ...$pages): string
    {
        return PdfReader::layout($pages);
    }

    public function testLettersDrawnOneByOneMakeWordsAndAGapMakesASpace(): void
    {
        $page = array_merge(
            self::letters('dog', 0, 700),
            self::letters('house', 3 * 5 + 3, 700),   //a 3-unit gap after "dog": a space
            self::letters('cave', 8 * 5 + 3, 700)     //no gap: the same word
        );

        self::assertSame('<p>dog housecave</p>', self::layout($page));
    }

    public function testAnExplicitSpacePieceIsNotDoubled(): void
    {
        $page = [self::piece('Hello', 0, 700), self::piece(' ', 25, 700), self::piece('world', 30, 700)];

        self::assertSame('<p>Hello world</p>', self::layout($page));
    }

    /** Two pieces on a line (a label and its value): the gap between them is not the label's width. */
    public function testALabelAndItsValueAreSpaced(): void
    {
        $page = [self::piece('DATE', 400, 600, 10, true), self::piece('09/23/2026', 440, 600)];

        self::assertSame('<p><strong>DATE</strong> 09/23/2026</p>', self::layout($page));
    }

    public function testLinesJoinIntoAParagraphUntilAWiderGap(): void
    {
        $page = [
            self::piece('A first paragraph that runs the full width of the column here', 72, 700),
            self::piece('and carries on to a second line.', 72, 686),
            self::piece('A second paragraph after a wider gap, also full width line text', 72, 660),
            self::piece('ending here.', 72, 646),
        ];

        self::assertSame(
            '<p>A first paragraph that runs the full width of the column here and carries on to a second line.</p>'
            . '<p>A second paragraph after a wider gap, also full width line text ending here.</p>',
            self::layout($page)
        );
    }

    /** A sentence ending well short of the column ends its paragraph, even with no wider gap. */
    public function testAShortLineEndingASentenceEndsTheParagraph(): void
    {
        $page = [
            self::piece('One full-width line of the first paragraph, long enough to set the column', 72, 700),
            self::piece('Done.', 72, 686),
            self::piece('A new paragraph begins at the usual line spacing and runs as wide too', 72, 672),
        ];

        self::assertSame(
            '<p>One full-width line of the first paragraph, long enough to set the column Done.</p>'
            . '<p>A new paragraph begins at the usual line spacing and runs as wide too</p>',
            self::layout($page)
        );
    }

    public function testAHyphenatedWordIsJoinedAcrossTheLineBreak(): void
    {
        $page = [
            self::piece('The committee will consider the applica-', 72, 700),
            self::piece('tion before the end of the month and then decide.', 72, 686),
        ];

        self::assertSame('<p>The committee will consider the application before the end of the month and then decide.</p>', self::layout($page));
    }

    public function testBulletsMakeAListAndAWrappedItemKeepsItsSecondLine(): void
    {
        $page = [
            self::piece('Themes for the summit this year include all of the following topics:', 72, 700),
            self::piece("\u{25CF} Use of place-based observations to assess marsh health and community", 90, 686),
            self::piece('resilience', 108, 672),
            self::piece("\u{2022} Novelty of the topic", 90, 658),
        ];

        self::assertSame(
            '<p>Themes for the summit this year include all of the following topics:</p>'
            . '<ul><li>Use of place-based observations to assess marsh health and community resilience</li>'
            . '<li>Novelty of the topic</li></ul>',
            self::layout($page)
        );
    }

    /** Numbered items are an ordered list: the numbers go, a wrapped line stays with its item. */
    public function testNumberedItemsMakeAnOrderedList(): void
    {
        $page = [
            self::piece('1. Authors: full name, organization and email address of the person submitting', 72, 700),
            self::piece('the abstract, and all its authors.', 90, 686),
            self::piece('2. Abstract title: as it should appear in the program, up to 150 characters.', 72, 672),
        ];

        self::assertSame(
            '<ol><li>Authors: full name, organization and email address of the person submitting the abstract, and all its authors.</li>'
            . '<li>Abstract title: as it should appear in the program, up to 150 characters.</li></ol>',
            self::layout($page)
        );
    }

    public function testShortNumberedStepsAreOneListItemEach(): void
    {
        $page = [self::piece('1. First step', 72, 700), self::piece('2. Second step', 72, 686), self::piece('3. Third step', 72, 672)];

        self::assertSame('<ol><li>First step</li><li>Second step</li><li>Third step</li></ol>', self::layout($page));
    }

    /** A list carried on after a picture or a page break starts where it left off. */
    public function testAListThatDoesNotStartAtOneSaysWhereItStarts(): void
    {
        $page = [self::piece('4. Fourth step of the job', 72, 700), self::piece('5. Fifth step of the job', 72, 686)];

        self::assertSame('<ol start="4"><li>Fourth step of the job</li><li>Fifth step of the job</li></ol>', self::layout($page));
    }

    /** "A." and "I." may be headings: they are not made into a list. */
    public function testALetteredLineCanBeAHeading(): void
    {
        $page = [
            self::piece('A. Background', 72, 740, 16, true),
            self::piece('Body text in the size most of the page is set in, long enough to count most of all.', 72, 700),
        ];

        self::assertSame('<h2>A. Background</h2><p>Body text in the size most of the page is set in, long enough to count most of all.</p>', self::layout($page));
    }

    /** A bullet item whose first line ends with ":" keeps the line hanging under it, then the next bullet. */
    public function testABulletEndingInAColonKeepsItsHangingLine(): void
    {
        $page = [
            self::piece('Body text in the size most of the page is set in, long enough to count most of all.', 72, 740),
            self::piece("\u{2022} Workshop 1, getting on the same page:", 90, 700),
            self::piece('December (~90 minutes)', 108, 686),
            self::piece("\u{2022} Workshop 2", 90, 672),
        ];

        self::assertSame(
            '<p>Body text in the size most of the page is set in, long enough to count most of all.</p>'
            . '<ul><li>Workshop 1, getting on the same page: December (~90 minutes)</li><li>Workshop 2</li></ul>',
            self::layout($page)
        );
    }

    /** Word draws its bullets in Symbol, as private-use characters, apart from their text. */
    public function testWordsPrivateUseBulletsMakeAList(): void
    {
        $page = [
            self::piece("\u{F0B7}", 90, 700), self::piece('First item from a Word document', 108, 700),
            self::piece("\u{F0B7}", 90, 686), self::piece('Second item', 108, 686),
        ];

        self::assertSame('<ul><li>First item from a Word document</li><li>Second item</li></ul>', self::layout($page));
    }

    /** A line starting "- " in the middle of a paragraph is a dash, not a list. */
    public function testADashMidParagraphIsNotABullet(): void
    {
        $page = [
            self::piece('The water was warm this year, warmer than it has been in a decade or', 72, 700),
            self::piece('- so the gauges say - and the fish moved north early in the season.', 72, 686),
        ];

        self::assertSame(
            '<p>The water was warm this year, warmer than it has been in a decade or - so the gauges say - and the fish moved north early in the season.</p>',
            self::layout($page)
        );
    }

    /** A path broken at its hyphen keeps it: the left part holds a "/" or another "-". */
    public function testAPathKeepsItsHyphenAcrossTheLineBreak(): void
    {
        $page = [
            self::piece('Go to /admin/commerce/config/product-variation-', 72, 700),
            self::piece('types and add the attribute to the variation type here.', 72, 686),
        ];

        self::assertSame('<p>Go to /admin/commerce/config/product-variation-types and add the attribute to the variation type here.</p>', self::layout($page));
    }

    public function testASoftHyphenAtALinesEndJoinsTheWord(): void
    {
        $page = [
            self::piece("The committee will consider the applica\u{00AD}", 72, 700),
            self::piece('tion before the end of the month and then decide.', 72, 686),
        ];

        self::assertSame('<p>The committee will consider the application before the end of the month and then decide.</p>', self::layout($page));
    }

    /** A link run set a touch larger than its sentence (10.5 against 10) does not split the paragraph. */
    public function testALinkSetSlightlyLargerStaysInItsParagraph(): void
    {
        $page = [
            self::piece('Questions about the program may be sent to the organizers by email at any', 72, 700),
            self::piece('marshsummit@example.org', 72, 686, 10.5),
            self::piece('before the deadline for submissions passes this year.', 200, 686),
        ];

        self::assertSame(
            '<p>Questions about the program may be sent to the organizers by email at any <a href="mailto:marshsummit@example.org">marshsummit@example.org</a> before the deadline for submissions passes this year.</p>',
            self::layout($page)
        );
    }

    public function testABareWebAddressIsLinked(): void
    {
        self::assertSame(
            '<p>After logging in at <a href="https://example.org/user">https://example.org/user</a>, hover over the menu.</p>',
            self::layout([self::piece('After logging in at https://example.org/user, hover over the menu.', 72, 700)])
        );
    }

    /** Labels and values side by side, rows further apart than lines of text: a table. */
    public function testLabelAndValueRowsMakeATable(): void
    {
        $page = [
            self::piece('A paragraph of body text above the table, set in the size most of the page uses.', 72, 740),
            self::piece('that runs onto a second line at the page\'s usual spacing.', 72, 726),
            self::piece('For', 72, 690, 10, true), self::piece('Associate Directors', 180, 690),
            self::piece('From', 72, 670, 10, true), self::piece('Kevin Bruce', 180, 670),
            self::piece('Status', 72, 650, 10, true), self::piece('Proposal only', 180, 650),
        ];

        self::assertSame(
            '<p>A paragraph of body text above the table, set in the size most of the page uses. that runs onto a second line at the page&#039;s usual spacing.</p>'
            . '<table><tr><td><strong>For</strong></td><td>Associate Directors</td></tr>'
            . '<tr><td><strong>From</strong></td><td>Kevin Bruce</td></tr>'
            . '<tr><td><strong>Status</strong></td><td>Proposal only</td></tr></table>',
            self::layout($page)
        );
    }

    /** A receipt's line item is a table row, never a heading, however large or bold. */
    public function testATableRowIsNeverAHeading(): void
    {
        $page = [
            self::piece('DATE', 72, 700, 9), self::piece('DESCRIPTION', 200, 700, 9), self::piece('AMOUNT', 480, 700, 9),
            self::piece('09/23/2026', 72, 680, 12, true), self::piece('Marsh Resilience Summit', 200, 680, 12, true), self::piece('1.00', 480, 680, 12, true),
            self::piece('Body text in the size most of the page is set in, long enough to count most of all.', 72, 600, 9),
            self::piece('And a second line of it, so that the body is clearly this size here.', 72, 589, 9),
        ];

        $html = self::layout($page);
        self::assertStringNotContainsString('<h', $html);
        self::assertStringContainsString('<tr><td><strong>09/23/2026</strong></td><td><strong>Marsh Resilience Summit</strong></td><td><strong>1.00</strong></td></tr>', $html);
    }

    /** An address keeps its lines. */
    public function testAddressLinesKeepTheirBreaks(): void
    {
        $page = [
            self::piece('Example Research Institute', 72, 740, 10, true),
            self::piece('100 Example Research Ct', 72, 728),
            self::piece('Suite 1350', 72, 716),
            self::piece('Example City, MD 20740', 72, 704),
        ];

        self::assertSame(
            '<p><strong>Example Research Institute</strong><br>100 Example Research Ct<br>Suite 1350<br>Example City, MD 20740</p>',
            self::layout($page)
        );
    }

    /** Two columns side by side are read one after the other, not line by line across. */
    public function testTwoColumnsAreReadColumnByColumn(): void
    {
        $page = [
            self::piece('Order Balance', 72, 700, 14, true), self::piece('Shipping Information', 320, 700, 14, true),
            self::piece('If the balance is zero, go on to step six of', 72, 680), self::piece('If the balance is zero, click the validate', 320, 680),
            self::piece('this guide and finish the order there.', 72, 668), self::piece('button and copy down the address, then', 320, 668),
            self::piece('ship it at the post office the same day.', 320, 656),
        ];

        self::assertSame(
            '<h2>Order Balance</h2><p>If the balance is zero, go on to step six of this guide and finish the order there.</p>'
            . '<h2>Shipping Information</h2><p>If the balance is zero, click the validate button and copy down the address, then ship it at the post office the same day.</p>',
            self::layout($page)
        );
    }

    /** Larger and short is a heading, the largest h2; a two-line heading is one heading. */
    public function testHeadingsByTheirSize(): void
    {
        $page = [
            self::piece('Running projects', 72, 760, 30),
            self::piece('at the Example Institute', 72, 728, 30),
            self::piece('Body text set at the size most of the page uses, which is the body size.', 72, 700),
            self::piece('A smaller heading', 72, 670, 16),
            self::piece('More body text, again in the size most of the page is set in, the body.', 72, 650),
        ];

        self::assertSame(
            '<h2>Running projects at the Example Institute</h2>'
            . '<p>Body text set at the size most of the page uses, which is the body size.</p>'
            . '<h3>A smaller heading</h3>'
            . '<p>More body text, again in the size most of the page is set in, the body.</p>',
            self::layout($page)
        );
    }

    /** A line only slightly larger than the body is a heading when bold, and not when plain (an address on a receipt). */
    public function testSlightlyLargerIsAHeadingOnlyWhenBold(): void
    {
        $page = [
            self::piece('Bold and a little larger', 72, 760, 12, true),
            self::piece('5825 University Research Ct', 72, 730, 12),
            self::piece('Body text in the size most of the page is set in, long enough to count most.', 72, 700),
        ];

        self::assertSame(
            '<h2>Bold and a little larger</h2><p>5825 University Research Ct</p>'
            . '<p>Body text in the size most of the page is set in, long enough to count most.</p>',
            self::layout($page)
        );
    }

    /** A section head in capitals, a little larger than the body but not bold (a variable font says no weight). */
    public function testACapitalsLineALittleLargerIsAHeading(): void
    {
        $page = [
            self::piece('BACKGROUND', 54, 740, 13),
            self::piece('Farmers and woodlot owners in the region are facing increased challenges as', 54, 720, 11),
            self::piece('coastal flooding and salty soils are negatively impacting their land.', 54, 707, 11),
        ];

        self::assertSame(
            '<h2>BACKGROUND</h2><p>Farmers and woodlot owners in the region are facing increased challenges as coastal flooding and salty soils are negatively impacting their land.</p>',
            self::layout($page)
        );
    }

    public function testABoldCapitalsLineAloneIsAHeading(): void
    {
        $page = [
            self::piece('Body text in the size most of the page is set in, long enough to count most of all.', 72, 740),
            self::piece('CRITERIA FOR SELECTION', 72, 700, 10, true),
            self::piece('More body text, again in the size most of the page is set in, the body.', 72, 680),
        ];

        self::assertStringContainsString('<h2>CRITERIA FOR SELECTION</h2>', self::layout($page));
    }

    public function testBoldAndItalicRunsKeepTheirSpacesOutside(): void
    {
        $page = [
            self::piece('Decisions by ', 72, 700),
            self::piece('December 15', 140, 700, 10, true),
            self::piece(', in ', 205, 700),
            self::piece('writing', 228, 700, 10, false, true),
            self::piece('.', 263, 700),
        ];

        self::assertSame('<p>Decisions by <strong>December 15</strong>, in <em>writing</em>.</p>', self::layout($page));
    }

    public function testTextIsEscaped(): void
    {
        self::assertSame('<p>&lt;script&gt; &amp; &quot;x&quot;</p>', self::layout([self::piece('<script> & "x"', 72, 700)]));
    }

    public function testAPictureStaysWhereItIsAmongTheText(): void
    {
        $page = [
            self::piece('Before the picture, a full line of text that fills the whole column.', 72, 700),
            ['image' => 0, 'y' => 680],
            self::piece('After the picture, another line of text across the whole column.', 72, 500),
        ];

        self::assertSame(
            '<p>Before the picture, a full line of text that fills the whole column.</p>'
            . '<p><img src="' . Importer::IMAGE_TOKEN . '0" alt=""></p>'
            . '<p>After the picture, another line of text across the whole column.</p>',
            self::layout($page)
        );
    }

    /** A table whose rows are padded well apart (a help-desk article's) is still one table. */
    public function testATableWithPaddedRowsIsOneTable(): void
    {
        $page = [self::piece('Hash', 46, 654, 10, true), self::piece('Parameter', 180, 654, 10, true), self::piece('Passed', 445, 654, 10, true)];
        foreach ([['1', 'Order Type', 'Yes'], ['2', 'Time Stamp', 'Yes'], ['3', 'Key', 'No']] as $i => [$a, $b, $c]) {
            $y      = 619 - 35 * $i;
            $page[] = self::piece($a, 46, $y);
            $page[] = self::piece($b, 180, $y);
            $page[] = self::piece($c, 445, $y);
        }

        self::assertSame(
            '<table><tr><th>Hash</th><th>Parameter</th><th>Passed</th></tr><tr><td>1</td><td>Order Type</td><td>Yes</td></tr>'
            . '<tr><td>2</td><td>Time Stamp</td><td>Yes</td></tr><tr><td>3</td><td>Key</td><td>No</td></tr></table>',
            self::layout($page)
        );
    }

    /** A heading below two columns is read after both, not as the end of the left one. */
    public function testAHeadingAfterTwoColumnsComesAfterBoth(): void
    {
        $page = [
            self::piece('The left column begins its text here and', 72, 700), self::piece('The right column begins its text here and', 320, 700),
            self::piece('carries on to its second line.', 72, 688), self::piece('carries on to its second line too.', 320, 688),
            self::piece('Overview', 72, 650, 15),
            self::piece('A paragraph under the heading, running the full width of the page so it crosses.', 72, 630),
        ];

        self::assertSame(
            '<p>The left column begins its text here and carries on to its second line.</p>'
            . '<p>The right column begins its text here and carries on to its second line too.</p>'
            . '<h2>Overview</h2><p>A paragraph under the heading, running the full width of the page so it crosses.</p>',
            self::layout($page)
        );
    }

    /** A line a picture's top edge cuts into is read before the picture, with the line above it. */
    public function testALinePartlyUnderAPictureIsReadBeforeIt(): void
    {
        $page = [
            self::piece('2. You will be presented with a prompt informing you of your request to obtain', 56, 500),
            self::piece('administrator privileges. Click on the Request privileges button to continue:', 56, 486),
            ['image' => 0, 'box' => [56.0, 380.0, 290.0, 490.0]],
        ];

        self::assertSame(
            '<ol start="2"><li>You will be presented with a prompt informing you of your request to obtain administrator privileges. Click on the Request privileges button to continue:'
            . '<p><img src="' . Importer::IMAGE_TOKEN . '0" alt=""></p></li></ol>',
            self::layout($page)
        );
    }

    /** A picture laid over the middle of a step's text: the line it covers runs on past it, and is read before it. */
    public function testALineCoveredMidPictureIsReadBeforeIt(): void
    {
        $page = [
            self::piece('3. The icon will update to a black, unlocked padlock on a yellow background.', 56, 520),
            self::piece('Your account will have administrator privileges while this icon is', 56, 506),
            self::piece('in this state. You may perform any maintenance or installations:', 56, 492),
            ['image' => 0, 'box' => [56.0, 380.0, 290.0, 500.0]],
        ];

        self::assertSame(
            '<ol start="3"><li>The icon will update to a black, unlocked padlock on a yellow background. Your account will have administrator privileges while this icon is in this state. You may perform any maintenance or installations:'
            . '<p><img src="' . Importer::IMAGE_TOKEN . '0" alt=""></p></li></ol>',
            self::layout($page)
        );
    }

    /** The last step's screenshot is the step's too, though a heading follows. */
    public function testTheLastStepKeepsItsPicture(): void
    {
        $page = [
            self::piece('11. Click the View tab and click the Fulfill Order button.', 72, 700),
            ['image' => 0, 'box' => [72.0, 400.0, 500.0, 680.0]],
            self::piece('Congratulations, the order is complete!', 120, 360, 22, true),
        ];

        self::assertSame(
            '<ol start="11"><li>Click the View tab and click the Fulfill Order button.<p><img src="' . Importer::IMAGE_TOKEN . '0" alt=""></p></li></ol>'
            . '<h2>Congratulations, the order is complete!</h2>',
            self::layout($page)
        );
    }

    /** A paragraph set in a step's indent, after a gap, belongs to the step. */
    public function testAParagraphInAStepsIndentStaysInTheStep(): void
    {
        $page = [
            self::piece('A paragraph of body text before the step, long enough to wrap across the', 36, 760),
            self::piece('column, at the page\'s usual line spacing.', 36, 746),
            self::piece('6.', 45, 700), self::piece('Click the Validate button and the state changes to Fulfill Order.', 59, 700),
            self::piece('Proceed to Shipping on the next page.', 59, 670),
        ];

        self::assertSame(
            '<p>A paragraph of body text before the step, long enough to wrap across the column, at the page&#039;s usual line spacing.</p>'
            . '<ol start="6"><li>Click the Validate button and the state changes to Fulfill Order.<p>Proceed to Shipping on the next page.</p></li></ol>',
            self::layout($page)
        );
    }

    /** A picture at the top of the next page is not the last item's. */
    public function testAPictureOnTheNextPageIsNotTheItems(): void
    {
        self::assertSame(
            '<ol><li>Only step.</li></ol><p><img src="' . Importer::IMAGE_TOKEN . '0" alt=""></p>',
            self::layout([self::piece('1. Only step.', 72, 700)], [['image' => 0, 'box' => [72.0, 500.0, 500.0, 700.0]]])
        );
    }

    /** A step's screenshot goes inside the step, and the steps stay one list. */
    public function testAPictureBetweenTwoStepsStaysInTheList(): void
    {
        $page = [
            self::piece('1. Click the View button for the newest order.', 72, 700),
            ['image' => 0, 'box' => [72.0, 500.0, 500.0, 680.0]],
            self::piece('2. Check the order balance on the right.', 72, 480),
        ];

        self::assertSame(
            '<ol><li>Click the View button for the newest order.<p><img src="' . Importer::IMAGE_TOKEN . '0" alt=""></p></li>'
            . '<li>Check the order balance on the right.</li></ol>',
            self::layout($page)
        );
    }

    /** Totals beside their labels, at ordinary line spacing, beside a note in small print: still a table, and "$0.00" is no heading. */
    public function testTotalsBesideTheirLabelsAreATable(): void
    {
        $page = [
            self::piece('Body text in the size most of the page is set in, long enough to count most of all.', 72, 760, 11),
            self::piece('And a second line of it, so that the body is clearly this size here and there.', 72, 746, 11),
            self::piece('Kevintest, Inc - Sponsorship for the Marsh Resilience Summit,', 72, 600, 8), self::piece('SUBTOTAL', 330, 598, 11), self::piece('1.00', 560, 598, 11),
            self::piece('February 9-10, 2027, Cambridge, MD', 72, 589, 8), self::piece('TAX', 330, 584, 11), self::piece('0.00', 560, 584, 11),
            self::piece('TOTAL', 330, 570, 11), self::piece('1.00', 560, 570, 11),
            self::piece('BALANCE DUE', 330, 555, 11), self::piece('$0.00', 545, 555, 16, true),
        ];

        $html = self::layout($page);
        self::assertStringContainsString(
            '<table><tr><td>SUBTOTAL</td><td>1.00</td></tr><tr><td>TAX</td><td>0.00</td></tr><tr><td>TOTAL</td><td>1.00</td></tr>'
            . '<tr><td>BALANCE DUE</td><td><strong>$0.00</strong></td></tr></table>',
            $html
        );
        self::assertStringContainsString('<p>Kevintest, Inc - Sponsorship for the Marsh Resilience Summit, February 9-10, 2027, Cambridge, MD</p>', $html);
        self::assertStringNotContainsString('<h', $html);
    }

    /** Short labels beside their values, at ordinary line spacing: a table. */
    public function testLabelValuePairsAtLineSpacingAreATable(): void
    {
        $page = [
            self::piece('Payment method', 54, 265, 9), self::piece('Online card payment', 162, 265, 9),
            self::piece('Payment received', 54, 253, 9), self::piece('September 23, 2026', 162, 253, 9),
            self::piece('Order number', 54, 240, 9), self::piece('S1-293b650aa11ce0f1', 162, 240, 9),
            self::piece('Transaction ID', 54, 228, 9), self::piece('5001607982', 162, 228, 9),
        ];

        self::assertSame(
            '<table><tr><td>Payment method</td><td>Online card payment</td></tr><tr><td>Payment received</td><td>September 23, 2026</td></tr>'
            . '<tr><td>Order number</td><td>S1-293b650aa11ce0f1</td></tr><tr><td>Transaction ID</td><td>5001607982</td></tr></table>',
            self::layout($page)
        );
    }

    public function testAnAmountAloneIsNeverAHeading(): void
    {
        $page = [
            self::piece('Body text in the size most of the page is set in, long enough to count most of all.', 72, 700),
            self::piece('$0.00', 72, 650, 18, true),
        ];

        self::assertStringEndsWith('<p><strong>$0.00</strong></p>', self::layout($page));
    }

    /**
     * A callout: an icon, a bold label beside it, and a sentence that runs on
     * past the icon's foot. The sentence is one paragraph however it breaks
     * ("…secure the" / "URL with a hash…": no lower-case start to go by).
     */
    public function testACalloutsTextRunsOnPastItsIcon(): void
    {
        $page = [
            ['image' => 0, 'box' => [61.0, 303.0, 88.0, 328.0]],
            self::piece('Important', 99, 318, 10, true),
            self::piece("Because public orders don't secure the", 99, 297),
            self::piece('URL with a hash, payers could change', 99, 282),
            self::piece('the nature of the transaction.', 99, 267),
        ];

        self::assertSame(
            '<p><img src="' . Importer::IMAGE_TOKEN . '0" alt=""></p><p><strong>Important</strong></p>'
            . "<p>Because public orders don&#039;t secure the URL with a hash, payers could change the nature of the transaction.</p>",
            self::layout($page)
        );
    }

    /** Two callouts down one side, an icon each: each icon is read with its own text. */
    public function testTwoCalloutsKeepTheirOwnIcons(): void
    {
        $page = [
            ['image' => 0, 'box' => [52.0, 313.0, 89.0, 354.0]],
            self::piece('Parameter Rules:', 100, 337, 10, true),
            self::piece('Payer parameters must all be requested together. If', 100, 325),
            self::piece('you request one, you must request all three.', 100, 313),
            ['image' => 1, 'box' => [52.0, 207.0, 89.0, 248.0]],
            self::piece('Note', 100, 231, 10, true),
            self::piece('The old parameter is being replaced with the new one,', 100, 219),
            self::piece('which will be supported until at least 2020.', 100, 207),
        ];
        $html = self::layout($page);

        self::assertLessThan(strpos($html, 'Parameter Rules'), strpos($html, Importer::IMAGE_TOKEN . '0'));
        self::assertGreaterThan(strpos($html, 'all three.'), strpos($html, Importer::IMAGE_TOKEN . '1'));
        self::assertLessThan(strpos($html, 'Note'), strpos($html, Importer::IMAGE_TOKEN . '1'));
    }

    /**
     * A small icon after a list's last item, set beside the text that follows
     * (a callout under the list), is the callout's, not the item's.
     */
    public function testAnIconBesideTheNextTextIsNotTheListItems(): void
    {
        $page = [
            self::piece('• Advantages: Quick setup', 55, 377),
            self::piece('• Disadvantages: Less secure', 55, 360),
            ['image' => 0, 'box' => [61.0, 303.0, 88.0, 328.0]],
            self::piece('Important', 99, 318, 10, true),
            self::piece("Because public orders don't secure the", 99, 297),
            self::piece('URL with a hash, payers could change it.', 99, 282),
        ];

        self::assertStringStartsWith(
            '<ul><li>Advantages: Quick setup</li><li>Disadvantages: Less secure</li></ul><p><img src="' . Importer::IMAGE_TOKEN . '0" alt=""></p><p><strong>Important</strong></p>',
            self::layout($page)
        );
    }

    /** A screenshot under a step (larger than an icon, nothing beside it) is still the step's. */
    public function testAStepsScreenshotIsStillTheStepsAfterAnIconRule(): void
    {
        $page = [
            self::piece('1. Open the dashboard.', 72, 700),
            ['image' => 0, 'box' => [72.0, 500.0, 400.0, 680.0]],
            self::piece('Then carry on below.', 72, 480),
        ];

        self::assertStringStartsWith('<ol><li>Open the dashboard.<p><img src="' . Importer::IMAGE_TOKEN . '0" alt=""></p></li></ol>', self::layout($page));
    }

    /** A wide gap across the page ends two columns: what follows it on the left is read after both. */
    public function testAWideGapEndsTheColumns(): void
    {
        $page = [
            self::piece('The left column begins its text here and', 72, 700), self::piece('The right column begins its text here and', 320, 700),
            self::piece('carries on to its second line.', 72, 688), self::piece('carries on to its second line too.', 320, 688),
            self::piece('Example', 72, 600, 10, true),
            self::piece('A paragraph under the label, running the full width of the page so that it crosses.', 72, 585),
        ];

        self::assertSame(
            '<p>The left column begins its text here and carries on to its second line.</p>'
            . '<p>The right column begins its text here and carries on to its second line too.</p>'
            . '<p><strong>Example</strong></p><p>A paragraph under the label, running the full width of the page so that it crosses.</p>',
            self::layout($page)
        );
    }

    /** A padded table of three columns: Hash, Parameter, Name, at y. */
    private static function param_table(float $top, array $rows, string $head = 'Hash'): array
    {
        $page = [self::piece($head, 46, $top, 10, true), self::piece('Parameter', 180, $top, 10, true), self::piece('Name', 445, $top, 10, true)];
        foreach ($rows as $i => [$a, $b, $c]) {
            $y      = $top - 35 * ($i + 1);
            $page[] = self::piece($a, 46, $y);
            $page[] = self::piece($b, 180, $y);
            $page[] = self::piece($c, 445, $y);
        }

        return $page;
    }

    /** A table carried over a page break, its heading row repeated, after a "[continued next page]" line: one table. */
    public function testATableCarriedOverAPageIsOneTable(): void
    {
        $one = self::param_table(700, [['1', 'Order Type', 'orderType'], ['2', 'Time Stamp', 'timestamp']]);
        $one[] = self::piece('[continued next page]', 46, 560);
        $two = self::param_table(740, [['3', 'Key', 'key'], ['4', 'Hash', 'hash']]);

        self::assertSame(
            '<table><tr><th>Hash</th><th>Parameter</th><th>Name</th></tr><tr><td>1</td><td>Order Type</td><td>orderType</td></tr>'
            . '<tr><td>2</td><td>Time Stamp</td><td>timestamp</td></tr><tr><td>3</td><td>Key</td><td>key</td></tr>'
            . '<tr><td>4</td><td>Hash</td><td>hash</td></tr></table>',
            self::layout($one, $two)
        );
    }

    /** The other ways a table says it is carried on: the line goes, the tables are one. */
    public function testContinuationMarkersBetweenTablesGo(): void
    {
        foreach (['(continued)', '(Continued on next page)', 'Continued on the next page.', 'continued from previous page', '[Table continued]'] as $marker) {
            $one   = self::param_table(700, [['1', 'Order Type', 'orderType'], ['2', 'Time Stamp', 'timestamp']]);
            $one[] = self::piece($marker, 46, 560);
            $two   = self::param_table(740, [['3', 'Key', 'key'], ['4', 'Hash', 'hash']]);
            $html  = self::layout($one, $two);

            self::assertSame(1, substr_count($html, '<table>'), $marker);
            self::assertStringNotContainsStringIgnoringCase('continued', $html, $marker);
        }
    }

    /** A paragraph that only starts with "Continued", between two tables with one heading, is text: kept, and the tables stay two. */
    public function testAParagraphStartingContinuedIsKept(): void
    {
        $one   = self::param_table(700, [['1', 'Order Type', 'orderType'], ['2', 'Time Stamp', 'timestamp']]);
        $one[] = self::piece('Continued funding depends on the annual review of each program.', 46, 560);
        $two   = self::param_table(740, [['3', 'Key', 'key'], ['4', 'Hash', 'hash']]);
        $html  = self::layout($one, $two);

        self::assertStringContainsString('<p>Continued funding depends on the annual review of each program.</p>', $html);
        self::assertSame(2, substr_count($html, '<table>'));
    }

    /** A short note in brackets that only mentions the word is text, kept. */
    public function testABracketedNoteMentioningContinuedIsKept(): void
    {
        $one   = self::param_table(700, [['1', 'Order Type', 'orderType'], ['2', 'Time Stamp', 'timestamp']]);
        $one[] = self::piece('(Continued funding cut 10%)', 46, 560);
        $two   = self::param_table(740, [['3', 'Key', 'key'], ['4', 'Hash', 'hash']]);

        self::assertStringContainsString('(Continued funding cut 10%)', self::layout($one, $two));
    }

    /** A short line that is not a marker ("Continued support") between them is text too. */
    public function testAShortLineStartingContinuedIsNotAMarker(): void
    {
        $one   = self::param_table(700, [['1', 'Order Type', 'orderType'], ['2', 'Time Stamp', 'timestamp']]);
        $one[] = self::piece('Continued support', 46, 560);
        $two   = self::param_table(740, [['3', 'Key', 'key'], ['4', 'Hash', 'hash']]);

        self::assertStringContainsString('Continued support', self::layout($one, $two));
    }

    /** Tables with other headings are two tables. */
    public function testTablesWithOtherHeadingsStayApart(): void
    {
        $one = self::param_table(700, [['1', 'Order Type', 'orderType'], ['2', 'Time Stamp', 'timestamp']]);
        $two = self::param_table(740, [['3', 'Key', 'key'], ['4', 'Hash', 'hash']], 'Order');

        self::assertSame(2, substr_count(self::layout($one, $two), '<table>'));
    }

    /** A heading row with nothing over the row labels' column is still the heading row. */
    public function testAHeadingRowMayLeaveTheFirstColumnEmpty(): void
    {
        $page = [self::piece('RESEARCH', 200, 700, 10, true), self::piece('EDUCATION', 330, 700, 10, true), self::piece('COMMUNICATIONS', 460, 700, 10, true)];
        foreach ([['Runs for', 'four years', 'a cycle', 'weeks'], ['Repeats', 'yearly', 'yearly', 'each issue']] as $i => [$a, $b, $c, $d]) {
            $y      = 670 - 30 * $i;
            $page[] = self::piece($a, 72, $y, 10, true);
            $page[] = self::piece($b, 200, $y);
            $page[] = self::piece($c, 330, $y);
            $page[] = self::piece($d, 460, $y);
        }

        self::assertStringStartsWith('<table><tr><th></th><th>RESEARCH</th><th>EDUCATION</th><th>COMMUNICATIONS</th></tr>', self::layout($page));
    }

    /** An identifier broken by a narrow cell joins again with no space. */
    public function testAnIdentifierBrokenInACellIsJoined(): void
    {
        $page = self::param_table(700, [['7', 'Current Amount Due', 'currentAmountD'], ['8', 'Balance', 'balance']]);
        $page[] = self::piece('ue', 445, 653);

        self::assertStringContainsString('<td>currentAmountDue</td>', self::layout($page));
    }

    /** A ◦ item set in under a • item is a list inside it. */
    public function testAnIndentedBulletIsANestedList(): void
    {
        $page = [
            self::piece("\u{2022} Advantages: very secure", 72, 700),
            self::piece("\u{25E6} Streamlined payer experience", 90, 686),
            self::piece("\u{25E6} Data passed back", 90, 672),
            self::piece("\u{2022} Disadvantages: complex setup", 72, 658),
        ];

        self::assertSame(
            '<ul><li>Advantages: very secure<ul><li>Streamlined payer experience</li><li>Data passed back</li></ul></li><li>Disadvantages: complex setup</li></ul>',
            self::layout($page)
        );
    }

    /** A finished sentence ends its page\'s paragraph; the next page starts afresh. */
    public function testAFinishedParagraphDoesNotRunOntoTheNextPage(): void
    {
        self::assertSame(
            '<p>End of page one.</p><p>Start of page two</p>',
            self::layout([self::piece('End of page one.', 72, 100)], [self::piece('Start of page two', 72, 700)])
        );
    }

    /** One that stops mid-sentence, with the next page carrying on in lower case, is one paragraph. */
    public function testAParagraphRunsOnAcrossAPageBreak(): void
    {
        self::assertSame(
            '<p>Fellows receive a stipend (up to $250) after the meeting.</p>',
            self::layout([self::piece('Fellows receive a stipend (up', 72, 100)], [self::piece('to $250) after the meeting.', 72, 700)])
        );
    }

    /* ------------------------------------------- real PDFs, by dompdf */

    private static string $dir;

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/krepo-pdf-' . bin2hex(random_bytes(4));
        mkdir(self::$dir);
    }

    public static function tearDownAfterClass(): void
    {
        array_map('unlink', glob(self::$dir . '/*') ?: []);
        rmdir(self::$dir);
    }

    private static function pdf(string $html): string
    {
        $dompdf = new \Dompdf\Dompdf();
        $dompdf->loadHtml($html);
        $dompdf->render();

        return (string) $dompdf->output();
    }

    private static function png(int $w, int $h, bool $alpha = false): string
    {
        $img = imagecreatetruecolor($w, $h);
        if ($alpha) {
            imagesavealpha($img, true);
            imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
            imagefilledrectangle($img, 0, 0, intdiv($w, 2), $h - 1, imagecolorallocatealpha($img, 16, 84, 96, 0));
        } else {
            imagefill($img, 0, 0, imagecolorallocate($img, 16, 84, 96));
        }
        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    private static function jpeg(int $w, int $h): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 200, 30, 30));
        ob_start();
        imagejpeg($img);

        return (string) ob_get_clean();
    }

    public function testADocumentsHeadingParagraphsBoldAndItalic(): void
    {
        $r = new PdfReader(self::pdf(
            '<h1>Printer setup</h1>'
            . '<p>First paragraph is long enough that it wraps across more than one line on the page, so that the lines have to be joined back together.</p>'
            . '<p>Second paragraph with <strong>bold words</strong> and <em>italic words</em> in it.</p>'
        ));

        self::assertSame(
            '<h2>Printer setup</h2>'
            . '<p>First paragraph is long enough that it wraps across more than one line on the page, so that the lines have to be joined back together.</p>'
            . '<p>Second paragraph with <strong>bold words</strong> and <em>italic words</em> in it.</p>',
            $r->html()
        );
        self::assertTrue($r->has_text());
    }

    public function testCharactersComeThroughExactly(): void
    {
        $r = new PdfReader(self::pdf("<p>caf\u{E9} \u{201C}quoted\u{201D} \u{2014} 50% &amp; &lt;tags&gt;</p>"));

        self::assertSame("<p>caf\u{E9} \u{201C}quoted\u{201D} \u{2014} 50% &amp; &lt;tags&gt;</p>", $r->html());
    }

    public function testPicturesArePlacedAmongTheTextAtTheWidthTheyAreDrawn(): void
    {
        $png  = 'data:image/png;base64,' . base64_encode(self::png(40, 20));
        $jpeg = 'data:image/jpeg;base64,' . base64_encode(self::jpeg(30, 30));
        $r    = new PdfReader(self::pdf(
            '<p>Before</p><p><img src="' . $png . '" style="width:120px"></p><p>Middle</p>'
            . '<p><img src="' . $jpeg . '" style="width:60px"></p><p>After</p>'
        ));

        self::assertSame(
            '<p>Before</p><p><img src="' . Importer::IMAGE_TOKEN . '0" alt=""></p><p>Middle</p>'
            . '<p><img src="' . Importer::IMAGE_TOKEN . '1" alt=""></p><p>After</p>',
            $r->html()
        );

        $images = $r->images();
        self::assertCount(2, $images);
        self::assertSame(['image/png', 120], [$images[0]['mime'], $images[0]['width']]);
        self::assertSame(['image/jpeg', 60], [$images[1]['mime'], $images[1]['width']]);

        $first = getimagesizefromstring($images[0]['bytes']);
        self::assertSame([40, 20], [$first[0], $first[1]], 'the picture itself, rebuilt pixel for pixel');
        self::assertSame(self::jpeg(30, 30), $images[1]['bytes'], 'a JPEG is kept byte for byte');
    }

    /** A picture with transparency keeps it: the soft mask becomes the PNG's alpha. */
    public function testTransparencyIsKept(): void
    {
        $r      = new PdfReader(self::pdf('<p>x</p><img src="data:image/png;base64,' . base64_encode(self::png(20, 10, true)) . '">'));
        $images = $r->images();

        self::assertCount(1, $images);
        $gd = imagecreatefromstring($images[0]['bytes']);
        self::assertSame(0, (imagecolorat($gd, 2, 2) >> 24) & 0x7F, 'the drawn half is opaque');
        self::assertSame(127, (imagecolorat($gd, 17, 2) >> 24) & 0x7F, 'the clear half is clear');
    }

    /** A palette picture (as GD, or a two-colour PNG, writes it) comes back with its colours. */
    public function testAPalettePictureKeepsItsColours(): void
    {
        $img = imagecreate(12, 6);
        imagecolorallocate($img, 16, 84, 96);
        $red = imagecolorallocate($img, 200, 30, 30);
        imagefilledrectangle($img, 6, 0, 11, 5, $red);
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();

        $images = (new PdfReader(self::pdf('<p>x</p><img src="data:image/png;base64,' . base64_encode($png) . '">')))->images();

        self::assertCount(1, $images);
        $gd = imagecreatefromstring($images[0]['bytes']);
        self::assertSame([16, 84, 96], array_values(array_slice(imagecolorsforindex($gd, imagecolorat($gd, 1, 1)), 0, 3)));
        self::assertSame([200, 30, 30], array_values(array_slice(imagecolorsforindex($gd, imagecolorat($gd, 10, 4)), 0, 3)));
    }

    public function testAPdfWithNoTextIsAScan(): void
    {
        $r = new PdfReader(self::pdf('<img src="data:image/jpeg;base64,' . base64_encode(self::jpeg(50, 70)) . '">'));

        self::assertFalse($r->has_text());
        self::assertCount(1, $r->images());
    }

    public function testEveryPageIsRead(): void
    {
        $r = new PdfReader(self::pdf('<p>Page one.</p><div style="page-break-before: always"></div><p>Page two.</p>'));

        self::assertSame('<p>Page one.</p><p>Page two.</p>', $r->html());
    }

    /* ----------------------------------------------- through Importer */

    public function testImportingAPdfKeepsTheOriginalAndItsPictures(): void
    {
        $png = 'data:image/png;base64,' . base64_encode(self::png(40, 20));
        $r   = Importer::convert(self::pdf('<h1>Guide</h1><p>Step one.</p><img src="' . $png . '" style="width:90px">'), 'IT_guide.pdf');

        self::assertSame('IT guide', $r->title);
        self::assertTrue($r->keep_original);
        self::assertStringContainsString('<h2>Guide</h2>', $r->html);
        self::assertCount(1, $r->images);
        self::assertSame(90, $r->images[0]['width']);
        self::assertStringContainsString('src="' . Importer::IMAGE_TOKEN . '0"', $r->html);
    }

    public function testAScanImportsWithItsPicturesAndSaysSo(): void
    {
        $r = Importer::convert(self::pdf('<img src="data:image/jpeg;base64,' . base64_encode(self::jpeg(50, 70)) . '">'), 'scan.pdf');

        self::assertStringStartsWith(Importer::SCAN_NOTE, $r->html);
        self::assertStringNotContainsString('linked above', $r->html, 'only the caller knows whether the original was kept');
        self::assertCount(1, $r->images);
    }

    public function testSomethingThatIsNotAPdfCannotBeRead(): void
    {
        $this->expectException(ImportRefused::class);
        $this->expectExceptionMessage("Couldn't read this file.");
        Importer::convert('just text', 'fake.pdf');
    }

    public function testABrokenPdfCannotBeRead(): void
    {
        $log = self::$dir . '/error.log';
        $was = ini_set('error_log', $log);
        try {
            Importer::convert("%PDF-1.7\n1 0 obj << /Type /Catalog >> broken", 'broken.pdf');
            self::fail('a broken PDF was read');
        } catch (ImportRefused $e) {
            self::assertSame("Couldn't read this file.", $e->getMessage());
        } finally {
            ini_set('error_log', $was === false ? '' : $was);
        }

        self::assertStringContainsString('KnowledgeRepo import of a .pdf failed', (string) @file_get_contents($log), 'the reason is logged, not shown');
    }

    /** Any encryption is refused by the parser, even an owner password the PDF opens without. */
    public function testAPasswordProtectedPdfSaysItIsEncrypted(): void
    {
        $dompdf = new \Dompdf\Dompdf();
        $dompdf->loadHtml('<p>Secret</p>');
        $dompdf->render();
        $dompdf->getCanvas()->get_cpdf()->setEncryption('user', 'owner');

        $this->expectExceptionMessage(Importer::ENCRYPTED);
        Importer::convert((string) $dompdf->output(), 'locked.pdf');
    }

    public function testAnOwnerPasswordOnlyPdfSaysItIsEncrypted(): void
    {
        $dompdf = new \Dompdf\Dompdf();
        $dompdf->loadHtml('<p>Opens without a password</p>');
        $dompdf->render();
        $dompdf->getCanvas()->get_cpdf()->setEncryption('', 'owner');

        $this->expectExceptionMessage('This PDF is encrypted (even if it opens without a password). Print it to a new PDF, then import that.');
        Importer::convert((string) $dompdf->output(), 'restricted.pdf');
    }

    /** A PDF of more objects than any article holds is refused before it is parsed: parsing it could exhaust memory. */
    public function testAPdfOfTooManyObjectsIsRefusedUnparsed(): void
    {
        $bytes = "%PDF-1.4\n" . str_repeat("1 0 obj\n<< >>\nendobj\n", Importer::MAX_PDF_OBJECTS + 1);

        $this->expectExceptionMessage(Importer::PDF_TOO_COMPLEX);
        Importer::convert($bytes, 'huge.pdf');
    }
}
