<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use estuaries_modules\KnowledgeRepo\KnowledgeRepo;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Tests\Support\FakeDB;

/**
 * What the search actually looks at, and what a quoted phrase means.
 *
 * Two defects, both of which returned confident wrong answers rather than
 * failing:
 *
 * 1. The FULLTEXT index sat on `content`, which is HTML. Every class name,
 *    inline style, attribute and URL was therefore a searchable word — six of
 *    the thirteen live articles matched "style" and six matched "href", and a
 *    search for "test" returned one whose only "test" was a data-testid in
 *    markup pasted from an email. content_to_text() feeds a derived column
 *    holding only what a reader can see.
 *
 * 2. A quoted phrase was pulled apart into loose words, so "Welcome to Windows"
 *    matched anything containing any of them.
 *
 * Both fixes are now core's — estuaries\Search — and the generic half of this
 * file moved with them to Tests\Unit\Core\SearchTest. What stays here is what
 * is true of THIS module: that content_text is what gets searched and the HTML
 * column never is, and that the shelf and the widget share one builder.
 */
final class SearchAccuracyTest extends TestCase
{
    /**
     * A repo on a MIGRATED database — 3.3.2 has run and content_text is there.
     *
     * search_sql() asks information_schema before it decides which columns to
     * name, because a server that has the code and not the column must get a
     * narrower search rather than a database error. Every assertion in this
     * file is about the migrated shape, so the probe is scripted as "yes".
     *
     * @see SearchSurvivesAnUnmigratedDatabaseTest for the other answer
     */
    private function repo(): KnowledgeRepo
    {
        $repo = (new ReflectionClass(KnowledgeRepo::class))->newInstanceWithoutConstructor();

        $db = new FakeDB();
        $db->willReturn('select', ['c' => 1]);

        $repo->db = $db;

        return $repo;
    }

    private function call(string $method, mixed ...$args): mixed
    {
        //ONE repo, not two: the second call used to build a fresh instance to
        //invoke against, which now means a fresh (unscripted) schema probe.
        $repo = $this->repo();

        return (new ReflectionMethod($repo, $method))->invoke($repo, ...$args);
    }

    private function text(string $html): string
    {
        return KnowledgeRepo::content_to_text($html);
    }

    /* ---------------- what gets indexed ---------------- */

    /** The exact shape of the reported bug. */
    public function testAttributeNamesAreNotIndexedAsWords(): void
    {
        $html = '<p>Open the <a data-testid="link-with-safety" href="https://x">link</a>.</p>';

        $this->assertSame('Open the link .', $this->text($html));
        $this->assertStringNotContainsStringIgnoringCase('testid', $this->text($html));
        $this->assertStringNotContainsStringIgnoringCase('href', $this->text($html));
    }

    public function testInlineStylesAreNotIndexedAsWords(): void
    {
        $text = $this->text('<p style="font-size: 1em; letter-spacing: -0.005em;">Hello</p>');

        $this->assertSame('Hello', $text);
    }

    /**
     * strip_tags() KEEPS the text between <style> and </style>, so the elements
     * have to be removed whole or the index fills with CSS.
     */
    public function testStyleAndScriptBodiesAreRemovedEntirely(): void
    {
        $html = '<style>.a { color: red; }</style><script>var x = 1;</script><p>Only this</p>';

        $this->assertSame('Only this', $this->text($html));
    }

    /**
     * A tag boundary is a word boundary. Without a space here
     * "<td>Alpha</td><td>Beta</td>" indexes as "AlphaBeta" and neither word is
     * findable — a silent hole rather than a visible bug.
     */
    public function testATagBoundarySeparatesWords(): void
    {
        $this->assertSame('Alpha Beta', $this->text('<td>Alpha</td><td>Beta</td>'));
    }

    public function testEntitiesAreDecodedAndWhitespaceCollapsed(): void
    {
        $this->assertSame('Fish & Chips', $this->text('<p>Fish &amp;&nbsp;Chips</p>'));
    }

    /** A comment can carry a '>' that would otherwise end the tag pattern early. */
    public function testCommentsAreRemovedEvenWhenTheyContainAngleBrackets(): void
    {
        $this->assertSame('Kept', $this->text('<!-- a > b --><p>Kept</p>'));
    }

    public function testAnEmptyOrTagOnlyArticleYieldsNothing(): void
    {
        $this->assertSame('', $this->text(''));
        $this->assertSame('', $this->text('<p><br></p>'));
    }

    /* ---------------- quoted phrases ---------------- */

    public function testAQuotedRunIsOneTermNotThreeWords(): void
    {
        $terms = $this->call('search_terms', '"Welcome to Windows"');

        $this->assertSame(['Welcome to Windows'], $terms['phrases']);
        $this->assertSame([], $terms['words'], 'the phrase must not also be searched loose');
    }

    public function testLooseWordsAndPhrasesCoexist(): void
    {
        $terms = $this->call('search_terms', 'oyster "Welcome to Windows" reef');

        $this->assertSame(['Welcome to Windows'], $terms['phrases']);
        $this->assertSame(['oyster', 'reef'], $terms['words']);
    }

    /**
     * The closing quote is optional. This runs on every keystroke, so requiring
     * both would leave the query loose until the moment someone finished typing.
     */
    public function testAnUnclosedQuoteStillMakesAPhrase(): void
    {
        $this->assertSame(['Welcome to Win'], $this->call('search_terms', '"Welcome to Win')['phrases']);
    }

    /**
     * Matched with LIKE, not a fulltext phrase search: InnoDB drops stopwords
     * inside a phrase, so AGAINST('"welcome to windows"') also matches
     * "Welcome from Windows" — and "to" is in its default stopword list.
     */
    public function testAPhraseIsMatchedExactlyAgainstTitleAndText(): void
    {
        [$sql, $params] = $this->call('search_sql', '"Welcome to Windows"', 'k');

        $this->assertStringNotContainsString('AGAINST', $sql, 'a phrase must not go to fulltext');
        $this->assertStringContainsString('k.title LIKE', $sql);
        $this->assertStringContainsString('k.content_text LIKE', $sql);
        //Both columns get the phrase whole. Asserted on the VALUES rather than
        //on placeholder names, which are core's to choose.
        $this->assertSame(['%Welcome to Windows%', '%Welcome to Windows%'], array_values($params));
    }

    /** Two phrases both have to hold, or quoting a second one would widen the search. */
    public function testEveryPhraseIsRequired(): void
    {
        [$sql, $params] = $this->call('search_sql', '"one two" "three four"');

        $this->assertSame(2, substr_count($sql, 'AND ('));
        $this->assertContains('%one two%', $params);
        $this->assertContains('%three four%', $params);
    }

    /** % and _ are LIKE wildcards; a phrase carrying one would match more than it says. */
    public function testLikeWildcardsInsideAPhraseAreEscaped(): void
    {
        [, $params] = $this->call('search_sql', '"50% off_now"');

        $this->assertContains('%50\\% off\\_now%', $params);
    }

    /**
     * PDO only permits a repeated named placeholder while emulation is on, and
     * that is a connection setting this has no business depending on. The names
     * themselves are core's to choose; what must hold here is that there are
     * two of them for the two columns.
     */
    public function testTitleAndTextGetSeparatePlaceholders(): void
    {
        [, $params] = $this->call('search_sql', '"a phrase"');

        $this->assertCount(2, $params);
        $this->assertSame(array_keys($params), array_unique(array_keys($params)));
    }

    /* ---------------- the query as a whole ---------------- */

    public function testLooseWordsStillGoToFulltextWildcarded(): void
    {
        [$sql, $params] = $this->call('search_sql', 'licen');

        $this->assertStringContainsString('MATCH(k.title, k.content_text)', $sql);
        $this->assertSame('licen*', $params['qbool']);
    }

    /** The HTML column must never be searched again. */
    public function testTheHtmlColumnIsNeverMatchedAgainst(): void
    {
        [$sql] = $this->call('search_sql', 'anything "and a phrase"');

        $this->assertStringNotContainsString('k.content)', $sql);
        $this->assertStringNotContainsString('k.content ', $sql);
    }

    /** A lone quote mid-typing has nothing searchable in it. */
    public function testAQueryWithNothingSearchableFiltersOnNothing(): void
    {
        [$sql, $params] = $this->call('search_sql', '"');

        $this->assertSame('', $sql);
        $this->assertSame([], $params);
        $this->assertFalse($this->call('has_search_terms', '"'));
        $this->assertTrue($this->call('has_search_terms', '"a phrase"'));
    }

    /* ---------------- the link ---------------- */

    /** A phrase is one directive, so the browser highlights the whole run. */
    public function testAPhraseBecomesASingleTextDirective(): void
    {
        $this->assertSame(
            '#:~:text=Welcome%20to%20Windows',
            $this->call('text_fragment', '"Welcome to Windows"')
        );
    }

    /** Phrases lead, so the four-directive cap never drops one for a loose word. */
    public function testPhrasesComeBeforeLooseWords(): void
    {
        $this->assertSame(
            '#:~:text=Welcome%20to%20Windows&text=oyster',
            $this->call('text_fragment', 'oyster "Welcome to Windows"')
        );
    }

    /**
     * The stopword fallback exists so an all-stopword query still highlights
     * something. With a phrase present there is already a better highlight, so
     * the loose stopwords stay dropped.
     */
    public function testStopwordsAreNotResurrectedWhenAPhraseIsPresent(): void
    {
        $this->assertSame(
            '#:~:text=Windows%20setup',
            $this->call('text_fragment', 'the "Windows setup" of')
        );
    }
}
