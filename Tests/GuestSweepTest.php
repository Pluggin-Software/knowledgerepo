<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use estuaries\Guest;
use estuaries_modules\KnowledgeRepo\KnowledgeRepo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\FakeDB;
use estuaries_modules\KnowledgeRepo\Tests\Support\KnowledgeRepoGuestHarness;

/**
 * Every door into the Knowledge Repo, knocked on by an outside guest (3.16.0):
 * a krepo_guest session and no staff sign-in, on the public page; and
 * (3.17.0) by an anonymous visitor an open link let in: no Guest identity at
 * all, only krepo_link_ok in the session.
 *
 * Found by reflection — every public rout_, ajax_ and submit_ method, every
 * REQUEST_METHODS handler and the ModulesInterface entry points — so one added
 * tomorrow is swept with nothing to register. The database answers every
 * lookup with one plausible row (a live share, an article that is not
 * deleted, a page open to anyone), so a handler cannot pass merely because it
 * found nothing.
 *
 * Only the outside door's own five may answer with anything but a refusal,
 * and nothing may write anywhere but the view log, a share's last_used_at and
 * the flood table.
 */
final class GuestSweepTest extends TestCase
{
    use KnowledgeRepoGuestHarness;

    /**
     * The outside door: the only methods a guest or a link visitor may get an
     * answer from. Open links (3.17.0) added exactly rout_link, link_open and
     * link_password.
     */
    private const OUTSIDE_DOOR = [
        'rout_guest', 'guest_signin', 'rout_shared', 'rout_original', 'rout_guest_signout',
        'rout_link', 'link_open', 'link_password',
    ];

    /** Who knocks: an invited guest, or an anonymous visitor an open link let in. */
    private const VISITORS = ['guest', 'link'];

    /**
     * How the router reaches the door on the public page: view() (and
     * process(), which is view()) hands /shared/article/72 to rout_shared().
     * GuestDoorTest::testAStaffRouteOnThePublicPageIsTheClosedPage holds every
     * other address there shut.
     */
    private const DOOR_ENTRIES = ['process', 'view'];

    /** Not doors: the constructor's helpers and library methods no request names. */
    private const NOT_DOORS = ['__construct', 'set_roles', 'form_prep', 'guide_html', 'loader'];

    protected function setUp(): void
    {
        $this->setUpGuestDoor();
        //starts PHP's session, so what a test puts in $_SESSION stays there
        Guest::end();
    }

    /** The session $visitor knocks with. */
    private function knockAs(string $visitor): void
    {
        Guest::end();
        unset($_SESSION[KnowledgeRepo::LINK_SESSION_KEY], $_SESSION[KnowledgeRepo::LINK_PENDING_KEY]);

        if ($visitor === 'guest') {
            Guest::start(KnowledgeRepo::GUEST_TYPE, 1, ['email' => 'guest@partner.org', 'label' => 'guest@partner.org']);

            return;
        }

        //a link visitor: anonymous, let in by link 1 just now, and waiting on its password too
        $_SESSION[KnowledgeRepo::LINK_SESSION_KEY] = [1 => time()];
        $_SESSION[KnowledgeRepo::LINK_PENDING_KEY] = 1;
    }

    protected function tearDown(): void
    {
        $this->tearDownGuestDoor();
    }

    /** @return array<string, array{string, string}> every door, for each visitor */
    public static function knocks(): array
    {
        $out = [];
        foreach (self::doors() as $name => [$method]) {
            foreach (self::VISITORS as $visitor) {
                $out[$name . ' as ' . $visitor] = [$method, $visitor];
            }
        }

        return $out;
    }

    /** @return array<string, array{string}> */
    public static function doors(): array
    {
        $out = [];
        foreach ((new ReflectionClass(KnowledgeRepo::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
            $name = $m->getName();
            if ($m->isStatic() || in_array($name, self::NOT_DOORS, true)) {
                continue;
            }
            $declared = in_array($name, KnowledgeRepo::REQUEST_METHODS, true);
            $entry    = in_array($name, ['process', 'view', 'add', 'edit', 'delete'], true);
            if (!$declared && !$entry && !preg_match('/^(rout_|ajax_|submit_)/', $name)) {
                continue;
            }
            $out[$name] = [$name];
        }
        ksort($out);

        return $out;
    }

    public function testTheSweepFindsTheDoors(): void
    {
        $doors = array_keys(self::doors());

        foreach (array_merge(self::OUTSIDE_DOOR, KnowledgeRepo::REQUEST_METHODS, ['rout_index', 'rout_article', 'rout_docx', 'process', 'view']) as $must) {
            $this->assertContains($must, $doors);
        }
    }

    /**
     * A FakeDB that answers every select with one row that would let anything
     * through: a live share of $kind ('guest', or 'link' with no password).
     */
    private function permissive(KnowledgeRepo $repo, string $kind = 'guest'): FakeDB
    {
        $row = [
            'mdsg_krepo_id' => 72, 'mdsg_krepo_cats_id' => 5, 'mdsg_krepo_external_id' => 1,
            'kind' => $kind, 'password_hash' => null, 'token_sealed' => null, 'target_type' => 'article', 'target_id' => 72, 'email' => 'guest@partner.org',
            'token_hash' => str_repeat('a', 64), 'created_by' => 28, 'revoked_at' => null,
            'expires_at' => date('Y-m-d H:i:s', time() + 86400), 'last_used_at' => null,
            'user_id' => 28, 'is_private' => 0, 'deleted' => 0, 'import_unchecked' => 0, 'active' => 1,
            'title' => 'Printer notes', 'content' => '<p>Body</p>', 'imported_from' => null, 'folder_title' => 'Board papers',
            'roles' => '', 'page_url' => '/shared', 'c' => 1, 'n' => 0, 'user_first' => 'Kevin', 'user_last' => 'Bruce',
            'is_system' => 0, 'parent_id' => null, 'can_edit' => 1, 'secret_field' => 'ZZ-SECRET-ZZ',
        ];
        $db = new class($row) extends FakeDB {
            public function __construct(private array $row) {}

            public function select($prepared_query, $value_array = [], $return_single_layer_array = false, $test = null): mixed
            {
                $this->calls[] = ['method' => 'select', 'query' => $prepared_query, 'params' => (array) $value_array];

                return $return_single_layer_array ? $this->row : [$this->row];
            }
        };
        $db->tablesDefault(true);
        $repo->db = $db;
        (new ReflectionProperty(KnowledgeRepo::class, 'external_shares'))->setValue($repo, new \estuaries_modules\KnowledgeRepo\ExternalShares($db));

        return $db;
    }

    /** What a handler answers a guest with when it says no. */
    private function isRefusal(mixed $out, int $sent_before): bool
    {
        //an outside answer: the closed page
        if (count($this->sent) > $sent_before) {
            $last = $this->last();

            return $last['status'] === 404 && str_contains($last['body'], 'Nothing here.');
        }
        if ($out === null || $out === false || $out === '') {
            return true;
        }
        if (!is_string($out)) {
            return false;
        }
        $json = json_decode($out, true);
        if (is_array($json)) {
            return ($json['ok'] ?? null) === false;
        }

        return str_contains($out, 'Sign in') && !str_contains($out, 'Printer notes') && !str_contains($out, 'Body');
    }

    #[DataProvider('knocks')]
    public function testAGuestReachesOnlyTheOutsideDoor(string $method, string $visitor): void
    {
        $this->sweep($method, $visitor, 39, array_merge(self::OUTSIDE_DOOR, self::DOOR_ENTRIES));
    }

    /**
     * The same knock with no page row at all, the way PostRouter builds the
     * module for a posted useclass (Final fix wave): nothing tells it this is
     * the public page, so only the outside door's own five may answer, and
     * process()/view() are staff entry points like any other.
     */
    #[DataProvider('knocks')]
    public function testAGuestPostingWithNoPageReachesOnlyTheOutsideDoor(string $method, string $visitor): void
    {
        $this->sweep($method, $visitor, 0, self::OUTSIDE_DOOR);
    }

    /** Call $method as $visitor on $page_id; only $may_answer may give anything but a refusal or write. */
    private function sweep(string $method, string $visitor, int $page_id, array $may_answer): void
    {
        $this->knockAs($visitor);
        $repo = $this->door($page_id === 0 ? [] : ['article', '72'], $page_id);
        $db   = $this->permissive($repo, $visitor);
        $repo->post = ['action' => 'ajax'];

        $body = [
            'id' => 72, 'mdsg_krepo_id' => 72, 'mdsg_krepo_cats_id' => 5, 'q' => 'printer', 'title' => 'pwned',
            'content' => '<p>pwned</p>', 'share_with' => 28, 'share_note' => 'x', 'target' => 'article', 'target_id' => 72,
            'access' => 'everyone', 'guest_invite_email' => 'evil@example.test', 'folder' => 5, 'article' => 72,
            'parent' => 0, 'view' => 'icons', 'revision_id' => 1, 'revision_no' => 1, 'category_name' => 'x',
            'is_private' => 0, 'token' => 'not-a-real-token-xxxxxxxxxxxxxxxxxxxxxxxxxx', 'grant' => ['user:9' => 'editor'],
            'password' => 'not-the-password', 'link_field' => 1, 'link_on' => 1, 'link_new' => 1, 'link_days' => 30,
        ];

        $params = (new ReflectionMethod(KnowledgeRepo::class, $method))->getParameters();
        $args   = ($params[0] ?? null)?->getName() === 'id' ? [72] : [$body, $body];
        if ($method === 'view') {
            $args = [null, $body, $body];
        }

        $before = count($this->sent);
        set_error_handler(static fn() => true, E_WARNING | E_NOTICE | E_DEPRECATED | E_USER_DEPRECATED);
        ob_start();
        try {
            $out = $repo->{$method}(...$args);
        } catch (\Throwable $e) {
            //a guest's request should be told no, not crash on the way
            $out = null;
            $this->fail("{$method}() threw for a {$visitor}: " . $e->getMessage());
        } finally {
            ob_end_clean();
            restore_error_handler();
        }

        //what was written, by anyone, as the guest
        foreach (['insert', 'update', 'delete', 'insert_form', 'update_form', 'install_script'] as $kind) {
            foreach ($db->callsTo($kind) as $call) {
                $q = preg_replace('/\s+/', ' ', (string) $call['query']);
                $allowed = str_starts_with($q, 'INSERT INTO mdsg_krepo_external_log ')
                    || preg_match('/^UPDATE mdsg_krepo_external SET last_used_at = :now WHERE mdsg_krepo_external_id = :id$/', trim($q))
                    || str_contains($q, 'core_flood');
                $this->assertTrue((bool) $allowed, "{$method}() as a {$visitor} wrote: {$q}");
                $this->assertContains($method, $may_answer, "{$method}() as a {$visitor} wrote anything at all: {$q}");
            }
        }

        if (in_array($method, $may_answer, true)) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->assertTrue($this->isRefusal($out, $before), "{$method}() answered a {$visitor}: " . substr(var_export($out, true), 0, 300));
    }

    /** The outside door, as a guest: the article is read and the view logged, and nothing else is written. */
    public function testTheDoorItselfWritesOnlyTheLog(): void
    {
        $this->knockAs('guest');
        $repo = $this->door(['article', '72']);
        $db   = $this->permissive($repo);
        $repo->rout_shared();

        $this->assertSame(200, $this->last()['status']);
        $this->assertStringContainsString('Printer notes', $this->last()['body']);
        $this->assertStringNotContainsString('ZZ-SECRET-ZZ', $this->last()['body']);
        $this->assertCount(1, $db->callsTo('insert'));
        $this->assertCount(1, $db->callsTo('update'));
    }

    /** The same, as a link visitor: the view is logged against the link, and nothing else is written. */
    public function testTheDoorWritesOnlyTheLogForALinkVisitor(): void
    {
        $this->knockAs('link');
        $repo = $this->door(['article', '72']);
        $db   = $this->permissive($repo, 'link');
        $repo->rout_shared();

        $this->assertSame(200, $this->last()['status']);
        $this->assertStringContainsString('Printer notes', $this->last()['body']);
        $this->assertStringContainsString('Shared publicly by', $this->last()['body']);
        $this->assertStringNotContainsString('ZZ-SECRET-ZZ', $this->last()['body']);
        $this->assertCount(1, $db->callsTo('insert'));
        $this->assertSame(1, $db->callsTo('insert')[0]['params']['id']);
        $this->assertCount(1, $db->callsTo('update'));
        $this->assertFalse(Guest::is_active(), 'a link visitor is never a guest');
    }
}
