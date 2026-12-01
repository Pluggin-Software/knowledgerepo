<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use Tests\Support\Paths;
use estuaries\Tags;
use estuaries_modules\KnowledgeRepo\KnowledgeRepo;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\FakeDB;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * The shelf under the lists rule (3.7.0): the recently added or edited view on
 * top, and the full list searched, sorted and paged through estuaries\ListView.
 */
final class ShelfListTest extends TestCase
{
    private FakeDB $db;

    private function repo(): KnowledgeRepo
    {
        $repo = (new ReflectionClass(KnowledgeRepo::class))->newInstanceWithoutConstructor();

        $this->db = new FakeDB();
        $this->db->answerByQuery([
            //has_column(): every column and table is there
            'information_schema'                => ['c' => 1],
            'COUNT(DISTINCT k.mdsg_krepo_id)'   => ['c' => 3],
            'ORDER BY touched DESC'             => [
                ['mdsg_krepo_id' => 9, 'title' => 'Recent one', 'is_private' => 0, 'is_mine' => 0,
                 'user_first' => 'Ann', 'user_last' => 'Lee', 'touched' => '2026-10-01 09:00:00', 'is_edited' => 1],
            ],
            'GROUP BY k.mdsg_krepo_id'          => [
                ['mdsg_krepo_id' => 4, 'title' => 'Listed one', 'is_private' => 0, 'user_id' => 2,
                 'date_added' => '2026-09-01 09:00:00', 'date_modified' => null,
                 'user_first' => 'Bo', 'user_last' => 'Ng', 'touched' => '2026-09-01 09:00:00', 'is_edited' => 0],
            ],
        ]);
        $repo->db          = $this->db;
        $repo->links       = ['article' => '/k/article', 'index' => '/k', 'docx' => '/k/docx', 'pdf' => '/k/pdf'];
        $repo->module_path = Paths::module('KnowledgeRepo');

        (new ReflectionProperty(KnowledgeRepo::class, 'me'))->setValue($repo, 7);
        (new ReflectionProperty(KnowledgeRepo::class, 'my_roles'))->setValue($repo, [3]);

        //core's tags, on the same fake; tables are reported missing unless a
        //test says otherwise, so these tests are about the shelf alone
        $this->db->tableExists('core_tags', $this->withTags);
        $this->db->tableExists('core_tags_lu', $this->withTags);
        (new ReflectionProperty(KnowledgeRepo::class, 'tags'))->setValue(
            $repo,
            new Tags($this->db, [KnowledgeRepo::TAG_TABLE => ['label' => 'Knowledge Repo articles', 'owner' => 'KnowledgeRepo']])
        );

        return $repo;
    }

    private bool $withTags = false;

    private function shelf(array $src, string $cat = ''): string
    {
        return (new ReflectionMethod(KnowledgeRepo::class, 'shelf'))->invoke($this->repo(), $src, $cat);
    }

    private function pageQuery(): string
    {
        foreach (array_reverse($this->db->callsTo('select')) as $call) {
            if (str_contains($call['query'], 'GROUP BY k.mdsg_krepo_id')) {
                return $call['query'];
            }
        }

        self::fail('the list was never queried');
    }

    public function testAllArticlesOpensOnTheRecentViewAboveTheList(): void
    {
        $html = $this->shelf([]);

        self::assertStringContainsString('Recently added or edited', $html);
        self::assertStringContainsString('Edited 1 Oct 2026', $html);
        self::assertStringContainsString('Listed one', $html);
        self::assertLessThan(strpos($html, 'Listed one'), strpos($html, 'Recent one'));
    }

    /** A search replaces the recent view; clearing it (an empty value) brings it back. */
    public function testASearchReplacesTheRecentView(): void
    {
        self::assertStringNotContainsString('Recently added or edited', $this->shelf(['value' => 'printer']));
        self::assertStringContainsString('Recently added or edited', $this->shelf(['value' => '']));
    }

    /** A lone quote mid-typing is not a search, so the recent view stays. */
    public function testHalfTypedQuoteIsNotASearch(): void
    {
        self::assertStringContainsString('Recently added or edited', $this->shelf(['value' => '"']));
    }

    public function testACategoryIsAFilterAndGetsNoRecentView(): void
    {
        self::assertStringNotContainsString('Recently added or edited', $this->shelf([], 'bookmarks'));
    }

    public function testAnUnknownSortKeyNeverReachesTheSql(): void
    {
        $this->shelf(['sort' => 'k.title; DROP TABLE x', 'dir' => 'desc']);

        //the default column AND its direction: a bad key resets the whole sort
        self::assertStringContainsString('ORDER BY k.title ASC, k.mdsg_krepo_id ASC', $this->pageQuery());
        self::assertStringNotContainsString('DROP', $this->pageQuery());
    }

    public function testUpdatedSortsByWhicheverDateCameLast(): void
    {
        $this->shelf(['sort' => 'updated', 'dir' => 'desc']);

        self::assertMatchesRegularExpression(
            '/ORDER BY COALESCE\(GREATEST\(k\.date_added, k\.date_modified\).*\) DESC, k\.mdsg_krepo_id DESC/',
            $this->pageQuery()
        );
    }

    /** Three rows is one page, so page 5 is clamped to the first — not an empty table. */
    public function testThePageIsClampedAfterFiltering(): void
    {
        $this->shelf(['page' => '5']);

        self::assertStringContainsString('OFFSET 0', $this->pageQuery());
    }

    /** Each row offers the article as Word and as PDF, through the article page's own routes. */
    public function testEveryRowOffersBothDownloads(): void
    {
        $html = html_entity_decode($this->shelf(['value' => 'listed']));

        self::assertStringContainsString('href="/k/docx/4"', $html);
        self::assertStringContainsString('href="/k/pdf/4"', $html);
        self::assertStringContainsString('aria-label="Download Listed one as PDF"', $html);
    }

    /** Every header and pager button carries the category, so sorting stays inside it. */
    public function testTheControlsCarryTheCategory(): void
    {
        self::assertStringContainsString('data-cat="bookmarks"', $this->shelf([], 'bookmarks'));
    }

    /** The panel clears on an empty query rather than dropping the repo under the header. */
    public function testThePanelAnswersAnEmptyQueryWithNothing(): void
    {
        self::assertSame('', $this->repo()->ajax_search_panel([], ['q' => '', 'page' => '2']));
    }

    /**
     * The box is core's debounced, aborting .es_livesearch — not a binding that
     * fires per keystroke — and sits inside the .es_list the headers find it by.
     */
    public function testTheShelfBoxIsTheCoreLiveSearch(): void
    {
        $dir  = Paths::module('KnowledgeRepo') . '/assets/templates/';
        $twig = new Environment(new ArrayLoader(['p' => file_get_contents($dir . 'page.twig')]), ['autoescape' => false]);
        $html = $twig->render('p', [
            'content' => '', 'links' => ['index' => '/k'], 'is_admin' => false,
            'search'  => ['box' => true, 'panel' => false, 'useclass' => 'K', 'usemethod' => 'ajax_search', 'cat' => ''],
        ]);

        self::assertStringContainsString('es_livesearch krepo-search', $html);
        self::assertStringNotContainsString('html_element_post', $html);
        self::assertMatchesRegularExpression('/class="krepo es_list"/', $html);
    }

    /* ---- tags (3.10.0) --------------------------------------------------- */

    private function taggedShelf(array $src): string
    {
        $this->withTags = true;
        $repo = $this->repo();
        $this->db->answerByQuery([
            'WHERE slug = :slug'       => ['core_tags_id' => 3, 'name' => 'Budget', 'slug' => 'budget'],
            'FROM core_tags_lu lu'     => [['attachment_id' => 4, 'core_tags_id' => 3, 'name' => 'Budget', 'slug' => 'budget']],
        ]);

        return (new ReflectionMethod(KnowledgeRepo::class, 'shelf'))->invoke($repo, $src, '');
    }

    /**
     * Filtering by tag is a JOIN inside the list's own query, so it is inside
     * visibility_sql() too: a tag never finds a private article the reader may
     * not see.
     */
    public function testATagFiltersInsideTheVisibilityRule(): void
    {
        $this->taggedShelf(['tag' => 'Budget']);

        $sql = $this->pageQuery();
        self::assertStringContainsString('JOIN core_tags_lu tg_lu', $sql);
        self::assertStringContainsString('tg.slug = :tg_slug', $sql);
        self::assertStringContainsString('k.deleted = 0', $sql);
        self::assertStringContainsString('k.is_private = 0', $sql);
    }

    public function testATagIsAFilterAndGetsNoRecentView(): void
    {
        $html = $this->taggedShelf(['tag' => 'budget']);

        self::assertStringNotContainsString('Recently added or edited', $html);
        self::assertStringContainsString('Tagged “Budget”', $html);
        self::assertStringContainsString('data-tag="budget"', $html, 'sorting and paging keep the tag');
    }

    public function testEveryRowShowsItsTags(): void
    {
        $html = $this->taggedShelf([]);

        //html_attr escapes the slash in the base link, so match from the query on
        self::assertStringContainsString('?tag=budget">Budget</a>', $html);
    }

    /** A link to a tag since deleted opens the whole shelf rather than an empty one. */
    public function testAnUnknownTagIsNoFilter(): void
    {
        $this->withTags = true;
        $repo = $this->repo();
        $this->db->answerByQuery(['WHERE slug = :slug' => []]);

        $html = (new ReflectionMethod(KnowledgeRepo::class, 'shelf'))->invoke($repo, ['tag' => 'gone'], '');

        self::assertStringNotContainsString('tg.slug', $this->pageQuery());
        self::assertStringContainsString('Recently added or edited', $html);
    }

    /** The sidebar's tags are counted inside the visibility rule as well. */
    public function testTheTagListCountsOnlyWhatTheReaderCanSee(): void
    {
        $this->withTags = true;
        $repo = $this->repo();
        $this->db->answerByQuery(['GROUP BY tg.core_tags_id' => [['slug' => 'budget', 'name' => 'Budget', 'article_count' => 2]]]);

        $list = (new ReflectionMethod(KnowledgeRepo::class, 'tag_list'))->invoke($repo, 'budget');

        self::assertSame([['slug' => 'budget', 'name' => 'Budget', 'article_count' => 2, 'selected' => true]], $list);
        $sql = $this->db->lastQuery();
        self::assertStringContainsString('JOIN core_tags_lu tg_lu', $sql);
        self::assertStringContainsString('k.is_private = 0', $sql);
    }

    /**
     * Saving applies tags only when the form carried the field: an empty
     * multi-select posts nothing, which must clear, while a post with no tag
     * field must not. And editors get them too — a tag grants nobody anything.
     */
    public function testSavingTagsIsGatedOnTheFieldMarkerNotOnManaging(): void
    {
        $src  = file_get_contents(Paths::module('KnowledgeRepo') . '/KnowledgeRepo.php');
        $save = substr($src, strpos($src, 'public function save_article('));
        $save = substr($save, 0, strpos($save, "\n    }\n"));

        $tagAt    = strpos($save, "->set(self::TAG_TABLE");
        $markerAt = strpos($save, "!empty(\$post['tags_field'])");
        $manageAt = strpos($save, 'if ($manager) {');

        self::assertNotFalse($tagAt);
        self::assertNotFalse($markerAt);
        self::assertLessThan($tagAt, $markerAt);
        self::assertLessThan($manageAt, $tagAt, 'tags are applied before, not inside, the managers-only block');
    }
}
