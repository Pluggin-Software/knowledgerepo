<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use Tests\Support\Paths;
use estuaries\Core;
use estuaries\Tags;
use estuaries\Templater;
use estuaries_modules\KnowledgeRepo\KnowledgeRepo;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\FakeDB;

/**
 * Folders (Knowledge Repo 3.12.0): browsing a folder shows what is filed
 * directly in it, searching looks through its whole branch; the four views
 * render; a removed folder's contents move up; a move obeys FolderTree's rules.
 *
 * The shelf here: Software (1) > Adobe (2) > Acrobat (3); Software > R&D tools (4).
 */
final class FoldersTest extends TestCase
{
    private FakeDB $db;

    private const FOLDERS = [
        ['mdsg_krepo_cats_id' => 1, 'parent_id' => null, 'title' => 'Software', 'is_system' => 0, 'sort_order' => 0, 'is_private' => 0, 'user_id' => null, 'article_count' => 2],
        ['mdsg_krepo_cats_id' => 2, 'parent_id' => 1, 'title' => 'Adobe', 'is_system' => 0, 'sort_order' => 0, 'is_private' => 0, 'user_id' => null, 'article_count' => 3],
        ['mdsg_krepo_cats_id' => 3, 'parent_id' => 2, 'title' => 'Acrobat', 'is_system' => 0, 'sort_order' => 0, 'is_private' => 0, 'user_id' => null, 'article_count' => 1],
        ['mdsg_krepo_cats_id' => 4, 'parent_id' => 1, 'title' => 'R&D tools', 'is_system' => 0, 'sort_order' => 0, 'is_private' => 0, 'user_id' => null, 'article_count' => 0],
    ];

    private function repo(string $view = 'list', bool $admin = false): KnowledgeRepo
    {
        $repo = (new ReflectionClass(KnowledgeRepo::class))->newInstanceWithoutConstructor();

        $this->db = new FakeDB();
        $this->db->tablesDefault(true);
        $this->db->tableExists('core_tags', false);
        $this->db->answerByQuery([
            'information_schema'                 => ['c' => 1],
            'FROM mdsg_krepo_prefs'              => ['view' => $view],
            'c.title, c.is_system, c.sort_order' => self::FOLDERS,
            'WHERE deleted = 0 AND is_private = 0' => self::FOLDERS,
            'FROM mdsg_krepo_shares sf'          => [],
            'COUNT(DISTINCT k.mdsg_krepo_id)'    => ['c' => 1],
            'GROUP BY k.mdsg_krepo_id'           => [
                ['mdsg_krepo_id' => 9, 'title' => 'Seats & licenses', 'is_private' => 0, 'user_id' => 2,
                 'date_added' => '2026-09-01 09:00:00', 'date_modified' => null, 'user_first' => 'Bo', 'user_last' => 'Ng',
                 'touched' => '2026-09-01 09:00:00', 'is_edited' => 0, 'excerpt' => 'Who holds which seat'],
            ],
            'JOIN mdsg_krepo_cats_lu lu ON lu.mdsg_krepo_id = k.mdsg_krepo_id AND lu.mdsg_krepo_cats_id = :folder' => [
                ['mdsg_krepo_id' => 11, 'title' => 'Peek title', 'is_private' => 0, 'user_id' => 2, 'touched' => null],
            ],
            'COUNT(*) AS c'                      => ['c' => 0],
        ]);

        $core = $this->createStub(Core::class);
        $repo->core        = $core;
        $repo->db          = $this->db;
        $repo->get         = [];
        $repo->links       = ['article' => '/k/article', 'index' => '/k', 'docx' => '/k/docx', 'pdf' => '/k/pdf',
                              'categories' => '/k/categories', 'editcategory' => '/k/editcategory'];
        $repo->module_path = Paths::module('KnowledgeRepo');
        $repo->is_admin    = $admin;

        (new ReflectionProperty(KnowledgeRepo::class, 'me'))->setValue($repo, 7);
        (new ReflectionProperty(KnowledgeRepo::class, 'my_roles'))->setValue($repo, $admin ? [3, 2] : [3]);
        //core's tags on the same fake, reported not installed: these tests are about folders
        (new ReflectionProperty(KnowledgeRepo::class, 'tags'))->setValue(
            $repo,
            new Tags($this->db, [KnowledgeRepo::TAG_TABLE => ['label' => 'Knowledge Repo articles', 'owner' => 'KnowledgeRepo']])
        );

        return $repo;
    }

    private function call(KnowledgeRepo $repo, string $method, ...$args)
    {
        return (new ReflectionMethod(KnowledgeRepo::class, $method))->invoke($repo, ...$args);
    }

    private function listQuery(): array
    {
        foreach (array_reverse($this->db->callsTo('select')) as $call) {
            if (str_contains($call['query'], 'GROUP BY k.mdsg_krepo_id')) {
                return $call;
            }
        }
        self::fail('the list was never queried');
    }

    public function testBrowsingAFolderShowsOnlyWhatIsFiledDirectly(): void
    {
        $html = $this->call($this->repo(), 'shelf', [], '1');

        self::assertStringContainsString('lu.mdsg_krepo_cats_id = :cat', $this->listQuery()['query']);
        self::assertSame(1, $this->listQuery()['params']['cat']);
        self::assertStringContainsString('aria-label="Folder path"', $html);
        self::assertStringContainsString('>Adobe</a>', $html, 'its subfolders come first');
        self::assertStringContainsString('>R&amp;D tools</a>', $html, 'escaped once, never twice');
        self::assertStringNotContainsString('&amp;amp;', $html);
    }

    public function testSearchingAFolderLooksThroughItsWholeBranch(): void
    {
        $html = $this->call($this->repo(), 'shelf', ['q' => 'seat'], '1');
        $call = $this->listQuery();

        self::assertStringContainsString('lu.mdsg_krepo_cats_id IN (', $call['query']);
        $branch = array_values(array_filter($call['params'], fn($v, $k) => str_starts_with((string) $k, 'br_f'), ARRAY_FILTER_USE_BOTH));
        self::assertEqualsCanonicalizing([1, 2, 3, 4], $branch);
        self::assertStringNotContainsString('krepo-folder-row', $html, 'results are articles, no folders');
    }

    public function testASearchShowsListWhateverTheView(): void
    {
        $html = $this->call($this->repo('stacks'), 'shelf', ['q' => 'seat'], '1');

        self::assertStringContainsString('krepo-folder-table', $html);
        self::assertStringNotContainsString('krepo-stacks', $html);
    }

    /** @return array<string, array{string, string}> */
    public static function views(): array
    {
        return [
            'list'    => ['list', 'krepo-folder-table'],
            'icons'   => ['icons', 'krepo-icons'],
            'columns' => ['columns', 'krepo-columns'],
            'stacks'  => ['stacks', 'krepo-stacks'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('views')]
    public function testEachViewRenders(string $view, string $marker): void
    {
        $html = $this->call($this->repo($view), 'shelf', [], '1');

        self::assertStringContainsString($marker, $html);
        self::assertStringContainsString('Seats &amp; licenses', $html);
        self::assertStringContainsString('R&amp;D tools', $html);
        self::assertStringNotContainsString('&amp;amp;', $html);
        self::assertStringContainsString('class="krepo-view on" data-view="' . $view . '"', $html);
    }

    public function testStacksPeekIntoEachFolderAndShowExcerpts(): void
    {
        $html = $this->call($this->repo('stacks'), 'shelf', [], '1');

        self::assertStringContainsString('<span>Peek title</span>', $html);
        self::assertStringContainsString('Who holds which seat', $html, 'from the plain-text copy');
    }

    public function testColumnsRunAlongThePath(): void
    {
        $html = $this->call($this->repo('columns'), 'shelf', [], '2');

        //the top level, then Software's contents, then Adobe's own
        self::assertSame(3, substr_count($html, '<ul class="krepo-col'));
        self::assertStringContainsString('class="on-path"', $html);
        //Finder's columns: a parent's column lists its ARTICLES too (3.12.1)
        self::assertStringContainsString('<span class="krepo-doc-icon" aria-hidden="true"></span>Peek title', $html);
        //and every column but the top is a drop target for its own folder
        self::assertStringContainsString('<ul class="krepo-col krepo-drop" data-folder="1">', $html, "Software's column");
        self::assertStringContainsString('<ul class="krepo-col krepo-drop" data-folder="2">', $html, "Adobe's column");
        self::assertSame(1, substr_count($html, '<ul class="krepo-col">'), 'the top level holds no articles and takes no drop');
    }

    public function testTheSidebarTreeOpensTheWayToTheFolderBeingRead(): void
    {
        $rows = $this->call($this->repo(), 'sidebar_folders', 3);
        $by   = array_column($rows, null, 'mdsg_krepo_cats_id');

        self::assertSame([0, 1, 2, 1], array_column($rows, 'depth'));
        self::assertTrue($by[1]['is_open'] && $by[2]['is_open'], 'Software and Adobe open on the way to Acrobat');
        self::assertTrue($by[3]['shown']);
        self::assertTrue($by[4]['shown'], 'a sibling inside an open folder shows');
    }

    /* ---- "Move to…" for an article (3.12.4) ----------------------------- */

    public function testAnArticleTheReaderMayRefileHasMoveTo(): void
    {
        //an admin, and the article is public: may decide its filing
        $repo = $this->repo('list', true);
        $this->db->answerByQuery(['SELECT c.mdsg_krepo_cats_id, c.title, c.sort_order, c.is_system, c.user_id, c.parent_id' => self::FOLDERS]);

        $html = $this->call($repo, 'shelf', [], '1');

        self::assertStringContainsString('class="krepo-move-article" data-article="9"', $html);
        self::assertStringContainsString('<template id="krepo_file_places" data-from="1">', $html);
        self::assertStringContainsString('<option value="2">— Adobe</option>', $html);
        self::assertStringContainsString('<option value="4">— R&amp;D tools</option>', $html);
        self::assertStringNotContainsString('<option value="1">', $html, 'never the folder it is already in');
    }

    /** @return array<string, array{string}> */
    public static function viewsWithMoveTo(): array
    {
        return ['icons' => ['icons'], 'stacks' => ['stacks']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('viewsWithMoveTo')]
    public function testIconsAndStacksOfferMoveToo(string $view): void
    {
        $repo = $this->repo($view, true);
        $this->db->answerByQuery(['SELECT c.mdsg_krepo_cats_id, c.title, c.sort_order, c.is_system, c.user_id, c.parent_id' => self::FOLDERS]);

        self::assertStringContainsString('krepo-move-article', $this->call($repo, 'shelf', [], '1'));
    }

    public function testSomeoneWhoMayNotRefileItSeesNoMoveTo(): void
    {
        //not an admin, and somebody else's article
        $html = $this->call($this->repo(), 'shelf', [], '1');

        self::assertStringNotContainsString('krepo-move-article', $html);
        self::assertStringNotContainsString('krepo_file_places', $html);
    }

    /* ---- moving and removing -------------------------------------------- */

    private function moveRepo(): KnowledgeRepo
    {
        $repo = $this->repo('list', true);
        $this->db->answerByQuery([
            'WHERE c.mdsg_krepo_cats_id = :id AND c.deleted = 0' => function (array $p): array {
                foreach (self::FOLDERS as $f) {
                    if ($f['mdsg_krepo_cats_id'] === (int) $p['id']) {
                        return $f;
                    }
                }

                return [];
            },
        ]);

        return $repo;
    }

    public function testAFolderCannotMoveIntoItsOwnBranch(): void
    {
        $answer = json_decode($this->moveRepo()->ajax_move_folder([], ['folder' => 1, 'parent' => 3]), true);

        self::assertFalse($answer['ok']);
        self::assertStringContainsString('inside itself', $answer['error']);
        self::assertSame([], array_filter($this->db->callsTo('update'), fn($c) => str_contains($c['query'], 'SET parent_id')));
    }

    public function testAShelfFolderCannotGoInsideAPrivateOne(): void
    {
        $answer = json_decode($this->moveRepo()->ajax_move_folder([], ['folder' => 4, 'parent' => 99]), true);

        self::assertFalse($answer['ok']);
    }

    public function testAGoodMoveSetsTheParent(): void
    {
        $answer = json_decode($this->moveRepo()->ajax_move_folder([], ['folder' => 4, 'parent' => 2]), true);

        self::assertTrue($answer['ok']);
        $update = array_values(array_filter($this->db->callsTo('update'), fn($c) => str_contains($c['query'], 'SET parent_id')))[0];
        self::assertSame(['parent' => 2, 'id' => 4], $update['params']);
    }

    public function testOnlyAnAdminMovesAShelfFolder(): void
    {
        $repo = $this->moveRepo();
        $repo->is_admin = false;

        self::assertFalse(json_decode($repo->ajax_move_folder([], ['folder' => 4, 'parent' => 2]), true)['ok']);
    }

    public function testRemovingAFolderMovesWhatWasInsideUpALevel(): void
    {
        $repo = $this->moveRepo();

        $repo->delete_category(2);

        $up = array_values(array_filter($this->db->callsTo('update'), fn($c) => str_contains($c['query'], 'SET parent_id = :parent WHERE parent_id = :id')));
        self::assertSame(['parent' => 1, 'id' => 2], $up[0]['params'], "Adobe's folders go into Software");

        $refile = array_values(array_filter($this->db->callsTo('insert'), fn($c) => str_contains($c['query'], 'INSERT IGNORE INTO mdsg_krepo_cats_lu')));
        self::assertSame(['parent' => 1, 'id' => 2], $refile[0]['params'], "and Adobe's articles are filed in Software too");
    }

    public function testRemovingATopLevelFolderMovesItsFoldersToTheTop(): void
    {
        $repo = $this->moveRepo();

        $repo->delete_category(1);

        $up = array_values(array_filter($this->db->callsTo('update'), fn($c) => str_contains($c['query'], 'WHERE parent_id = :id')));
        self::assertNull($up[0]['params']['parent']);
        self::assertSame([], array_filter($this->db->callsTo('insert'), fn($c) => str_contains($c['query'], 'SELECT mdsg_krepo_id, :parent')),
            'no parent to file its articles in; they keep their other folders');
    }

    /* ---- dropping an article: a move, Finder-style (3.12.1) ------------- */

    /** A repo where the reader may file into (and out of) the folders listed. */
    private function filingRepo(array $fileable): KnowledgeRepo
    {
        $repo = $this->repo();
        $this->db->answerByQuery([
            'FROM mdsg_krepo_cats c WHERE c.mdsg_krepo_cats_id = :folder' =>
                fn(array $p): array => ['c' => in_array((int) $p['folder'], $fileable, true) ? 1 : 0],
        ]);

        return $repo;
    }

    private function filed(): array
    {
        return array_map(fn($c) => $c['params'], array_values(array_filter($this->db->callsTo('insert'),
            fn($c) => str_contains($c['query'], 'INSERT IGNORE INTO mdsg_krepo_cats_lu'))));
    }

    private function unfiled(): array
    {
        return array_map(fn($c) => $c['params'], array_values(array_filter($this->db->callsTo('delete'),
            fn($c) => str_contains($c['query'], 'DELETE FROM mdsg_krepo_cats_lu'))));
    }

    public function testDraggingFromOneFolderToAnotherMovesTheArticle(): void
    {
        $answer = $this->call($this->filingRepo([1, 2]), 'file_article', 9, 2, 1);

        self::assertSame(['ok' => true, 'moved' => true], $answer);
        self::assertSame([['id' => 9, 'cat' => 2]], $this->filed(), 'into the new folder');
        self::assertSame([['id' => 9, 'cat' => 1]], $this->unfiled(), 'out of the one it came from, and only that one');
    }

    public function testWithOptionHeldOrFromNoFolderItIsOnlyAdded(): void
    {
        $answer = $this->call($this->filingRepo([1, 2]), 'file_article', 9, 2, 0);

        self::assertSame(['ok' => true, 'moved' => false], $answer);
        self::assertSame([['id' => 9, 'cat' => 2]], $this->filed());
        self::assertSame([], $this->unfiled());
    }

    public function testAFolderItCannotLeaveKeepsItAndSaysSo(): void
    {
        //e.g. the automatic personal folder, or a shared folder held read-only
        $answer = $this->call($this->filingRepo([2]), 'file_article', 9, 2, 7);

        self::assertTrue($answer['ok']);
        self::assertFalse($answer['moved']);
        self::assertStringContainsString('stays where it was', $answer['note']);
        self::assertSame([], $this->unfiled());
    }

    public function testAFolderItCannotEnterChangesNothing(): void
    {
        $answer = $this->call($this->filingRepo([1]), 'file_article', 9, 2, 1);

        self::assertFalse($answer['ok']);
        self::assertSame([], $this->filed());
        self::assertSame([], $this->unfiled(), 'never taken out of the old one when the new one refuses');
    }

    public function testDroppingOnTheFolderItIsInDoesNothing(): void
    {
        $this->call($this->filingRepo([1]), 'file_article', 9, 1, 1);

        self::assertSame([], $this->filed());
        self::assertSame([], $this->unfiled());
    }

    /* ---- "New folder", where you are (3.12.1) ---------------------------- */

    private function newFolder(bool $admin, array $post, array $extra_folders = []): array
    {
        $repo = $this->moveRepo();
        $repo->is_admin = $admin;
        if ($extra_folders) {
            $this->db->answerByQuery([
                'WHERE c.mdsg_krepo_cats_id = :id AND c.deleted = 0' => function (array $p) use ($extra_folders): array {
                    foreach (array_merge(self::FOLDERS, $extra_folders) as $f) {
                        if ($f['mdsg_krepo_cats_id'] === (int) $p['id']) {
                            return $f;
                        }
                    }

                    return [];
                },
            ]);
        }
        $this->db->willReturn('insert', 77);

        return json_decode($repo->ajax_new_folder([], $post), true);
    }

    private function inserted(): ?array
    {
        foreach ($this->db->callsTo('insert') as $c) {
            if (str_contains($c['query'], 'INSERT INTO mdsg_krepo_cats')) {
                return $c;
            }
        }

        return null;
    }

    public function testAnAdminMakesAShelfFolderInsideTheOneTheyAreIn(): void
    {
        $answer = $this->newFolder(true, ['parent' => 2, 'title' => 'Acrobat Pro']);

        self::assertSame(['ok' => true, 'url' => '/k?cat=77'], $answer);
        self::assertSame(['title' => 'Acrobat Pro', 'parent' => 2], $this->inserted()['params']);
        self::assertStringNotContainsString('is_private', $this->inserted()['query'], 'a shelf folder');
    }

    public function testOnlyAnAdminAddsToTheShelf(): void
    {
        self::assertFalse($this->newFolder(false, ['parent' => 2, 'title' => 'Mine'])['ok']);
        self::assertNull($this->inserted());
    }

    public function testATopLevelFolderIsPrivateUnlessAnAdminAsksForTheShelf(): void
    {
        $this->newFolder(false, ['parent' => 0, 'title' => 'Notes', 'kind' => 'shelf']);
        self::assertStringContainsString('is_private', $this->inserted()['query'], 'asking for the shelf is not enough');
        self::assertSame(['title' => 'Notes', 'me' => 7, 'parent' => null], $this->inserted()['params']);
    }

    public function testInsideAPrivateFolderOnlyItsOwnerAddsFolders(): void
    {
        $theirs = ['mdsg_krepo_cats_id' => 30, 'parent_id' => null, 'title' => 'Theirs', 'is_system' => 0, 'sort_order' => 0,
                   'is_private' => 1, 'user_id' => 99, 'article_count' => 0];

        self::assertFalse($this->newFolder(true, ['parent' => 30, 'title' => 'x'], [$theirs])['ok'], 'not even an admin');
        self::assertNull($this->inserted());
    }

    public function testAFolderNeedsAName(): void
    {
        self::assertFalse($this->newFolder(true, ['parent' => 2, 'title' => '   '])['ok']);
        self::assertNull($this->inserted());
    }

    /* ---- the article's folders ------------------------------------------ */

    public function testTheArticleShowsPathsAndCountsFoldersItCannotName(): void
    {
        $html = Templater::fill_template(
            Paths::module('KnowledgeRepo') . '/assets/templates/content-article.twig', null, [
                'links'   => ['index' => '/k'],
                'article' => [
                    'mdsg_krepo_id' => 9, 'title' => 'Seats', 'content' => '', 'user_first' => 'Bo', 'user_last' => 'Ng',
                    'folder_paths'  => [[['id' => 1, 'title' => 'Software', 'is_private' => 0], ['id' => 4, 'title' => 'R&D tools', 'is_private' => 0]]],
                    'hidden_folders' => 2, 'tags' => [], 'secret' => ['readable' => true, 'value' => ''],
                ],
            ]
        );

        self::assertStringContainsString('>Software</a>', $html);
        self::assertStringContainsString('>R&amp;D tools</a>', $html);
        self::assertStringContainsString('and 2 other private folders', $html);
    }

    /* ---- folders in search results (3.13.0) ----------------------------- */

    /** The "Folders" section of a results list, or '' when there is none. */
    private static function folderHits(string $html): string
    {
        return preg_match('~<section class="krepo-folder-hits".*?</section>~s', $html, $m) ? $m[0] : '';
    }

    public function testASearchOfAllArticlesListsMatchingFoldersApartFromArticles(): void
    {
        $repo = $this->repo();
        $this->call($repo, 'category_list');
        $html = $this->call($repo, 'shelf', ['q' => 'adobe'], '');
        $hits = self::folderHits($html);

        self::assertStringContainsString('href="/k?cat=2"', html_entity_decode($hits));
        self::assertStringContainsString('>Adobe</a>', $hits);
        self::assertStringContainsString('in Software', $hits, 'a hit says where it is');
        self::assertStringNotContainsString('Acrobat', $hits, 'its title matched, not its path');
        self::assertStringContainsString('Seats &amp; licenses', $html);
        self::assertLessThan(strpos($html, 'Seats &amp; licenses'), strpos($html, $hits), 'folders come first');
        self::assertStringContainsString('>Articles<', $html, 'and the articles are headed as such');
    }

    public function testEveryWordMustMatchAFolderTitle(): void
    {
        $repo = $this->repo();
        $this->call($repo, 'category_list');

        self::assertStringContainsString('R&amp;D tools', self::folderHits($this->call($repo, 'shelf', ['q' => 'tools r&d'], '')));
        self::assertSame('', self::folderHits($this->call($repo, 'shelf', ['q' => 'tools adobe'], '')));
    }

    /** By path: a folder sits with the one it is in, not ahead of the top level. */
    public function testFolderHitsAreInPathOrder(): void
    {
        $repo = $this->repo();
        $this->call($repo, 'category_list');
        $hits = self::folderHits($this->call($repo, 'shelf', ['q' => 'a'], ''));

        preg_match_all('~>([^<]+)</a>~', $hits, $m);
        self::assertSame(['Software', 'Adobe', 'Acrobat'], $m[1]);
    }

    public function testASearchInsideAFolderFindsOnlyFoldersBelowIt(): void
    {
        $repo = $this->repo();

        self::assertStringContainsString('>Acrobat</a>', self::folderHits($this->call($repo, 'shelf', ['q' => 'acro'], '1')));
        self::assertSame('', self::folderHits($this->call($repo, 'shelf', ['q' => 'software'], '2')), 'not itself, not above it');
        self::assertSame('', self::folderHits($this->call($repo, 'shelf', ['q' => 'tools'], '2')), 'not a sibling branch');
    }

    public function testNoSearchNoFolderHits(): void
    {
        $repo = $this->repo();
        $this->call($repo, 'category_list');

        self::assertSame('', self::folderHits($this->call($repo, 'shelf', [], '')));
        self::assertSame('', self::folderHits($this->call($repo, 'shelf', ['q' => '"'], '')));
    }

    /** Bookmarks, Shared with me and Removed are lists of articles, not places with folders. */
    public function testASpecialListShowsNoFolderHits(): void
    {
        $repo = $this->repo();
        $this->call($repo, 'category_list');

        foreach (['bookmarks', 'shared', 'removed'] as $special) {
            self::assertSame('', self::folderHits($this->call($repo, 'shelf', ['q' => 'adobe'], $special)), $special);
        }
    }

    /** Folders are listed once, above page 1, not again on every page of articles. */
    public function testOnlyTheFirstPageCarriesFolderHits(): void
    {
        $repo = $this->repo();
        $this->call($repo, 'category_list');
        $this->db->answerByQuery(['COUNT(DISTINCT k.mdsg_krepo_id)' => ['c' => 60]]);

        self::assertNotSame('', self::folderHits($this->call($repo, 'shelf', ['q' => 'adobe', 'page' => '1'], '')));
        self::assertSame('', self::folderHits($this->call($repo, 'shelf', ['q' => 'adobe', 'page' => '2'], '')));
    }

    public function testFoldersButNoArticlesSaysSoPlainly(): void
    {
        $repo = $this->repo();
        $this->call($repo, 'category_list');
        $this->db->answerByQuery(['COUNT(DISTINCT k.mdsg_krepo_id)' => ['c' => 0]]);

        $html = $this->call($repo, 'shelf', ['q' => 'adobe'], '');

        self::assertNotSame('', self::folderHits($html));
        self::assertStringContainsString('No articles matched', $html);
        self::assertStringNotContainsString('Nothing matched that', $html);
    }

    /* ---- the dashboard widget's search finds folders too (3.13.1) ------- */

    private static function widgetFolders(string $html): string
    {
        return preg_match('~<div class="krepo-widget-folders".*?</ul>~s', $html, $m) ? $m[0] : '';
    }

    public function testTheWidgetSearchListsMatchingFoldersApartFromArticles(): void
    {
        $html = $this->call($this->repo(), 'ajax_widget_search', [], ['value' => 'adobe']);
        $hits = self::widgetFolders($html);

        self::assertStringContainsString('href="/k?cat=2"', html_entity_decode($hits));
        self::assertStringContainsString('>Adobe</a>', $hits);
        self::assertStringContainsString('in Software', $hits);
        self::assertStringContainsString('Seats &amp; licenses', $html);
        self::assertLessThan(strpos($html, 'Seats &amp; licenses'), strpos($html, $hits), 'folders come first');
        self::assertStringContainsString('>Articles<', $html);
    }

    /** A dashboard column holds three; the rest are a link to the full search. */
    public function testTheWidgetShowsAFewFoldersAndLinksToTheRest(): void
    {
        $html = html_entity_decode($this->call($this->repo(), 'ajax_widget_search', [], ['value' => 'o']));

        self::assertSame(3, substr_count(self::widgetFolders($html), '<li'));
        self::assertStringContainsString('href="/k?q=o"', $html);
        self::assertStringContainsString('1 more folder', $html);
    }

    public function testTheWidgetsInitialViewHasNoFolders(): void
    {
        $this->db = new FakeDB();
        $html = $this->call($this->repo(), 'ajax_widget_search', [], ['value' => '']);

        self::assertSame('', self::widgetFolders($html));
    }

    public function testFoldersButNoArticlesInTheWidgetSaysSoPlainly(): void
    {
        $repo = $this->repo();
        $this->db->answerByQuery(['GROUP BY k.mdsg_krepo_id' => []]);

        $html = $this->call($repo, 'ajax_widget_search', [], ['value' => 'adobe']);

        self::assertNotSame('', self::widgetFolders($html));
        self::assertStringContainsString('No articles matched', $html);
        self::assertStringNotContainsString('Nothing matched that', $html);
    }
}
