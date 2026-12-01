<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use estuaries_modules\KnowledgeRepo\KnowledgeRepo;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * The scroll-to-text fragment appended to every search result link, so opening
 * an article lands on what was searched for rather than at the top of it.
 *
 * Pure string work with no database and no booted Core, which is the whole
 * reason it is testable: article_rows() and widget_rows() do nothing to the
 * fragment but pass it to a template.
 *
 * Worth testing because every failure mode here is SILENT. A malformed
 * directive does not error — the browser ignores it and the page opens at the
 * top, which is exactly what it did before this feature existed. So a fragment
 * that never matches anything is indistinguishable from the feature being off.
 */
final class SearchTextFragmentTest extends TestCase
{
    private function fragment(string $q): string
    {
        $repo = (new ReflectionClass(KnowledgeRepo::class))->newInstanceWithoutConstructor();

        return (new ReflectionMethod($repo, 'text_fragment'))->invoke($repo, $q);
    }

    private function terms(string $q): string
    {
        $repo = (new ReflectionClass(KnowledgeRepo::class))->newInstanceWithoutConstructor();

        return (new ReflectionMethod($repo, 'boolean_terms'))->invoke($repo, $q);
    }

    /**
     * The shelf and a category browse both call article_rows() with no query.
     * A bare '#:~:' there would be a broken fragment on every article link.
     */
    public function testAnEmptyQueryProducesNoFragmentAtAll(): void
    {
        $this->assertSame('', $this->fragment(''));
        $this->assertSame('', $this->fragment('   '));
    }

    /** A query of nothing but punctuation must not produce a directive either. */
    public function testAQueryWithNoWordsInItProducesNoFragment(): void
    {
        $this->assertSame('', $this->fragment('& - ...'));
    }

    public function testASingleWordGetsOneDirective(): void
    {
        $this->assertSame('#:~:text=oyster', $this->fragment('oyster'));
    }

    /**
     * One directive per word, NOT one phrase directive for the whole query.
     *
     * The search matches title OR content and ranks by relevance, so the words
     * an article matched on are frequently nowhere near each other; a phrase
     * directive would match nothing on most results.
     */
    public function testEachWordGetsItsOwnDirective(): void
    {
        $this->assertSame(
            '#:~:text=oyster&text=restoration',
            $this->fragment('oyster restoration')
        );
    }

    /**
     * The words highlighted are the words searched for. If these two ever drift
     * apart the highlight starts pointing at something the search did not match.
     */
    public function testTheFragmentAndTheSqlAreBuiltFromTheSameWords(): void
    {
        $this->assertSame('spaced* out*', $this->terms('  spaced   out  '));
        $this->assertSame('#:~:text=spaced&text=out', $this->fragment('  spaced   out  '));
    }

    /** Scrolling to the first "the" in an article is worse than not scrolling. */
    public function testStopwordsAreNotHighlighted(): void
    {
        $this->assertSame('#:~:text=fix&text=vpn', $this->fragment('how to fix the vpn'));
    }

    /**
     * The reason the stopword test above is a NAMED LIST and not a length test.
     * "S3" and "VM" are short and are usually the most distinctive word in the
     * query; "the" is not short and is never worth highlighting.
     */
    public function testShortButMeaningfulWordsSurvive(): void
    {
        $this->assertSame('#:~:text=S3&text=bucket', $this->fragment('S3 bucket'));
        $this->assertSame('#:~:text=VM', $this->fragment('VM'));
        $this->assertSame('#:~:text=PO&text=number', $this->fragment('what is my PO number?'));
    }

    /** All-stopword queries fall back to what was typed rather than to nothing. */
    public function testAQueryOfNothingButStopwordsStillHighlights(): void
    {
        $this->assertSame('#:~:text=the&text=and&text=of', $this->fragment('the and of'));
    }

    /**
     * The fragment is matched against rendered text, so trailing punctuation is
     * part of what is looked for — "really?" would only match text carrying the
     * question mark. The SQL side can leave it alone; fulltext ignores it.
     */
    public function testTrailingPunctuationIsTrimmedFromTheWords(): void
    {
        $this->assertSame('#:~:text=50%25&text=off&text=really', $this->fragment('50% off, really?'));
    }

    /**
     * A hyphenated word arrives as two words, because search_words() strips '-'
     * as a fulltext operator before either caller sees it. Both halves still
     * highlight, so this is recorded rather than fixed.
     */
    public function testAHyphenatedWordBecomesTwoDirectives(): void
    {
        $this->assertSame('#:~:text=well&text=known', $this->fragment('well-known'));
    }

    /**
     * '-' delimits the parts of a directive and '~' opens the fragment itself,
     * and rawurlencode() leaves both alone. Nothing can currently carry one
     * this far — search_words() strips them for the SQL — so the hand-encoding
     * is there to keep that true if the cleaner is ever loosened, which is
     * exactly what someone would do to make the test above stop splitting
     * "well-known". This asserts the property, not a route to it.
     */
    public function testNoDirectiveEverCarriesARawDelimiter(): void
    {
        foreach (['well-known host', '~tilde', 'a-b-c', 'oyster restoration'] as $q) {
            $directives = explode('&', substr($this->fragment($q), strlen('#:~:')));

            foreach ($directives as $directive) {
                $value = substr($directive, strlen('text='));
                $this->assertStringNotContainsString('-', $value, "raw '-' in [{$q}]");
                $this->assertStringNotContainsString('~', $value, "raw '~' in [{$q}]");
            }
        }
    }

    /** An ampersand separates directives, so one inside a word must be encoded. */
    public function testAnAmpersandInsideAWordIsEncoded(): void
    {
        $this->assertSame('#:~:text=R%26D', $this->fragment('R&D'));
    }

    /** A lone '&' is not something anyone is looking for. */
    public function testPunctuationOnlyWordsAreDroppedNotEncoded(): void
    {
        $this->assertSame('#:~:text=Software&text=Licenses', $this->fragment('Software & Licenses'));
    }

    public function testNonAsciiWordsArePercentEncoded(): void
    {
        $this->assertSame('#:~:text=caf%C3%A9', $this->fragment('café'));
    }

    /** Past a handful the URL is longer than the search that built it. */
    public function testTheNumberOfDirectivesIsCapped(): void
    {
        $fragment = $this->fragment('alpha bravo charlie delta echo foxtrot');

        $this->assertSame(4, substr_count($fragment, 'text='));
        $this->assertStringNotContainsString('echo', $fragment);
    }
}
