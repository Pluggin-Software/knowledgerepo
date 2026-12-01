<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use Tests\Support\Paths;
use estuaries\Core;
use estuaries\Points;
use estuaries\Tags;
use estuaries_modules\KnowledgeRepo\KnowledgeRepo;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\FakeDB;
use Tests\Support\SwitchesModules;

/**
 * The Share dialog (3.15.0): ajax_share_dialog() and submit_share(), and the
 * guard that keeps save_article() / save_category() off privacy and grants
 * unless the form still carries the old share fields.
 *
 * Who may open or save it is the same rule as before: can_manage() for an
 * article, can_manage_category() for a folder. An edit grant never manages.
 */
final class ShareDialogTest extends TestCase
{
    use SwitchesModules;

    private FakeDB $db;

    /** @var array<int, array> article id => the row get_article() finds, absent = invisible */
    private array $articles = [];

    /** @var array<int, array> folder id => the row get_category() finds */
    private array $folders = [];

    /** @var array<string, list<array>> "article:9" => the share rows get_shares() reads */
    private array $shares = [];

    /** @var array<int, int[]> role id => its active members */
    private array $role_members = [];

    /** @var list<array{string, int, string, int[], int[], string}> what the notifier was asked to send: type, id, title, notified, emailed, note */
    private array $told = [];

    private array $saved_session = [];

    protected function setUp(): void
    {
        $this->saved_session = $_SESSION ?? [];
        $this->switchModules(['KnowledgeRepo' => true]);
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->saved_session;
        $this->forgetModuleSwitches();
        Points::reset();
    }

    private function repo(int $me, array $roles = [3], bool $admin = false): KnowledgeRepo
    {
        $repo = (new ReflectionClass(KnowledgeRepo::class))->newInstanceWithoutConstructor();

        $this->db = new FakeDB();
        $this->db->tablesDefault(true);
        $this->db->tableExists('core_tags', false);

        $ids = static fn(array $v): array => array_map(static fn($id) => ['id' => $id], array_values($v));

        $this->db->answerByQuery([
            'information_schema'                               => ['c' => 1],
            'WHERE k.mdsg_krepo_id = :id AND'                  => fn(array $v) => $this->articles[$v['id']] ?? [],
            'ur.user_email AS email'                           => fn(array $v) => $this->shares[$v['t'] . ':' . $v['id']] ?? [],
            'WHERE c.mdsg_krepo_cats_id = :id AND c.deleted = 0' => fn(array $v) => $this->folders[$v['id']] ?? [],
            'WHERE ur.user_id = :owner'                        => ['user_email' => 'owner@example.org', 'name' => 'Olive Owner'],
            //wanted_shares(): every id posted is a real user / role
            'SELECT user_id AS id FROM user_registry'          => $ids,
            'SELECT user_roles_id AS id FROM user_roles'       => $ids,
            'FROM user_roles_lu lu'                            => function (array $v): array {
                $out = [];
                foreach ($v as $rid) {
                    foreach ($this->role_members[$rid] ?? [] as $uid) {
                        $out[] = ['user_id' => $uid];
                    }
                }

                return $out;
            },
            //share_role_counts(): role id => members who would be told
            'FROM user_roles_lu rl'                            => [['user_roles_id' => 5, 'members' => 41], ['user_roles_id' => 6, 'members' => 2]],
            'r.user_id <> :owner'                              => [['user_id' => 12, 'name' => 'Pat <Smith>'], ['user_id' => 13, 'name' => 'Sam Jones']],
            'FROM user_roles WHERE deleted = 0'                => [['user_roles_id' => 5, 'role_name' => 'Staff'], ['user_roles_id' => 6, 'role_name' => 'Editors']],
            'WHERE title = :t AND deleted = 0'                 => ['mdsg_krepo_cats_id' => 3],
            'COUNT(*) AS c'                                    => ['c' => 0],
        ]);

        $core = $this->createStub(Core::class);
        $core->full_base_web_url = 'https://site.test';
        $core->session = ['user' => ['user_id' => $me, 'user_first' => 'Me', 'user_last' => 'Myself'], 'user_roles' => $roles];
        //stamp_published() (3.18.0) looks up declared actions from here, and
        //stamps through $core->db (Points::stamp() takes the Core, not the module)
        $core->app_root = (string) Paths::web();
        $core->db       = $this->db;

        $repo->core        = $core;
        $repo->db          = $this->db;
        $repo->links       = ['article' => '/k/article', 'index' => '/k', 'categories' => '/k/categories'];
        $repo->module_path = Paths::module('KnowledgeRepo');
        $repo->is_admin    = $admin;
        (new ReflectionProperty(KnowledgeRepo::class, 'url_up_to_module'))->setValue($repo, '/k');
        (new ReflectionProperty(KnowledgeRepo::class, 'me'))->setValue($repo, $me);
        (new ReflectionProperty(KnowledgeRepo::class, 'my_roles'))->setValue($repo, $roles);
        (new ReflectionProperty(KnowledgeRepo::class, 'tags'))->setValue(
            $repo,
            new Tags($this->db, [KnowledgeRepo::TAG_TABLE => ['label' => 'Knowledge Repo articles', 'owner' => 'KnowledgeRepo']])
        );

        $this->told = [];
        (new ReflectionProperty(KnowledgeRepo::class, 'share_notifier'))->setValue(
            $repo,
            function (string $type, int $id, string $title, array $ids, array $emailed, string $note): void {
                $this->told[] = [$type, $id, $title, $ids, $emailed, $note];
            }
        );

        return $repo;
    }

    private static function article(int $id, int $owner, int $private): array
    {
        return ['mdsg_krepo_id' => $id, 'user_id' => $owner, 'is_private' => $private, 'title' => 'Printer notes',
                'content' => '<p>x</p>', 'date_modified' => null, 'user_first' => 'Olive', 'user_last' => 'Owner',
                'categories' => []];
    }

    private static function share(string $type, int $id, int $edit, string $name): array
    {
        return ['grantee_type' => $type, 'grantee_id' => $id, 'can_edit' => $edit, 'name' => $name,
                'email' => $type === 'user' ? $name . '@example.org' : null];
    }

    private function grantsToSharePost(array $grants): array
    {
        return (new ReflectionMethod(KnowledgeRepo::class, 'grants_to_share_post'))->invoke(null, $grants);
    }

    /** @return list<array> the writes the FakeDB saw */
    private function writes(): array
    {
        return array_values(array_filter($this->db->calls, static fn($c) => in_array($c['method'], ['insert', 'update', 'delete'], true)));
    }

    private function writesMatching(string $fragment): array
    {
        return array_values(array_filter($this->writes(), static fn($c) => str_contains($c['query'], $fragment)));
    }

    /* ------------------------------------------------------ grants_to_share_post */

    public function testRowsBecomeTheFourShareLists(): void
    {
        self::assertSame([
            'share_read_users' => [12],
            'share_edit_users' => [13],
            'share_read_roles' => [5],
            'share_edit_roles' => [6],
        ], $this->grantsToSharePost(['user:12' => 'viewer', 'user:13' => 'editor', 'role:5' => 'viewer', 'role:6' => 'editor']));
    }

    public function testMalformedRowsAreDropped(): void
    {
        self::assertSame([], $this->grantsToSharePost([
            'user:0'   => 'viewer',
            'user:-3'  => 'viewer',
            'group:4'  => 'viewer',
            'user:abc' => 'editor',
            'user:12'  => 'owner',
            'role:5'   => '',
            'user:07'  => 'viewer',
            7          => 'viewer',
        ]));
    }

    /* ------------------------------------------------------ ajax_share_dialog */

    public function testSignedOutIsRefused(): void
    {
        $repo = $this->repo(0, []);
        $this->articles[9] = self::article(9, 7, 1);

        $out = $repo->ajax_share_dialog([], ['target' => 'article', 'target_id' => 9]);

        self::assertStringStartsWith('<p class="krepo-share-refused">', $out);
        self::assertSame([], $this->db->calls, 'nothing is read for nobody');
    }

    public function testAnEditGranteeOfSomebodyElsesPrivateArticleIsRefused(): void
    {
        $repo = $this->repo(7);
        //visible to 7 through an edit share, but 8's
        $this->articles[9] = self::article(9, 8, 1);

        $out = $repo->ajax_share_dialog([], ['target' => 'article', 'target_id' => 9]);

        self::assertStringStartsWith('<p class="krepo-share-refused">', $out);
        self::assertSame([], $this->writes());
    }

    public function testAReaderOfAPublicArticleWhoIsNotAnAdminIsRefused(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 8, 0);

        $out = $repo->ajax_share_dialog([], ['target' => 'article', 'target_id' => 9]);

        self::assertStringStartsWith('<p class="krepo-share-refused">', $out);
        self::assertSame([], $this->writes());
    }

    public function testAMissingArticleIsRefusedLikeAnUnmanagedOne(): void
    {
        $out = $this->repo(7)->ajax_share_dialog([], ['target' => 'article', 'target_id' => 404]);

        self::assertSame('<p class="krepo-share-refused">That is not yours to share.</p>', $out);
    }

    public function testTheAuthorSeesEveryGrantAndTheAccessSetting(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7, 1);
        $this->shares['article:9'] = [
            self::share('user', 12, 0, 'Pat'),
            self::share('user', 13, 1, 'Sam'),
            self::share('role', 5, 0, 'Staff'),
        ];

        $out = $repo->ajax_share_dialog([], ['target' => 'article', 'target_id' => 9]);

        self::assertStringContainsString('class="krepo-share"', $out);
        self::assertSame(3, substr_count($out, 'class="krepo-share-row"'));
        self::assertStringContainsString('data-key="user:12"', $out);
        self::assertStringContainsString('data-key="role:5"', $out);
        self::assertMatchesRegularExpression('~name="grant\[user:13\]"[^>]*>\s*<option value="viewer">Viewer</option>\s*<option value="editor" selected>~', $out);
        self::assertMatchesRegularExpression('~name="grant\[user:12\]"[^>]*>\s*<option value="viewer" selected>~', $out);
        self::assertMatchesRegularExpression('~<option value="private" selected>Only people added</option>~', $out);
        self::assertStringContainsString('Olive Owner', $out);

        //the modal form: posts to submit_share with its token, and no `id`,
        //which PostRouter would pass to the method alone
        self::assertStringContainsString("name=\"usemethod\" class=\"\" value=\"submit_share\"", $out);
        self::assertStringContainsString('name="target_id"', $out);
        self::assertStringNotContainsString("name='id'", $out);
        self::assertStringContainsString('es_ajax_submit', $out);
        self::assertStringContainsString('name=\'_token\'', $out);
        self::assertStringContainsString('>Save</button>', $out);
        self::assertStringContainsString('https://site.test/k/article/9', $out);

        //a typed name is text, never markup
        self::assertStringContainsString('Pat &lt;Smith&gt;', $out);
        self::assertStringNotContainsString('Pat <Smith>', $out);
        self::assertSame([], $this->writes());
    }

    public function testAPublicArticleShowsEveryoneAtTheSiteName(): void
    {
        $repo = $this->repo(7, [3], true);
        $this->articles[9] = self::article(9, 8, 0);

        $out = $repo->ajax_share_dialog([], ['target' => 'article', 'target_id' => 9]);

        //no site_name set on the stub core, so the fallback reads
        self::assertMatchesRegularExpression('~<option value="everyone" selected>Everyone at this site</option>~', $out);
    }

    public function testAFolderShowsItsAccessAsTextWithNoSelect(): void
    {
        $repo = $this->repo(7);
        $this->folders[4] = ['mdsg_krepo_cats_id' => 4, 'title' => 'Minutes', 'is_private' => 1, 'user_id' => 7, 'is_system' => 0];
        $this->shares['category:4'] = [self::share('user', 12, 1, 'Pat')];

        $out = $repo->ajax_share_dialog([], ['target' => 'folder', 'target_id' => 4]);

        self::assertStringContainsString('Private folder', $out);
        self::assertStringNotContainsString('name="access"', $out);
        self::assertStringContainsString('data-key="user:12"', $out);
        self::assertStringContainsString('https://site.test/k/?cat=4', $out);
    }

    public function testAShelfFolderSaysSoAndOffersNoGrants(): void
    {
        $repo = $this->repo(7, [3], true);
        $this->folders[4] = ['mdsg_krepo_cats_id' => 4, 'title' => 'Software', 'is_private' => 0, 'user_id' => null, 'is_system' => 0];

        $out = $repo->ajax_share_dialog([], ['target' => 'folder', 'target_id' => 4]);

        self::assertStringContainsString('Community folder', $out);
        self::assertStringNotContainsString('Shelf folder', $out);
        self::assertStringNotContainsString('name="access"', $out);
        self::assertStringNotContainsString('krepo-share-add', $out);
    }

    /**
     * "shelf" is now "Community" in the interface (3.15.0): the folder page's
     * own section for these folders, and the Share dialog opened on one of
     * them, both say "Community folder(s)" and neither says "Shelf" any more.
     */
    public function testTheFolderPageAndShareDialogSayCommunityNotShelf(): void
    {
        $repo = $this->repo(7, [3], true);
        $this->folders[4] = ['mdsg_krepo_cats_id' => 4, 'title' => 'Software', 'is_private' => 0, 'user_id' => null, 'is_system' => 0];

        $dialog = $repo->ajax_share_dialog([], ['target' => 'folder', 'target_id' => 4]);

        self::assertStringContainsString('Community folder', $dialog);
        self::assertStringNotContainsString('Shelf folder', $dialog);

        $twig = new \Twig\Environment(
            new \Twig\Loader\ArrayLoader(['content-categories.twig' => file_get_contents(
                Paths::module('KnowledgeRepo') . '/assets/templates/content-categories.twig'
            )]),
            ['autoescape' => false]
        );
        $page = $twig->render('content-categories.twig', [
            'links'        => ['index' => '/k', 'editcategory' => '/k/editcategory', 'deletecategory' => '/k/deletecategory'],
            'classname'    => KnowledgeRepo::class,
            'is_admin'     => true,
            'sharing'      => false,
            'mine'         => [],
            'given'        => [],
            'categories'   => [['mdsg_krepo_cats_id' => 4, 'title' => 'Software', 'depth' => 0, 'is_system' => 0, 'article_count' => 2]],
            'shelf_places' => [],
            'parent'       => 0,
        ]);

        self::assertStringContainsString('Community folder', $page);
        self::assertStringNotContainsString('Shelf folder', $page);
        self::assertStringNotContainsString('Shelf', $page);
    }

    /**
     * The main list's "new top-level folder" choice (content-index.twig) offers
     * "Community" rather than "the shelf" as the everyone-sees-it option.
     */
    public function testTheMainListNewFolderChoiceSaysCommunity(): void
    {
        $twig = new \Twig\Environment(
            new \Twig\Loader\ArrayLoader(['content-index.twig' => file_get_contents(
                Paths::module('KnowledgeRepo') . '/assets/templates/content-index.twig'
            )]),
            ['autoescape' => false]
        );
        $page = $twig->render('content-index.twig', [
            'links'            => ['index' => '/k'],
            'categories'       => [],
            'folders'          => [],
            'cat_id'           => '',
            'articles'         => '',
            'can_add_private'  => true,
            'can_add_shelf'    => true,
            'tag_list'         => [],
            'classname'        => KnowledgeRepo::class,
        ]);

        self::assertStringContainsString('In Community — everyone sees it', $page);
        self::assertStringNotContainsString('On the shelf', $page);
    }

    public function testSomebodyElsesPrivateFolderIsRefused(): void
    {
        $repo = $this->repo(7);
        $this->folders[4] = ['mdsg_krepo_cats_id' => 4, 'title' => 'Minutes', 'is_private' => 1, 'user_id' => 8, 'is_system' => 0];

        self::assertStringStartsWith('<p class="krepo-share-refused">', $repo->ajax_share_dialog([], ['target' => 'folder', 'target_id' => 4]));
    }

    /* ----------------------------------------------------------- submit_share */

    public function testANonManagerChangesNothing(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 8, 1);

        $out = $repo->submit_share([], ['target' => 'article', 'target_id' => 9, 'access' => 'everyone',
                                        'grant' => ['user:7' => 'editor'], 'notify' => '1']);

        self::assertNotSame('~reload', $out);
        self::assertSame([], $this->writes());
        self::assertSame([], $this->told);
    }

    public function testEveryoneAtMdsgMakesItPublicAndClearsTheGrants(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7, 1);
        $this->shares['article:9'] = [self::share('user', 12, 0, 'Pat')];

        $out = $repo->submit_share([], ['target' => 'article', 'target_id' => 9, 'access' => 'everyone',
                                        'grant' => ['user:12' => 'viewer', 'user:13' => 'viewer'], 'notify' => '1']);

        self::assertSame('~reload', $out);

        $update = $this->writesMatching('UPDATE mdsg_krepo SET is_private');
        self::assertCount(1, $update);
        self::assertSame(0, $update[0]['params']['is_private']);

        $cleared = $this->writesMatching('DELETE FROM mdsg_krepo_shares WHERE target_type = :t AND target_id = :id');
        self::assertCount(1, $cleared);
        self::assertSame(['t' => 'article', 'id' => 9], $cleared[0]['params']);
        self::assertSame([], $this->writesMatching('INSERT INTO mdsg_krepo_shares'));
        self::assertSame([], $this->told, 'nobody is told about an article everyone can read');
    }

    public function testNewGrantsAreSavedAndTheNewPeopleToldOnce(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7, 1);
        $this->shares['article:9'] = [self::share('user', 12, 0, 'Pat')];
        //13 is added directly AND holds role 5; 7 (the sharer) holds role 5 too
        $this->role_members = [5 => [13, 7, 14], 6 => [15]];

        $out = $repo->submit_share([], ['target' => 'article', 'target_id' => 9, 'access' => 'private',
                                        'grant' => ['user:12' => 'viewer', 'user:13' => 'editor', 'role:5' => 'viewer'],
                                        'notify' => '1', 'note' => "  Have a look\n  "]);

        self::assertSame('~reload', $out);
        self::assertSame([], $this->writesMatching('UPDATE mdsg_krepo SET is_private'), 'already private');

        $inserted = array_map(
            static fn($c) => $c['params']['gt'] . ':' . $c['params']['gid'] . '=' . $c['params']['e'],
            $this->writesMatching('INSERT INTO mdsg_krepo_shares')
        );
        self::assertEqualsCanonicalizing(['user:13=1', 'role:5=0'], $inserted);

        self::assertCount(1, $this->told);
        [$type, $id, $title, $ids, $emailed, $note] = $this->told[0];
        self::assertSame(['article', 9, 'Printer notes'], [$type, $id, $title]);
        self::assertEqualsCanonicalizing([13, 14], $ids, 'the new user and the role\'s other member, once each; never 12 (already had it) or the sharer');
        self::assertSame([13], $emailed, 'only the person added by name is emailed; 14 is told through the role, in-site only');
        self::assertSame('Have a look', $note);
    }

    public function testWithoutNotifyNobodyIsTold(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7, 1);
        $this->role_members = [5 => [14]];

        $out = $repo->submit_share([], ['target' => 'article', 'target_id' => 9, 'access' => 'private',
                                        'grant' => ['user:13' => 'viewer', 'role:5' => 'viewer']]);

        self::assertSame('~reload', $out);
        self::assertCount(2, $this->writesMatching('INSERT INTO mdsg_krepo_shares'));
        self::assertSame([], $this->told);
    }

    public function testMakingAPublicArticlePrivateSavesItsGrants(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7, 0);

        $repo->submit_share([], ['target' => 'article', 'target_id' => 9, 'access' => 'private', 'grant' => ['user:13' => 'viewer']]);

        $update = $this->writesMatching('UPDATE mdsg_krepo SET is_private');
        self::assertCount(1, $update);
        self::assertSame(1, $update[0]['params']['is_private']);
        self::assertStringContainsString('date_modified = date_modified', $update[0]['query'], 'who reads it is not an edit');
        self::assertCount(1, $this->writesMatching('INSERT INTO mdsg_krepo_shares'));
    }

    public function testAFolderNeverChangesPrivacy(): void
    {
        $repo = $this->repo(7);
        $this->folders[4] = ['mdsg_krepo_cats_id' => 4, 'title' => 'Minutes', 'is_private' => 1, 'user_id' => 7, 'is_system' => 0];

        $out = $repo->submit_share([], ['target' => 'folder', 'target_id' => 4, 'access' => 'everyone',
                                        'grant' => ['user:12' => 'editor'], 'notify' => '1']);

        self::assertSame('~reload', $out);
        self::assertSame([], $this->writesMatching('is_private'));
        self::assertSame([], $this->writesMatching('UPDATE mdsg_krepo_cats'));

        $inserted = $this->writesMatching('INSERT INTO mdsg_krepo_shares');
        self::assertCount(1, $inserted);
        self::assertSame('category', $inserted[0]['params']['t']);
        self::assertSame([['category', 4, 'Minutes', [12], [], '']], $this->told, 'a folder share is never emailed');
    }

    public function testAShelfFolderTakesNoGrants(): void
    {
        $repo = $this->repo(7, [3], true);
        $this->folders[4] = ['mdsg_krepo_cats_id' => 4, 'title' => 'Software', 'is_private' => 0, 'user_id' => null, 'is_system' => 0];

        $out = $repo->submit_share([], ['target' => 'folder', 'target_id' => 4, 'grant' => ['user:12' => 'viewer'], 'notify' => '1']);

        self::assertSame('~reload', $out);
        self::assertSame([], $this->writes());
        self::assertSame([], $this->told);
    }

    /* ------------------------------------------- saves keep sharing (the guard) */

    public function testAnEditWithoutTheShareFieldsLeavesPrivacyAndGrantsAlone(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7, 1);
        $this->shares['article:9'] = [self::share('user', 12, 0, 'Pat')];

        //is_private=0 and no share lists: an old reading would make it public
        //and delete every grant
        $repo->save_article([], ['mdsg_krepo_id' => 9, 'title' => 'Printer notes', 'content' => '<p>y</p>', 'is_private' => '0']);

        $update = $this->writesMatching('title = :title, content = :content');
        self::assertCount(1, $update);
        self::assertStringNotContainsString('is_private', $update[0]['query']);
        self::assertArrayNotHasKey('is_private', $update[0]['params']);
        self::assertSame([], $this->writesMatching('mdsg_krepo_shares'));
    }

    public function testANewArticleWithoutTheShareFieldsIsPrivate(): void
    {
        $repo = $this->repo(7);

        $repo->save_article([], ['title' => 'New one', 'content' => '<p>y</p>', 'is_private' => '0']);

        $insert = $this->writesMatching('INSERT INTO mdsg_krepo (');
        self::assertCount(1, $insert);
        self::assertSame(1, $insert[0]['params']['is_private']);
        self::assertSame([], $this->writesMatching('mdsg_krepo_shares'));
    }

    /* ------------------------------------------ written for somebody else */

    /** @var list<array{int, int, string, bool}> author, article id, title, handed (3.16.0) */
    private array $authors_told = [];

    /** An admin repo whose author field names a real account, and whose author notice is recorded. */
    private function writer(int $me): KnowledgeRepo
    {
        $repo = $this->repo($me, [3, 2], true);
        $this->db->answerByQuery(['r.user_id = :id AND r.deleted = 0' => ['user_first' => 'Jenna', 'user_last' => 'Clark']]);

        $this->authors_told = [];
        (new ReflectionProperty(KnowledgeRepo::class, 'author_notifier'))->setValue(
            $repo,
            function (int $author, int $id, string $title, bool $handed = false): void {
                $this->authors_told[] = [$author, $id, $title, $handed];
            }
        );

        return $repo;
    }

    public function testWritingForSomebodyElseKeepsTheWriterAsEditorAndTellsTheAuthor(): void
    {
        $repo = $this->writer(7);

        $repo->save_article([], ['title' => 'For Jenna', 'content' => '<p>y</p>', 'user_id' => 18]);

        $insert = $this->writesMatching('INSERT INTO mdsg_krepo (');
        self::assertCount(1, $insert);
        self::assertSame(18, $insert[0]['params']['user_id']);
        self::assertSame(1, $insert[0]['params']['is_private'], 'theirs and private');

        $shares = $this->writesMatching('INSERT INTO mdsg_krepo_shares');
        self::assertCount(1, $shares, 'exactly one grant: the writer\'s');
        self::assertSame(['t' => 'article', 'id' => 101, 'gt' => 'user', 'gid' => 7, 'e' => 1, 'by' => 7], $shares[0]['params']);

        self::assertSame([[18, 101, 'For Jenna', false]], $this->authors_told, 'the new author, once, "wrote … for you"');
        self::assertSame([], $this->told, 'the writer\'s own grant is nobody\'s news');
    }

    public function testAnOldFormWritingForSomebodyElseAddsTheWriterAndDoesNotTellThem(): void
    {
        $repo = $this->writer(7);

        //the writer is the only grant: were they passed on as news, the call
        //would reach CoreNotifications, which has no seam and fails here
        $repo->save_article([], ['title' => 'For Jenna', 'content' => '<p>y</p>', 'user_id' => 18,
                                 'is_private' => '1', 'sharing_field' => '1', 'share_read_users' => [7]]);

        $inserted = array_map(
            static fn($c) => $c['params']['gid'] . '=' . $c['params']['e'],
            $this->writesMatching('INSERT INTO mdsg_krepo_shares')
        );
        self::assertSame(['7=1'], $inserted, 'read and edit both posted: edit wins, once');
        self::assertSame([[18, 101, 'For Jenna', false]], $this->authors_told);
    }

    public function testWritingForYourselfAddsNoShareAndTellsNobody(): void
    {
        $repo = $this->writer(7);

        $repo->save_article([], ['title' => 'Mine', 'content' => '<p>y</p>', 'user_id' => 7]);

        self::assertCount(1, $this->writesMatching('INSERT INTO mdsg_krepo ('));
        self::assertSame([], $this->writesMatching('mdsg_krepo_shares'));
        self::assertSame([], $this->authors_told);
        self::assertSame([], $this->told);
    }

    public function testANonAdminNamingAnotherAuthorStillOwnsItAndNobodyIsTold(): void
    {
        $repo = $this->repo(7);
        $this->authors_told = [];
        (new ReflectionProperty(KnowledgeRepo::class, 'author_notifier'))->setValue(
            $repo,
            function (int $author, int $id, string $title, bool $handed = false): void {
                $this->authors_told[] = [$author, $id, $title, $handed];
            }
        );

        $repo->save_article([], ['title' => 'Mine', 'content' => '<p>y</p>', 'user_id' => 18]);

        $insert = $this->writesMatching('INSERT INTO mdsg_krepo (');
        self::assertSame(7, $insert[0]['params']['user_id']);
        self::assertSame([], $this->writesMatching('mdsg_krepo_shares'));
        self::assertSame([], $this->authors_told);
    }

    public function testHandingAnExistingArticleOverAddsNoGrantAndTellsTheNewOwner(): void
    {
        $repo = $this->writer(7);
        $this->articles[9] = self::article(9, 7, 1);

        $repo->save_article([], ['mdsg_krepo_id' => 9, 'title' => 'Printer notes', 'content' => '<p>x</p>', 'user_id' => 18]);

        self::assertCount(1, $this->writesMatching('user_id = :user_id'), 'handed over, as before');
        self::assertSame([], $this->writesMatching('mdsg_krepo_shares'), 'no grant for the previous owner');
        self::assertSame([[18, 9, 'Printer notes', true]], $this->authors_told, 'the new owner, once, "handed … to you"');
    }

    public function testSavingAnExistingArticleWithNoOwnerChangeTellsNobody(): void
    {
        $repo = $this->writer(7);
        $this->articles[9] = self::article(9, 7, 1);

        //no user_id posted at all: the owner stays Kevin, so nobody is new
        $repo->save_article([], ['mdsg_krepo_id' => 9, 'title' => 'Printer notes', 'content' => '<p>x</p>']);

        self::assertSame([], $this->authors_told);

        //posting the same owner back is the same as not posting one
        $repo->save_article([], ['mdsg_krepo_id' => 9, 'title' => 'Printer notes', 'content' => '<p>x</p>', 'user_id' => 7]);

        self::assertSame([], $this->authors_told);
    }

    public function testTheNewArticleAuthorHintDescribesTheRealRule(): void
    {
        $repo = $this->repo(7, [3], true);
        $hint = new ReflectionMethod(KnowledgeRepo::class, 'author_field_hint');

        $new = $hint->invoke($repo, []);
        self::assertStringNotContainsStringIgnoringCase('below', $new);
        self::assertStringNotContainsStringIgnoringCase('keep it private', $new);
        self::assertStringNotContainsStringIgnoringCase('Keep this private', $new);
        self::assertStringContainsString("you'll keep Editor access", $new);

        $private = $hint->invoke($repo, self::article(9, 7, 1));
        self::assertStringContainsString('personal folder', $private);
        self::assertStringNotContainsString('shelf', $private);
    }

    /* ---------------------------------------------------------- the note cap */

    public function testANoteOverTheCapIsRefusedAndNothingIsSaved(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7, 1);

        $out = $repo->submit_share([], ['target' => 'article', 'target_id' => 9, 'access' => 'everyone',
                                        'grant' => ['user:13' => 'viewer'], 'notify' => '1',
                                        'note' => str_repeat('a', 1001)]);

        self::assertStringContainsString('Keep the note to 1,000 characters.', $out);
        self::assertSame([], $this->writes());
        self::assertSame([], $this->told);
    }

    public function testANoteAtTheCapAfterTrimmingIsSent(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7, 1);

        $out = $repo->submit_share([], ['target' => 'article', 'target_id' => 9, 'access' => 'private',
                                        'grant' => ['user:13' => 'viewer'], 'notify' => '1',
                                        'note' => '  ' . str_repeat('é', 1000) . "\n"]);

        self::assertSame('~reload', $out);
        self::assertCount(1, $this->told);
        self::assertSame(str_repeat('é', 1000), $this->told[0][5]);
    }

    public function testTheNoteBoxCarriesTheCap(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7, 1);

        $html = $repo->ajax_share_dialog([], ['target' => 'article', 'target_id' => 9]);

        self::assertMatchesRegularExpression('/<textarea name="note"[^>]*maxlength="1000"/', $html);
    }

    public function testAFormCarryingTheShareFieldsSavesThemAsBefore(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7, 1);
        $this->shares['article:9'] = [self::share('user', 12, 0, 'Pat'), self::share('user', 13, 0, 'Sam')];

        //nobody new, so nothing reaches CoreNotifications, which has no seam
        $repo->save_article([], ['mdsg_krepo_id' => 9, 'title' => 'Printer notes', 'content' => '<p>y</p>',
                                 'is_private' => '1', 'sharing_field' => '1', 'share_edit_users' => [12]]);

        $update = $this->writesMatching('title = :title, content = :content');
        self::assertStringContainsString('is_private = :is_private', $update[0]['query']);
        self::assertSame(1, $update[0]['params']['is_private']);
        self::assertCount(1, $this->writesMatching('UPDATE mdsg_krepo_shares SET can_edit'), '12 now edits');
        self::assertCount(1, $this->writesMatching('DELETE FROM mdsg_krepo_shares'), '13 is no longer on the lists');
    }

    public function testAFormCarryingTheShareFieldsCanStillMakeItPublic(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7, 1);

        $repo->save_article([], ['mdsg_krepo_id' => 9, 'title' => 'Printer notes', 'content' => '<p>y</p>',
                                 'is_private' => '0', 'sharing_field' => '1']);

        $update = $this->writesMatching('title = :title, content = :content');
        self::assertSame(0, $update[0]['params']['is_private']);
        self::assertCount(1, $this->writesMatching('DELETE FROM mdsg_krepo_shares WHERE target_type = :t AND target_id = :id'));
    }

    public function testAFolderSaveWithoutTheShareFieldsLeavesItsGrantsAlone(): void
    {
        $repo = $this->repo(7);
        $this->folders[4] = ['mdsg_krepo_cats_id' => 4, 'title' => 'Minutes', 'is_private' => 1, 'user_id' => 7, 'is_system' => 0, 'parent_id' => null];
        $this->shares['category:4'] = [self::share('user', 12, 0, 'Pat')];

        $repo->save_category([], ['mdsg_krepo_cats_id' => 4, 'title' => 'Minutes 2026', 'kind' => 'private']);

        self::assertCount(1, $this->writesMatching('UPDATE mdsg_krepo_cats SET title'));
        self::assertSame([], $this->writesMatching('mdsg_krepo_shares'));
    }

    public function testAFolderSaveCarryingTheShareFieldsSavesThem(): void
    {
        $repo = $this->repo(7);
        $this->folders[4] = ['mdsg_krepo_cats_id' => 4, 'title' => 'Minutes', 'is_private' => 1, 'user_id' => 7, 'is_system' => 0, 'parent_id' => null];
        $this->shares['category:4'] = [self::share('user', 12, 0, 'Pat')];

        $repo->save_category([], ['mdsg_krepo_cats_id' => 4, 'title' => 'Minutes', 'kind' => 'private', 'sharing_field' => '1']);

        self::assertCount(1, $this->writesMatching('DELETE FROM mdsg_krepo_shares'));
    }

    /* -------------------------------------------- Task 2: who is told, and how */

    public function testAnAdminSharingSomebodysPublicArticleNeverTellsItsOwner(): void
    {
        //an admin manages a public article; making it private and sharing it
        //with a role its author holds must not tell the author
        $repo = $this->repo(7, [3], true);
        $this->articles[9] = self::article(9, 8, 0);
        $this->role_members = [5 => [8, 14]];

        $out = $repo->submit_share([], ['target' => 'article', 'target_id' => 9, 'access' => 'private',
                                        'grant' => ['role:5' => 'viewer', 'user:15' => 'viewer'], 'notify' => '1']);

        self::assertSame('~reload', $out);
        self::assertCount(1, $this->told);
        self::assertEqualsCanonicalizing([14, 15], $this->told[0][3], 'the owner (8) is never told');
        self::assertSame([15], $this->told[0][4]);
    }

    public function testActiveRoleMembersReadsOnlyActiveUndeletedAccounts(): void
    {
        $repo = $this->repo(7);
        $this->role_members = [5 => [14], 6 => [15]];

        $found = (new ReflectionMethod(KnowledgeRepo::class, 'active_role_members'))->invoke($repo, [5, 6, 5]);

        self::assertSame([14, 15], $found);
        $sql = array_values(array_filter($this->db->calls, static fn($c) => str_contains($c['query'], 'FROM user_roles_lu lu')));
        self::assertCount(1, $sql);
        self::assertStringContainsString('ur.active = 1', $sql[0]['query']);
        self::assertStringContainsString('ur.deleted = 0', $sql[0]['query']);
        self::assertSame(['r0' => 5, 'r1' => 6], $sql[0]['params'], 'each role once, bound by name');
        self::assertSame([], (new ReflectionMethod(KnowledgeRepo::class, 'active_role_members'))->invoke($repo, []));
    }

    public function testTheRoleCountsLeaveOutTheSharerAndTheOwner(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7, 1);

        $out = $repo->ajax_share_dialog([], ['target' => 'article', 'target_id' => 9]);

        self::assertStringContainsString('data-role-counts="{&quot;5&quot;:41,&quot;6&quot;:2}"', $out);
        $sql = array_values(array_filter($this->db->calls, static fn($c) => str_contains($c['query'], 'FROM user_roles_lu rl')));
        self::assertCount(1, $sql);
        self::assertStringContainsString('ur.active = 1 AND ur.deleted = 0', $sql[0]['query']);
        //joined against user_roles with the SAME deleted = 0 filter the role
        //picker (share_role_options()) uses, so a deleted role's count is
        //never serialized to a dialog that offers no way to pick it
        self::assertStringContainsString('JOIN user_roles r ON r.user_roles_id = rl.user_roles_id AND r.deleted = 0', $sql[0]['query']);
        self::assertSame(['me' => 7, 'owner' => 7], $sql[0]['params']);
    }

    public function testNotifyIsHiddenAndUntickedUntilARowIsAdded(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7, 1);

        $out = $repo->ajax_share_dialog([], ['target' => 'article', 'target_id' => 9]);

        self::assertMatchesRegularExpression('~<div class="krepo-share-notify" hidden>~', $out);
        self::assertMatchesRegularExpression('~<input type="checkbox" name="notify" value="1" class="krepo-share-notify-box">~', $out);
    }

    public function testAMissingOrDeletedFolderIsRefusedAndNothingIsWritten(): void
    {
        //get_category() reads deleted = 0, so a deleted folder is not found
        $repo = $this->repo(7, [3], true);

        self::assertSame('<p class="krepo-share-refused">That is not yours to share.</p>',
            $repo->ajax_share_dialog([], ['target' => 'folder', 'target_id' => 404]));
        self::assertSame('<p class="krepo-share-refused">That is not yours to share.</p>',
            $repo->submit_share([], ['target' => 'folder', 'target_id' => 404, 'grant' => ['user:12' => 'editor'], 'notify' => '1']));
        self::assertSame([], $this->writes());
        self::assertSame([], $this->told);
    }

    public function testAnUnknownTargetIsRefusedAndNothingIsRead(): void
    {
        $repo = $this->repo(7, [3], true);
        $this->articles[9] = self::article(9, 7, 1);

        foreach (['page', 'category', 'ARTICLE', ''] as $target) {
            self::assertSame('<p class="krepo-share-refused">That is not yours to share.</p>',
                $repo->submit_share([], ['target' => $target, 'target_id' => 9, 'access' => 'everyone',
                                         'grant' => ['user:12' => 'editor'], 'notify' => '1']), $target);
            self::assertSame('<p class="krepo-share-refused">That is not yours to share.</p>',
                $repo->ajax_share_dialog([], ['target' => $target, 'target_id' => 9]), $target);
        }

        self::assertSame([], $this->writes());
        self::assertSame([], $this->told);
        self::assertSame([], array_values(array_filter($this->db->calls, static fn($c) => str_contains($c['query'], 'mdsg_krepo_id = :id'))),
            'no article was even looked up');
    }

    /* ---------------------------------------------- Task 2: the page buttons */

    /** html_attr escapes the slashes in a link; the browser reads them back */
    private static function articlePage(array $values): string
    {
        return html_entity_decode(\estuaries\Templater::fill_template(
            Paths::module('KnowledgeRepo') . '/assets/templates/content-article.twig',
            null,
            $values + [
                'links'       => ['index' => '/k', 'article' => '/k/article', 'write' => '/k/write', 'docx' => '/d', 'pdf' => '/p', 'delete' => '/x'],
                'article'     => self::article(9, 7, 1) + ['secret' => ['stored' => false], 'tags' => [], 'categories' => []],
                'import'      => ['banner' => false, 'checked' => true, 'from' => ''],
                'classname'   => KnowledgeRepo::class,
                'bookmark'    => '<button id="bm">Bookmark</button>',
                'article_url' => 'https://site.test/k/article/9',
            ]
        ));
    }

    /**
     * Fix round 1 (from Kevin): the actions became two rows — row 1 is
     * Bookmark / Word / PDF / Share-or-Copy-link, row 2 is Edit / View
     * revisions / Remove — each its own div.krepo-actions-row, so a row
     * with nothing for this reader renders no div at all.
     */
    public function testTheArticleButtonsAreAboveTheBodyWithShareAfterEdit(): void
    {
        $html = self::articlePage(['can_edit' => true, 'can_remove' => true, 'can_share' => true, 'history' => true]);

        $actions = strpos($html, 'class="krepo-article-actions"');
        $body    = strpos($html, 'class="krepo-content"');
        self::assertNotFalse($actions);
        self::assertLessThan($body, $actions, 'the buttons come before the body');
        self::assertSame(1, substr_count($html, 'class="krepo-article-actions"'), 'one wrapper, not a copy at the foot');
        self::assertSame(1, substr_count($html, '/k/write/9"'), 'Edit appears once');

        $wrapper = substr($html, $actions, $body - $actions);
        self::assertSame(2, substr_count($wrapper, 'class="krepo-actions-row"'), 'both rows have something to show');

        $secondRow = strpos($wrapper, 'class="krepo-actions-row"', strpos($wrapper, 'class="krepo-actions-row"') + 1);
        $row1 = substr($wrapper, 0, $secondRow);
        $row2 = substr($wrapper, $secondRow);

        //row 1: bookmark, downloads, Share — in that order
        foreach (['id="bm"', '/d/9', '/p/9', '> Share'] as $needle) {
            self::assertStringContainsString($needle, $row1);
        }
        self::assertLessThan(strpos($row1, '/p/9'), strpos($row1, '/d/9'), 'Word before PDF');
        self::assertLessThan(strpos($row1, '> Share'), strpos($row1, '/p/9'), 'Share last in row 1');
        //the manager's copy link lives inside the Share dialog; no second button
        self::assertStringNotContainsString('krepo-copy-link', $row1);

        //row 2: Edit, View revisions, Remove — in that order
        foreach (['> Edit', 'View revisions', '/x/9'] as $needle) {
            self::assertStringContainsString($needle, $row2);
        }
        self::assertLessThan(strpos($row2, 'View revisions'), strpos($row2, '> Edit'), 'Edit before View revisions');
        self::assertLessThan(strpos($row2, '/x/9'), strpos($row2, 'View revisions'), 'View revisions before Remove');

        //the trigger posts target + target_id, never id
        self::assertStringContainsString('data-usemethod="ajax_share_dialog"', $row1);
        self::assertStringContainsString('data-target="article" data-target_id="9"', $row1);
        self::assertDoesNotMatchRegularExpression('~data-id=|name="id"~', $wrapper);

        //the old notify-share form is gone
        self::assertStringNotContainsString('share_article', $html);
        self::assertStringNotContainsString('krepo-share-toggle', $html);
    }

    public function testNoShareForAReaderOrAnEditorOrBesideARevision(): void
    {
        $reader = self::articlePage(['can_edit' => false, 'can_remove' => false, 'can_share' => false]);
        self::assertStringNotContainsString('ajax_share_dialog', $reader);
        self::assertStringNotContainsString('/k/write/9', $reader);
        //can read, cannot share: a plain Copy link instead (3.15.0)
        self::assertStringContainsString('krepo-copy-link', $reader);
        self::assertStringContainsString('data-url="https://site.test/k/article/9"', $reader);
        //nothing for row 2 to show (no Edit, no history, no Remove): row 1 only
        $readerWrapper = substr($reader, strpos($reader, 'class="krepo-article-actions"'), strpos($reader, 'class="krepo-content"') - strpos($reader, 'class="krepo-article-actions"'));
        self::assertSame(1, substr_count($readerWrapper, 'class="krepo-actions-row"'), 'a plain reader gets row 1 only, no empty second row');

        $editor = self::articlePage(['can_edit' => true, 'can_remove' => false, 'can_share' => false, 'history' => true]);
        self::assertStringNotContainsString('ajax_share_dialog', $editor);
        self::assertStringContainsString('/k/write/9', $editor);
        self::assertStringNotContainsString('/x/9', $editor);
        //can edit, still cannot share: Copy link in row 1, Edit + View
        //revisions in row 2, but no Remove (not can_remove)
        self::assertStringContainsString('krepo-copy-link', $editor);
        $editorWrapper = substr($editor, strpos($editor, 'class="krepo-article-actions"'), strpos($editor, 'class="krepo-content"') - strpos($editor, 'class="krepo-article-actions"'));
        self::assertSame(2, substr_count($editorWrapper, 'class="krepo-actions-row"'), 'row 1 (Copy link) and row 2 (Edit, View revisions)');
        self::assertStringContainsString('View revisions', $editorWrapper);

        $old = self::articlePage(['can_edit' => true, 'can_remove' => true, 'can_share' => true, 'history' => true,
                                  'revision' => ['revision_no' => 2, 'is_baseline' => 1], 'current_revision' => 3]);
        self::assertStringContainsString('View revisions', $old);
        $row = substr($old, strpos($old, 'class="krepo-article-actions"'), strpos($old, 'class="krepo-content"') - strpos($old, 'class="krepo-article-actions"'));
        self::assertStringNotContainsString('krepo-share-open', $row, 'not beside an old version (Change sharing above still is: sharing is not versioned)');
        self::assertStringNotContainsString('krepo-copy-link', $row, 'not a revision view either');
        self::assertStringNotContainsString('/d/9', $old);
        //row 1 is bookmark alone; row 2 is View revisions alone — Edit and
        //Remove are both for the current version only
        self::assertSame(2, substr_count($row, 'class="krepo-actions-row"'));
        self::assertStringNotContainsString('/k/write/9', $row, 'Edit is for the current version only');
        self::assertStringNotContainsString('/x/9', $row, 'Remove is for the current version only');
    }

    /**
     * Tightened from a source grep (Task 2's review): drive the real rule
     * can_manage() decides, then confirm the page's can_share follows it end
     * to end through rout_article() itself.
     *
     * Fix round 1: the edit-share and read-share cases now seed a REAL row
     * in mdsg_krepo_shares (via get_shares()'s fake) and prove it is really
     * there — and, for the edit share, that can_edit() actually honors it —
     * before showing can_manage() is false regardless. A different user_id
     * alone would prove nothing about shares.
     */
    public function testCanManageIsOwnerOrAdminOnPublicNeverAnEditOrReadShare(): void
    {
        $owner  = $this->repo(7);
        $manage = fn(array $article) => (new ReflectionMethod(KnowledgeRepo::class, 'can_manage'))->invoke($owner, $article);
        $edit   = fn(array $article) => (new ReflectionMethod(KnowledgeRepo::class, 'can_edit'))->invoke($owner, $article);
        $shares = fn() => (new ReflectionMethod(KnowledgeRepo::class, 'get_shares'))->invoke($owner, 'article', 9);

        self::assertTrue($manage(self::article(9, 7, 1)), 'the author of their own private article');
        self::assertTrue($manage(self::article(9, 7, 0)), 'the author of their own public article');

        //a REAL edit share on someone else's private article: can_edit()
        //honors it, but can_manage() still does not
        $this->shares['article:9'] = [self::share('user', 7, 1, 'Me')];
        $this->db->answerByQuery(['AS granted' => ['granted' => 1]]);
        self::assertSame([self::share('user', 7, 1, 'Me')], $shares(), 'the edit share really is in mdsg_krepo_shares');
        self::assertTrue($edit(self::article(9, 8, 1)), 'the edit share really lets them edit');
        self::assertFalse($manage(self::article(9, 8, 1)), 'but an edit share never manages');

        //a REAL read share: can_edit() does not honor it either way, and
        //can_manage() still does not
        $this->shares['article:9'] = [self::share('user', 7, 0, 'Me')];
        $this->db->answerByQuery(['AS granted' => []]);
        self::assertSame([self::share('user', 7, 0, 'Me')], $shares(), 'the read share really is in mdsg_krepo_shares');
        self::assertFalse($edit(self::article(9, 8, 1)), 'a read share does not let them edit');
        self::assertFalse($manage(self::article(9, 8, 1)), 'and a read share never manages either');

        self::assertFalse($manage(self::article(9, 8, 0)), 'a reader of someone else\'s public article, not an admin');

        $admin = $this->repo(7, [3], true);
        $adminManage = fn(array $article) => (new ReflectionMethod(KnowledgeRepo::class, 'can_manage'))->invoke($admin, $article);
        self::assertTrue($adminManage(self::article(9, 8, 0)), 'an admin manages any PUBLIC article');
        self::assertFalse($adminManage(self::article(9, 8, 1)), 'but not someone else\'s PRIVATE article');
    }

    /**
     * The author's "who can read this" line counts outside guests (3.16.0,
     * Task 3): "Only you can read this." was wrong once guests had it.
     * Only the number, never the addresses.
     */
    public function testTheAccessLineCountsOutsideGuests(): void
    {
        //$guests live guest shares on article 9, each made by $by; the outside
        //door honors one only while its creator may still manage the article
        $page = function (int $guests, array $shares = [], int $by = 7): string {
            $author = $this->repo(7);
            $author->get = [];
            $author->url_array = [1 => 9];
            $this->articles[9] = self::article(9, 7, 1);
            $this->shares['article:9'] = $shares;
            $rows = [];
            for ($i = 1; $i <= $guests; $i++) {
                $rows[] = ['email' => "g{$i}@partner.org", 'target_type' => 'article', 'target_id' => 9, 'created_by' => $by];
            }
            //one address on two shares is one guest
            if ($guests > 0) {
                $rows[] = ['email' => 'G1@partner.org', 'target_type' => 'article', 'target_id' => 9, 'created_by' => $by];
            }
            $this->db->answerByQuery([
                'SELECT e.email, e.target_type, e.target_id, e.created_by' => $rows,
                'FROM user_registry WHERE user_id = :id AND active = 1'    => fn(array $v) => ['user_id' => $v['id']],
                'SELECT user_id, is_private, deleted FROM mdsg_krepo WHERE' => fn(array $v) => isset($this->articles[$v['id']])
                    ? $this->articles[$v['id']] + ['deleted' => 0] : [],
            ]);

            return preg_replace('/\s+/', ' ', $author->rout_article());
        };

        self::assertStringContainsString('Only you can read this.', $page(0));
        self::assertStringContainsString('Only you and 1 outside guest can read this.', $page(1));
        self::assertStringContainsString('Only you and 2 outside guests can read this.', $page(2));
        self::assertStringNotContainsString('Only you can read this.', $page(2));

        $shared = $page(2, [self::share('user', 11, 0, 'Ed')]);
        self::assertStringContainsString('Shared with', $shared);
        self::assertStringContainsString('2 outside guests', $shared);

        //the count is of live guest shares on the article or a private folder it is in
        $count = array_values(array_filter($this->db->callsTo('select'), fn($c) => str_contains($c['query'], 'SELECT e.email, e.target_type')));
        self::assertNotEmpty($count);
        self::assertStringContainsString('e.revoked_at IS NULL AND e.expires_at > :now', $count[0]['query']);
        self::assertStringContainsString('c.is_private = 1', $count[0]['query']);
        self::assertSame(9, $count[0]['params']['article']);
    }

    /**
     * Final fix wave: a guest share left behind by a handover (its creator,
     * 8, no longer manages article 9) opens nothing on the outside door, so
     * the page does not count it.
     */
    public function testAGuestShareWhoseCreatorLostTheArticleIsNotCounted(): void
    {
        $author = $this->repo(7);
        $author->get = [];
        $author->url_array = [1 => 9];
        $this->articles[9] = self::article(9, 7, 1);
        $this->db->answerByQuery([
            'SELECT e.email, e.target_type, e.target_id, e.created_by' => [
                ['email' => 'old@partner.org', 'target_type' => 'article', 'target_id' => 9, 'created_by' => 8],
                ['email' => 'new@partner.org', 'target_type' => 'article', 'target_id' => 9, 'created_by' => 7],
            ],
            'FROM user_registry WHERE user_id = :id AND active = 1'    => fn(array $v) => ['user_id' => $v['id']],
            'SELECT user_id, is_private, deleted FROM mdsg_krepo WHERE' => fn(array $v) => $this->articles[$v['id']] + ['deleted' => 0],
        ]);

        $out = preg_replace('/\s+/', ' ', $author->rout_article());

        self::assertStringContainsString('Only you and 1 outside guest can read this.', $out);
    }

    /**
     * Fix round 1: added the editor-grantee and admin-on-a-public-article
     * cases, so all four of can_manage()'s outcomes are proven end to end
     * through rout_article() itself, not just two of them. The editor case
     * seeds a real share (as above) so it is a genuine grantee, not merely
     * a different owner.
     */
    public function testCanShareOnThePageFollowsCanManageEndToEnd(): void
    {
        //the author of their own private article: can_share end to end
        $author = $this->repo(7);
        $author->get = [];
        $author->url_array = [1 => 9];
        $this->articles[9] = self::article(9, 7, 1);

        self::assertStringContainsString('krepo-share-open', $author->rout_article());

        //a reader of someone else's public article, not an admin: no Share,
        //a Copy link instead
        $reader = $this->repo(10);
        $reader->get = [];
        $reader->url_array = [1 => 9];
        $this->articles[9] = self::article(9, 7, 0);

        $out = $reader->rout_article();
        self::assertStringNotContainsString('krepo-share-open', $out);
        self::assertStringContainsString('krepo-copy-link', $out);

        //a REAL edit share on someone else's PRIVATE article never manages:
        //no Share, a Copy link instead
        $editor = $this->repo(11);
        $editor->get = [];
        $editor->url_array = [1 => 9];
        $this->articles[9] = self::article(9, 7, 1);
        $this->shares['article:9'] = [self::share('user', 11, 1, 'Ed')];
        $this->db->answerByQuery(['AS granted' => ['granted' => 1]]);

        self::assertSame([self::share('user', 11, 1, 'Ed')],
            (new ReflectionMethod(KnowledgeRepo::class, 'get_shares'))->invoke($editor, 'article', 9),
            'the edit share really is there');
        $editorOut = $editor->rout_article();
        self::assertStringNotContainsString('krepo-share-open', $editorOut);
        self::assertStringContainsString('krepo-copy-link', $editorOut);

        //an admin manages any PUBLIC article: Share, no Copy link
        $admin = $this->repo(7, [3], true);
        $admin->get = [];
        $admin->url_array = [1 => 9];
        $this->articles[9] = self::article(9, 8, 0);

        $adminOut = $admin->rout_article();
        self::assertStringContainsString('krepo-share-open', $adminOut);
        self::assertStringNotContainsString('krepo-copy-link', $adminOut);
    }

    /**
     * The FOLDER rule (Task 2's review): has_sharing() && is_private &&
     * can_manage_category(), at KnowledgeRepo.php's article_rows() (~1502).
     *
     * Fix round 1: this used to re-derive the formula itself by calling
     * can_manage_category()/has_sharing() and composing the expression in
     * the test — which proves the test's own copy of the rule, not that
     * article_rows() still applies it. Now it drives shelf() (the real
     * public→private call chain rout_index() uses) and reads the rendered
     * Share button out of content-folder.twig, the same as a browser would.
     * The editor case seeds a real category share.
     *
     * Checked by hand: temporarily dropping the `(int) ($folder['is_private']
     * ?? 0) === 1 &&` clause from that line makes the shelf-folder assertions
     * below fail (an admin gets Share on folder 1), then restored.
     */
    public function testFolderCanShareDrivesTheRealArticleRowsRule(): void
    {
        $folders = [
            ['mdsg_krepo_cats_id' => 1,  'parent_id' => null, 'title' => 'Shelf',  'is_system' => 0, 'sort_order' => 0, 'is_private' => 0, 'user_id' => null, 'article_count' => 0],
            ['mdsg_krepo_cats_id' => 20, 'parent_id' => null, 'title' => 'Mine',   'is_system' => 0, 'sort_order' => 0, 'is_private' => 1, 'user_id' => 7,    'article_count' => 0],
            ['mdsg_krepo_cats_id' => 21, 'parent_id' => null, 'title' => 'Theirs', 'is_system' => 0, 'sort_order' => 0, 'is_private' => 1, 'user_id' => 8,    'article_count' => 0],
        ];
        $shelf = fn(KnowledgeRepo $repo, int $cat): string =>
            (new ReflectionMethod(KnowledgeRepo::class, 'shelf'))->invoke($repo, [], (string) $cat);

        //the owner of a private folder: Share is offered
        $owner = $this->repo(7);
        $owner->get = [];
        $this->db->answerByQuery(['c.title, c.is_system, c.sort_order' => $folders]);
        self::assertStringContainsString(
            'data-target="folder" data-target_id="20"',
            $shelf($owner, 20),
            'the owner of a private folder gets Share'
        );

        //shared with as editor: a REAL share (proven via get_shares()), but
        //an edit share never manages, so no Share
        $editor = $this->repo(7);
        $editor->get = [];
        $this->shares['category:21'] = [self::share('user', 7, 1, 'Me')];
        $this->db->answerByQuery(['c.title, c.is_system, c.sort_order' => $folders]);
        $sharedHtml = $shelf($editor, 21);
        self::assertSame(
            [self::share('user', 7, 1, 'Me')],
            (new ReflectionMethod(KnowledgeRepo::class, 'get_shares'))->invoke($editor, 'category', 21),
            'the edit share really is there'
        );
        self::assertStringNotContainsString('ajax_share_dialog', $sharedHtml, 'an edit share never manages, so no Share button');

        //a shelf folder: never shareable, for a plain user OR an admin —
        //is_private gates it even when can_manage_category() alone would pass
        $plain = $this->repo(7);
        $plain->get = [];
        $this->db->answerByQuery(['c.title, c.is_system, c.sort_order' => $folders]);
        self::assertStringNotContainsString('ajax_share_dialog', $shelf($plain, 1));

        $admin = $this->repo(7, [3], true);
        $admin->get = [];
        $this->db->answerByQuery(['c.title, c.is_system, c.sort_order' => $folders]);
        self::assertStringNotContainsString('ajax_share_dialog', $shelf($admin, 1), 'is_private gates it even for an admin');
    }

    public function testAPrivateFolderOffersShareAndAShelfFolderDoesNot(): void
    {
        $render = static fn(bool $can_share): string => \estuaries\Templater::fill_template(
            Paths::module('KnowledgeRepo') . '/assets/templates/content-folder.twig',
            null,
            [
                'links' => ['index' => '/k', 'article' => '/k/article'], 'path' => [], 'list' => ['count' => '', 'pager' => '', 'th' => []],
                'folder' => ['title' => 'Minutes'], 'cat_id' => 4, 'views' => [], 'view' => 'list', 'rows' => [],
                'subfolders' => [], 'classname' => KnowledgeRepo::class, 'can_share' => $can_share, 'folder_hits' => '',
            ]
        );

        self::assertStringContainsString('data-target="folder" data-target_id="4"', $render(true));
        self::assertStringNotContainsString('ajax_share_dialog', $render(false));
    }

    /* ------------------------------------------- Task 3: the old form fields gone */

    public function testTheArticleFormCarriesNoPrivacyOrShareFields(): void
    {
        $repo = $this->repo(7);
        $call = fn(array $article) => (new ReflectionMethod(KnowledgeRepo::class, 'article_form'))->invoke($repo, $article);

        $new = $call([]);
        self::assertStringNotContainsString('is_private', $new);
        self::assertStringNotContainsString('share_read_users', $new);
        self::assertStringNotContainsString('krepo-sharing', $new);
        //nothing to point at yet on a brand new article
        self::assertStringNotContainsString('Share button', $new);

        $existing = $call(['mdsg_krepo_id' => 9, 'title' => 'Printer notes', 'content' => '<p>x</p>', 'user_id' => 7]);
        self::assertStringNotContainsString('is_private', $existing);
        self::assertStringNotContainsString('share_read_users', $existing);
        self::assertStringNotContainsString('krepo-sharing', $existing);
        self::assertStringContainsString('Share button on the article', $existing);
    }

    public function testTheCategoryEditFormCarriesNoShareFields(): void
    {
        $repo = $this->repo(7);
        $repo->get = [];
        $repo->url_array = [1 => 4];
        $this->folders[4] = ['mdsg_krepo_cats_id' => 4, 'title' => 'Minutes', 'is_private' => 1, 'user_id' => 7, 'is_system' => 0, 'parent_id' => null];

        $html = $repo->rout_editcategory();

        self::assertStringNotContainsString('share_read_users', $html);
        self::assertStringNotContainsString('krepo-sharing', $html);
        self::assertStringContainsString('Share button on the folder', $html);

        //a brand new folder has nothing to point at yet
        $repo2 = $this->repo(7);
        $repo2->get = [];
        $repo2->url_array = [1 => 0];
        $new = $repo2->rout_editcategory();
        self::assertStringNotContainsString('share_read_users', $new);
        self::assertStringNotContainsString('Share button', $new);
    }
}
