<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use Tests\Support\Paths;
use estuaries\Core;
use estuaries\Secrets;
use estuaries\Tags;
use estuaries_modules\KnowledgeRepo\ExternalShares;
use estuaries_modules\KnowledgeRepo\KnowledgeRepo;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Tests\Support\FakeDB;
use Tests\Support\MemoryFlood;

/**
 * Open links (3.17.0): "Anyone with the link" in the Share dialog, and the
 * Copy public link every reader of the article gets while one is live.
 *
 * Only a Knowledge Repo admin (or site admin) who manages the target may
 * change a link, and submit_share() checks that itself. The token is stored
 * hashed and sealed with this server's key (a scratch config root here,
 * removed in tearDown), never bound in the clear.
 *
 * No assertion here prints a token on failure: each is a boolean asked of it.
 */
final class OpenLinksTest extends TestCase
{
    private FakeDB $db;

    /** @var array<int, array> article id => the row get_article() finds */
    private array $articles = [];

    /** @var array<int, array> folder id => the row get_category() finds */
    private array $folders = [];

    /** @var array<int, list<array>> article id => the folders get_article() lists for it */
    private array $filed = [];

    /** @var array<string, array> "article:9" => the live link row live_link_for() reads */
    private array $links = [];

    /** @var int[] accounts that hold an admin role */
    private array $admins = [7];

    private string $config_root;

    private array $saved_session = [];

    protected function setUp(): void
    {
        $this->saved_session = $_SESSION ?? [];
        $this->config_root   = sys_get_temp_dir() . '/krepo_links_' . bin2hex(random_bytes(4));
        mkdir($this->config_root . '/config', 0700, true);
        Secrets::reset();
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->saved_session;
        @unlink($this->config_root . '/config/' . Secrets::KEY_FILE);
        @rmdir($this->config_root . '/config');
        @rmdir($this->config_root);
        Secrets::reset();
    }

    private function repo(int $me, bool $admin = false): KnowledgeRepo
    {
        $repo = (new ReflectionClass(KnowledgeRepo::class))->newInstanceWithoutConstructor();

        $this->db = new FakeDB();
        $this->db->tablesDefault(true);
        $this->db->tableExists('core_tags', false);

        $this->db->answerByQuery([
            'information_schema'                                 => ['c' => 1],
            'WHERE k.mdsg_krepo_id = :id AND'                    => fn(array $v) => $this->articles[$v['id']] ?? [],
            'WHERE lu.mdsg_krepo_id = :id AND c.deleted = 0 AND' => fn(array $v) => $this->filed[$v['id']] ?? [],
            'ur.user_email AS email'                             => [],
            'WHERE c.mdsg_krepo_cats_id = :id AND c.deleted = 0' => fn(array $v) => $this->folders[$v['id']] ?? [],
            'WHERE ur.user_id = :owner'                          => ['user_email' => 'owner@example.org', 'name' => 'Olive Owner'],
            'FROM user_roles_lu rl'                              => [],
            'r.user_id <> :owner'                                => [],
            'FROM user_roles WHERE deleted = 0'                  => [],
            "AND (roles IS NULL OR TRIM(roles) = '')"            => [['page_url' => '/shared']],
            'ORDER BY email, mdsg_krepo_external_id'             => [],
            'SELECT password_hash FROM mdsg_krepo_external'      => fn(array $v) => $this->links[$v['type'] . ':' . $v['target']] ?? [],
            "e.kind = 'link' AND e.target_type = :type"          => fn(array $v) => isset($this->links[$v['type'] . ':' . $v['target']]) ? [$this->links[$v['type'] . ':' . $v['target']]] : [],
            //holds_admin_role()
            'FROM user_roles_lu WHERE user_id = :id AND user_roles_id IN' => fn(array $v) => ['c' => in_array($v['id'], $this->admins, true) ? 1 : 0],
            'COUNT(*) AS c'                                      => ['c' => 0],
            'FROM user_registry WHERE user_id = :id AND active = 1' => fn(array $v) => ['user_id' => $v['id']],
            'SELECT user_id, is_private, deleted FROM mdsg_krepo WHERE' => fn(array $v) => isset($this->articles[$v['id']]) ? $this->articles[$v['id']] + ['deleted' => 0] : [],
            'SELECT user_id, is_private, deleted FROM mdsg_krepo_cats WHERE' => fn(array $v) => isset($this->folders[$v['id']]) ? $this->folders[$v['id']] + ['deleted' => 0] : [],
        ]);

        $core = $this->createStub(Core::class);
        $core->full_base_web_url = 'https://site.test';
        $core->config_root = $this->config_root;
        $core->site    = ['core_sites_id' => 3, 'site_name' => 'Example Intranet'];
        $core->session = ['user' => ['user_id' => $me, 'user_first' => 'Me', 'user_last' => 'Myself', 'user_email' => 'me@example.org'], 'user_roles' => [3]];

        $repo->core        = $core;
        $repo->db          = $this->db;
        $repo->links       = ['article' => '/k/article', 'index' => '/k', 'categories' => '/k/categories', 'docx' => '/k/docx', 'pdf' => '/k/pdf'];
        $repo->module_path = Paths::module('KnowledgeRepo');
        $repo->is_admin    = $admin;
        $repo->get         = [];
        (new ReflectionProperty(KnowledgeRepo::class, 'url_up_to_module'))->setValue($repo, '/k');
        (new ReflectionProperty(KnowledgeRepo::class, 'me'))->setValue($repo, $me);
        (new ReflectionProperty(KnowledgeRepo::class, 'my_roles'))->setValue($repo, [3]);
        (new ReflectionProperty(KnowledgeRepo::class, 'tags'))->setValue(
            $repo,
            new Tags($this->db, [KnowledgeRepo::TAG_TABLE => ['label' => 'Knowledge Repo articles', 'owner' => 'KnowledgeRepo']])
        );
        (new ReflectionProperty(KnowledgeRepo::class, 'share_notifier'))->setValue($repo, function (): void {});
        (new ReflectionProperty(KnowledgeRepo::class, 'external_shares'))->setValue($repo, new ExternalShares($this->db));
        (new ReflectionProperty(KnowledgeRepo::class, 'guest_flood'))->setValue($repo, new MemoryFlood());
        (new ReflectionProperty(KnowledgeRepo::class, 'guest_inviter'))->setValue($repo, fn(): bool => true);

        return $repo;
    }

    private static function article(int $id, int $owner, int $private = 1): array
    {
        return ['mdsg_krepo_id' => $id, 'user_id' => $owner, 'is_private' => $private, 'title' => 'Printer notes',
                'content' => '<p>x</p>', 'date_modified' => null, 'user_first' => 'Olive', 'user_last' => 'Owner',
                'categories' => []];
    }

    /** A live link row, its token sealed with this test's key. */
    private function liveLink(string $type, int $id, string $token, int $by = 7, array $over = []): void
    {
        $this->links[$type . ':' . $id] = $over + [
            'mdsg_krepo_external_id' => 44,
            'kind'                   => 'link',
            'target_type'            => $type,
            'target_id'              => $id,
            'email'                  => null,
            'token_hash'             => hash('sha256', $token),
            'token_sealed'           => Secrets::encrypt_with($token, (string) Secrets::key($this->config_root)),
            'password_hash'          => null,
            'created_by'             => $by,
            'expires_at'             => date('Y-m-d H:i:s', time() + 86400 * 10),
            'revoked_at'             => null,
            'last_used_at'           => null,
            'views'                  => 3,
        ];
    }

    /** @return list<array> writes to the outside-share table */
    private function linkWrites(): array
    {
        return array_values(array_filter(
            $this->db->calls,
            static fn($c) => in_array($c['method'], ['insert', 'update', 'delete'], true) && str_contains($c['query'], 'mdsg_krepo_external')
        ));
    }

    /** @return list<array> every write */
    private function writes(): array
    {
        return array_values(array_filter($this->db->calls, static fn($c) => in_array($c['method'], ['insert', 'update', 'delete'], true)));
    }

    private function post(array $extra, string $target = 'article', int $id = 9): array
    {
        return ['target' => $target, 'target_id' => $id, 'access' => 'private'] + $extra;
    }

    /** Every bound value of every call, flattened. */
    private function everyParam(): array
    {
        $out = [];
        array_walk_recursive($this->db->calls, function ($v) use (&$out) {
            $out[] = $v;
        });

        return $out;
    }

    /** The article page, its attribute escapes (|e('html_attr')) undone so it can be searched. */
    private function page(KnowledgeRepo $repo): string
    {
        return html_entity_decode($repo->rout_article(), ENT_QUOTES | ENT_HTML5);
    }

    /** The token in a copy button's data-url, or ''. */
    private static function tokenIn(string $html): string
    {
        return preg_match('~data-url="https://site\.test/shared/link#k=([A-Za-z0-9_-]{43})"~', $html, $m) ? $m[1] : '';
    }

    /* ------------------------------------------------------ who may */

    public function testANonAdminManagerPostingALinkChangesNothing(): void
    {
        //7 owns the private article, but is no admin here
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);

        foreach ([
            ['link_field' => '1', 'link_on' => '1', 'link_days' => '30'],
            ['link_on' => '1'],
            ['link_new' => '1'],
            ['link_password' => 'harbor-lights'],
            ['link_field' => '1'],
        ] as $fields) {
            $this->db->reset();
            $out = $repo->submit_share([], $this->post($fields));

            self::assertStringContainsString(KnowledgeRepo::LINK_ADMINS_ONLY, $out);
            self::assertSame([], $this->writes(), 'nothing at all is saved: ' . implode(',', array_keys($fields)));
        }
    }

    public function testANonManagingAdminIsRefusedToo(): void
    {
        //an admin does not manage someone else's PRIVATE article
        $repo = $this->repo(7, true);
        $this->articles[9] = self::article(9, 8);

        $out = $repo->submit_share([], $this->post(['link_field' => '1', 'link_on' => '1']));

        self::assertSame('<p class="krepo-share-refused">That is not yours to share.</p>', $out);
        self::assertSame([], $this->writes());
    }

    public function testANonAdminManagerSeesTheStateButNoSwitch(): void
    {
        //7 wrote this PUBLIC article and is no admin; admin 28 turned a link on
        $repo  = $this->repo(7);
        $token = ExternalShares::new_token();
        $this->articles[9] = self::article(9, 7, 0);
        $this->admins = [28];
        $this->liveLink('article', 9, $token, 28);

        $out = preg_replace('/\s+/', ' ', $repo->ajax_share_dialog([], ['target' => 'article', 'target_id' => 9]));

        self::assertStringNotContainsString('name="link_on"', $out);
        self::assertStringNotContainsString('name="link_field"', $out);
        self::assertStringNotContainsString('Make a new link', $out);
        self::assertStringContainsString('An admin has turned on a public link — expires', $out);
        self::assertTrue(self::tokenIn($out) === $token, 'they may still copy it');

        //and with none, the plain state
        $this->links = [];
        $out = $repo->ajax_share_dialog([], ['target' => 'article', 'target_id' => 9]);
        self::assertStringContainsString('Only people with access can open it.', $out);
        self::assertStringNotContainsString('name="link_on"', $out);
    }

    /* ------------------------------------------------------ making one */

    public function testAnAdminTurnsALinkOnStoringOnlyTheHashAndTheSealedToken(): void
    {
        $repo = $this->repo(7, true);
        $this->articles[9] = self::article(9, 7);

        $out = $repo->submit_share([], $this->post(['link_field' => '1', 'link_on' => '1', 'link_days' => '90', 'link_password' => '']));

        $inserts = array_values(array_filter($this->linkWrites(), fn($c) => $c['method'] === 'insert'));
        self::assertCount(1, $inserts, 'one link row');
        $params = $inserts[0]['params'];

        $token = (string) Secrets::decrypt($this->config_root, (string) $params['token_sealed']);
        self::assertTrue((bool) preg_match('/^[A-Za-z0-9_-]{43}$/', $token), 'the sealed value opens to a token');
        self::assertSame(hash('sha256', $token), $params['token_hash']);
        self::assertNull($params['password_hash']);
        self::assertSame(7, $params['created_by']);
        self::assertSame(date('Y-m-d', time() + 90 * 86400), substr((string) $params['expires_at'], 0, 10));
        self::assertFalse(in_array($token, $this->everyParam(), true), 'the token is bound to no statement');
        foreach ($this->db->calls as $call) {
            self::assertFalse(str_contains($call['query'], $token), 'nor written into any SQL');
        }

        //the dialog stays open, saying so
        self::assertNotSame('~reload', $out);
        self::assertStringContainsString(KnowledgeRepo::LINK_MADE_NOTICE, $out);
    }

    public function testAPasswordIsStoredHashedAndShortOnesAreRefused(): void
    {
        $repo = $this->repo(7, true);
        $this->articles[9] = self::article(9, 7);

        $out = $repo->submit_share([], $this->post(['link_field' => '1', 'link_on' => '1', 'link_days' => '30', 'link_password' => 'seven77']));
        self::assertStringContainsString('A link password needs at least 8 characters.', $out);
        self::assertSame([], $this->writes(), 'nothing saved');

        $this->db->reset();
        $repo->submit_share([], $this->post(['link_field' => '1', 'link_on' => '1', 'link_days' => '30', 'link_password' => 'harbor-lights']));
        $insert = array_values(array_filter($this->linkWrites(), fn($c) => $c['method'] === 'insert'))[0];
        self::assertTrue(password_verify('harbor-lights', (string) $insert['params']['password_hash']));
        self::assertFalse(in_array('harbor-lights', $this->everyParam(), true), 'the password is bound to nothing in the clear');
    }

    public function testMakingANewLinkRevokesTheOldAndKeepsItsPassword(): void
    {
        $repo = $this->repo(7, true);
        $this->articles[9] = self::article(9, 7);
        $this->liveLink('article', 9, ExternalShares::new_token(), 7, ['password_hash' => '$2y$10$oldhash']);

        $repo->submit_share([], $this->post(['link_field' => '1', 'link_on' => '1', 'link_days' => '', 'link_password' => '', 'link_new' => '1']));

        $writes = $this->linkWrites();
        self::assertSame(['update', 'insert', 'update'], array_column($writes, 'method'));
        self::assertStringContainsString("kind = 'link' AND target_type = :type AND target_id = :target", $writes[0]['query']);
        self::assertStringContainsString('revoked_at IS NULL', $writes[0]['query']);
        //m1: the old one is withdrawn only if it is still live — an
        //already-expired link is left for prune() to sweep on its own schedule
        self::assertStringContainsString('expires_at > :now', $writes[0]['query']);
        self::assertStringContainsString('token_sealed = NULL', $writes[0]['query']);
        self::assertSame(7, $writes[0]['params']['by']);
        self::assertSame('$2y$10$oldhash', $writes[1]['params']['password_hash'], 'the new link keeps the password');
        self::assertStringContainsString('mdsg_krepo_external_id <> :id', $writes[2]['query'], 'and no other link stays live');
        self::assertContains('commit', array_column($this->db->calls, 'method'));
    }

    public function testANewLinkWithATypedPasswordReplacesIt(): void
    {
        $repo = $this->repo(7, true);
        $this->articles[9] = self::article(9, 7);
        $this->liveLink('article', 9, ExternalShares::new_token(), 7, ['password_hash' => '$2y$10$oldhash']);

        $repo->submit_share([], $this->post(['link_field' => '1', 'link_on' => '1', 'link_days' => '', 'link_password' => 'tide-chart-22', 'link_new' => '1']));

        $insert = array_values(array_filter($this->linkWrites(), fn($c) => $c['method'] === 'insert'))[0];
        self::assertTrue(password_verify('tide-chart-22', (string) $insert['params']['password_hash']));
    }

    public function testRemoveThePasswordMakesANewLinkWithNone(): void
    {
        $repo = $this->repo(7, true);
        $this->articles[9] = self::article(9, 7);
        $this->liveLink('article', 9, ExternalShares::new_token(), 7, ['password_hash' => '$2y$10$oldhash']);

        $out = $repo->submit_share([], $this->post(['link_field' => '1', 'link_on' => '1', 'link_days' => '', 'link_password' => '', 'link_password_clear' => '1']));

        $writes = $this->linkWrites();
        self::assertSame(['update', 'insert', 'update'], array_column($writes, 'method'));
        self::assertNull($writes[1]['params']['password_hash']);
        self::assertStringContainsString(KnowledgeRepo::LINK_MADE_NOTICE, $out);
    }

    public function testTheRemoveCheckboxIsOfferedOnlyForALinkWithAPassword(): void
    {
        $repo = $this->repo(7, true);
        $this->articles[9] = self::article(9, 7);

        $this->liveLink('article', 9, ExternalShares::new_token(), 7, ['password_hash' => '$2y$10$oldhash']);
        self::assertStringContainsString('name="link_password_clear"', $repo->ajax_share_dialog([], ['target' => 'article', 'target_id' => 9]));

        $this->liveLink('article', 9, ExternalShares::new_token());
        self::assertStringNotContainsString('name="link_password_clear"', $repo->ajax_share_dialog([], ['target' => 'article', 'target_id' => 9]));
    }

    /**
     * Autofill: a browser may fill the password box on any save. Unless the
     * link is being turned on or a new one made, the box is not read at all:
     * no new link, no write, not even a refusal for its length.
     */
    public function testAPasswordOnAnOtherwiseUnchangedSaveChangesNothing(): void
    {
        $repo = $this->repo(7, true);
        $this->articles[9] = self::article(9, 7);
        $this->liveLink('article', 9, ExternalShares::new_token());

        foreach (['tide-chart-22', 'short', str_repeat('a', 90)] as $autofilled) {
            $this->db->reset();
            $out = $repo->submit_share([], $this->post(['link_field' => '1', 'link_on' => '1', 'link_days' => '', 'link_password' => $autofilled]));

            self::assertSame('~reload', $out);
            self::assertSame([], $this->linkWrites());
        }
    }

    public function testTurningALinkOnUsesTheTypedPassword(): void
    {
        $repo = $this->repo(7, true);
        $this->articles[9] = self::article(9, 7);

        $repo->submit_share([], $this->post(['link_field' => '1', 'link_on' => '1', 'link_days' => '30', 'link_password' => 'tide-chart-22']));

        $insert = array_values(array_filter($this->linkWrites(), fn($c) => $c['method'] === 'insert'))[0];
        self::assertTrue(password_verify('tide-chart-22', (string) $insert['params']['password_hash']));
    }

    public function testAPasswordOverSeventyTwoBytesIsRefused(): void
    {
        $repo = $this->repo(7, true);
        $this->articles[9] = self::article(9, 7);

        $out = $repo->submit_share([], $this->post(['link_field' => '1', 'link_on' => '1', 'link_days' => '30', 'link_password' => str_repeat('é', 37)]));

        self::assertStringContainsString('at most 72', $out);
        self::assertSame([], $this->writes());
        //the box says the same
        $dialog = $repo->ajax_share_dialog([], ['target' => 'article', 'target_id' => 9]);
        self::assertStringContainsString('maxlength="72"', $dialog);
        self::assertStringContainsString('minlength="8"', $dialog);
    }

    public function testLeavingALiveLinkAloneWritesNothingAndAPeriodRenewsIt(): void
    {
        $repo = $this->repo(7, true);
        $this->articles[9] = self::article(9, 7);
        $this->liveLink('article', 9, ExternalShares::new_token());

        self::assertSame('~reload', $repo->submit_share([], $this->post(['link_field' => '1', 'link_on' => '1', 'link_days' => '', 'link_password' => ''])));
        self::assertSame([], $this->linkWrites());

        $this->db->reset();
        $repo->submit_share([], $this->post(['link_field' => '1', 'link_on' => '1', 'link_days' => '365', 'link_password' => '']));
        $writes = $this->linkWrites();
        self::assertCount(1, $writes);
        self::assertStringContainsString('SET expires_at = :expires, created_by = :by', $writes[0]['query']);
        self::assertSame(44, $writes[0]['params']['id']);
    }

    public function testSwitchingOffRevokesTheLink(): void
    {
        $repo = $this->repo(7, true);
        $this->articles[9] = self::article(9, 7);
        $this->liveLink('article', 9, ExternalShares::new_token());

        $out = $repo->submit_share([], $this->post(['link_field' => '1', 'link_days' => '30', 'link_password' => '']));

        self::assertSame('~reload', $out);
        $writes = $this->linkWrites();
        self::assertCount(1, $writes);
        self::assertStringContainsString('token_sealed = NULL', $writes[0]['query']);
        self::assertSame(['now' => $writes[0]['params']['now'], 'by' => 7, 'id' => 44], $writes[0]['params']);
    }

    public function testAShelfFolderTakesNoLink(): void
    {
        $repo = $this->repo(7, true);
        $this->folders[4] = ['mdsg_krepo_cats_id' => 4, 'user_id' => 7, 'is_private' => 0, 'title' => 'Shelf', 'is_system' => 0];

        $out = $repo->submit_share([], $this->post(['link_field' => '1', 'link_on' => '1'], 'folder', 4));

        self::assertStringContainsString('A public link can’t be made for this.', $out);
        self::assertSame([], $this->writes());
    }

    public function testTheAdminsDialogShowsTheLiveLinkToCopy(): void
    {
        $repo  = $this->repo(7, true);
        $token = ExternalShares::new_token();
        $this->articles[9] = self::article(9, 7);
        $this->liveLink('article', 9, $token);

        $out = preg_replace('/\s+/', ' ', $repo->ajax_share_dialog([], ['target' => 'article', 'target_id' => 9]));

        self::assertStringContainsString('name="link_on" value="1" class="krepo-share-link-on" checked', $out);
        self::assertStringContainsString('Anyone with the link can view · expires', $out);
        self::assertStringContainsString('password: no · opened 3 times', $out);
        self::assertStringContainsString('Make a new link', $out);
        self::assertStringContainsString('The old link will stop working.', $out);
        self::assertTrue(self::tokenIn($out) === $token, 'Copy public link carries the live token');
    }

    /* ------------------------------------------------------ copying it */

    public function testAReaderOfAnArticleWithALiveLinkCopiesThePublicLink(): void
    {
        //10 reads 7's public article and manages nothing
        $repo  = $this->repo(10);
        $repo->url_array = [1 => 9];
        $token = ExternalShares::new_token();
        $this->articles[9] = self::article(9, 7, 0);
        $this->liveLink('article', 9, $token);

        $out = preg_replace('/\s+/', ' ', $this->page($repo));

        self::assertStringContainsString('<span class="krepo-copy-link-label">Copy public link</span>', $out);
        $copied = self::tokenIn($out);
        self::assertTrue($copied !== '' && hash('sha256', $copied) === $this->links['article:9']['token_hash'],
            'the button copies the link whose hash is stored');
        self::assertSame(1, substr_count($out, $copied), 'the token is in the page once, in the button');
    }

    public function testAReaderOfAnArticleInALinkedFolderCopiesTheFolderLink(): void
    {
        $repo  = $this->repo(10);
        $repo->url_array = [1 => 9];
        $token = ExternalShares::new_token();
        $this->articles[9] = self::article(9, 7, 0);
        $this->filed[9]    = [['mdsg_krepo_cats_id' => 4, 'title' => 'Ops', 'is_private' => 1]];
        $this->folders[4]  = ['mdsg_krepo_cats_id' => 4, 'user_id' => 7, 'is_private' => 1, 'title' => 'Ops'];
        $this->liveLink('category', 4, $token);

        $out = $this->page($repo);

        self::assertStringContainsString('Copy public link', $out);
        self::assertTrue(self::tokenIn($out) === $token);
    }

    public function testWithoutALiveLinkTheReaderCopiesTheStaffAddress(): void
    {
        $repo = $this->repo(10);
        $repo->url_array = [1 => 9];
        $this->articles[9] = self::article(9, 7, 0);

        $out = $this->page($repo);

        self::assertStringContainsString('data-url="https://site.test/k/article/9"', $out);
        self::assertStringContainsString('<span class="krepo-copy-link-label">Copy link</span>', $out);
        self::assertStringNotContainsString('/shared/link', $out);
    }

    public function testALinkWhoseCreatorIsNoLongerAnAdminIsNotCopied(): void
    {
        $repo = $this->repo(10);
        $repo->url_array = [1 => 9];
        $this->articles[9] = self::article(9, 7, 0);
        $this->liveLink('article', 9, ExternalShares::new_token());
        $this->admins = [];

        $out = $this->page($repo);

        self::assertStringNotContainsString('/shared/link', $out);
        self::assertStringContainsString('data-url="https://site.test/k/article/9"', $out);
    }

    public function testAPasswordProtectedLinksCopyIsTheLinkAlone(): void
    {
        $repo  = $this->repo(10);
        $repo->url_array = [1 => 9];
        $token = ExternalShares::new_token();
        $this->articles[9] = self::article(9, 7, 0);
        $this->liveLink('article', 9, $token, 7, ['password_hash' => password_hash('harbor-lights', PASSWORD_DEFAULT)]);

        $out = $this->page($repo);

        self::assertTrue(self::tokenIn($out) === $token);
        self::assertStringNotContainsString('harbor-lights', $out);
        self::assertStringNotContainsString('$2y$', $out);
    }

    /* ------------------------------------------------------ folders */

    /** The folder page through shelf(), as rout_index() renders it. */
    private function folderPage(KnowledgeRepo $repo, int $cat, array $folder): string
    {
        $this->db->answerByQuery([
            'c.title, c.is_system, c.sort_order' => [$folder + ['parent_id' => null, 'is_system' => 0, 'sort_order' => 0, 'article_count' => 0]],
        ]);

        return html_entity_decode(
            (string) (new \ReflectionMethod(KnowledgeRepo::class, 'shelf'))->invoke($repo, [], (string) $cat),
            ENT_QUOTES | ENT_HTML5
        );
    }

    public function testAViewerOfAPrivateFolderWithALiveLinkCopiesIt(): void
    {
        //8 owns folder 21 and is an admin; 7 is not, and only views it
        $this->admins = [8];
        $folder = ['mdsg_krepo_cats_id' => 21, 'title' => 'Theirs', 'is_private' => 1, 'user_id' => 8];
        $this->folders[21] = $folder;
        $token = ExternalShares::new_token();
        $this->liveLink('category', 21, $token, 8);

        $html = $this->folderPage($this->repo(7), 21, $folder);

        self::assertStringContainsString('<span class="krepo-copy-link-label">Copy public link</span>', $html);
        self::assertTrue(self::tokenIn($html) === $token, 'the button carries the folder link');
        self::assertStringNotContainsString('ajax_share_dialog', $html);
    }

    public function testTheFolderOwnerGetsShareNotTheCopyButton(): void
    {
        $folder = ['mdsg_krepo_cats_id' => 20, 'title' => 'Mine', 'is_private' => 1, 'user_id' => 7];
        $this->folders[20] = $folder;
        $this->liveLink('category', 20, ExternalShares::new_token(), 7);

        $html = $this->folderPage($this->repo(7, true), 20, $folder);

        self::assertStringContainsString('ajax_share_dialog', $html);
        self::assertStringNotContainsString('krepo-copy-link', $html);
        self::assertStringNotContainsString('/shared/link', $html);
    }

    public function testAFolderWithNoLiveLinkShowsNoCopyButton(): void
    {
        $this->admins = [8];
        $folder = ['mdsg_krepo_cats_id' => 21, 'title' => 'Theirs', 'is_private' => 1, 'user_id' => 8];
        $this->folders[21] = $folder;

        $html = $this->folderPage($this->repo(7), 21, $folder);

        self::assertStringNotContainsString('krepo-copy-link', $html);
    }

    public function testANonAdminFolderOwnerCannotChangeItsLink(): void
    {
        //7 owns the private folder (so manages it) but is no admin
        $repo = $this->repo(7);
        $this->folders[20] = ['mdsg_krepo_cats_id' => 20, 'title' => 'Mine', 'is_private' => 1, 'user_id' => 7, 'is_system' => 0, 'parent_id' => null];

        foreach ([['link_field' => '1', 'link_on' => '1', 'link_days' => '30'], ['link_new' => '1'], ['link_password_clear' => '1'], ['link_field' => '1']] as $fields) {
            $this->db->reset();
            $out = $repo->submit_share([], ['target' => 'folder', 'target_id' => 20] + $fields);

            self::assertStringContainsString(KnowledgeRepo::LINK_ADMINS_ONLY, $out);
            self::assertSame([], $this->writes());
        }

        //and its dialog offers no switch
        $dialog = $repo->ajax_share_dialog([], ['target' => 'folder', 'target_id' => 20]);
        self::assertStringNotContainsString('name="link_on"', $dialog);
        self::assertStringContainsString('Only people with access can open it.', $dialog);
    }
}
