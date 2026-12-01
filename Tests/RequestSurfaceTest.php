<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use Tests\Support\Paths;
use estuaries\Core;
use estuaries\DB;
use estuaries_modules\KnowledgeRepo\KnowledgeRepo;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * What a request can reach on the Knowledge Repo (3.11.2).
 *
 * Before the module declared REQUEST_METHODS, PostRouter would call any of its
 * public methods by name, and the constructor's sign-in "gate" only set a 401
 * header on an ajax post and let the method run. The reader was then user 0,
 * whom visibility_sql() shows every article that is not private: an anonymous
 * search listed all thirteen. Anyone could also send any member of staff a
 * "shared with you" notification carrying text of their choosing, and write
 * bookmarks for user 0.
 */
#[AllowMockObjectsWithoutExpectations]
final class RequestSurfaceTest extends TestCase
{

    private array $saved_session = [];

    protected function setUp(): void
    {
        $this->saved_session = $_SESSION ?? [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->saved_session;
    }

    /* ------------------------------------------------------------ the list */

    public function testEveryDeclaredMethodExistsAndIsPublic(): void
    {
        foreach (KnowledgeRepo::REQUEST_METHODS as $method) {
            $this->assertTrue(method_exists(KnowledgeRepo::class, $method), "{$method}() is declared but does not exist");
            $this->assertTrue((new ReflectionMethod(KnowledgeRepo::class, $method))->isPublic(), $method);
        }
    }

    /** No page posts without a usemethod, so the bare process() path stays shut. */
    public function testProcessIsNotDeclared(): void
    {
        $this->assertNotContains('process', KnowledgeRepo::REQUEST_METHODS);
    }

    /** Every method the pages post, read from the templates and the module source. */
    public function testEveryMethodThePagesPostIsDeclared(): void
    {
        $named = [];
        foreach (array_merge(glob(Paths::module('KnowledgeRepo') . '/assets/js/*.js'), glob(Paths::module('KnowledgeRepo') . '/assets/templates/*.twig')) as $file) {
            $t = file_get_contents($file);
            preg_match_all('/name="usemethod"\s+value="(\w+)"/', $t, $m);
            $named = array_merge($named, $m[1]);
            preg_match_all('/data-usemethod="(\w+)"/', $t, $m);
            $named = array_merge($named, $m[1]);
        }
        $php = file_get_contents(Paths::module('KnowledgeRepo') . '/KnowledgeRepo.php');
        //the bookmark toggle
        preg_match_all("/data-usemethod='(\w+)'/", $php, $m);
        $named = array_merge($named, $m[1]);
        //the search boxes: 'usemethod' => 'ajax_search_panel' : 'ajax_search'
        preg_match_all("/'usemethod'\s*=>\s*[^\n]*/", $php, $lines);
        foreach ($lines[0] as $line) {
            preg_match_all("/'(ajax_\w+)'/", $line, $m);
            $named = array_merge($named, $m[1]);
        }
        //the shelf and revisions pagers post back to the method they are handed
        preg_match_all("/article_rows\([^;]*'(ajax_\w+)'/", $php, $m);
        $named = array_merge($named, $m[1]);
        preg_match_all("/^\s+'(ajax_revisions)',$/m", $php, $m);
        $named = array_merge($named, $m[1]);

        $named = array_values(array_unique($named));
        $this->assertGreaterThanOrEqual(13, count($named), 'found too few usemethods: the patterns have drifted');

        foreach ($named as $method) {
            $this->assertTrue(method_exists(KnowledgeRepo::class, $method), "the page posts {$method}(), which does not exist");
            $this->assertContains($method, KnowledgeRepo::REQUEST_METHODS, "the page posts {$method}() but it is not declared");
        }
    }

    /**
     * The outside door's handlers: a visitor with no account posts the
     * invitation's token to guest_signin (3.16.0), an open link's token to
     * link_open and its password to link_password (3.17.0), so none can open
     * with the sign-in gate. Each opens with its flood check instead, and
     * GuestDoorTest / LinkDoorTest / GuestSweepTest pin what they do.
     */
    private const OUTSIDE_HANDLERS = ['guest_signin', 'link_open', 'link_password'];

    /**
     * Each outside handler, its flood event, and what it must not reach
     * before the check: the token lookup, the session's pending link, the
     * password (open links, 3.17.0).
     */
    private const OUTSIDE_FLOOD = [
        'guest_signin'  => ['GUEST_FLOOD_EVENT', ['find_guest_by_token', '$post[']],
        'link_open'     => ['LINK_FLOOD_EVENT', ['find_link_by_token', '$post[']],
        'link_password' => ['LINK_FLOOD_EVENT', ['find_link_by_id', 'LINK_PENDING_KEY', 'password_verify', '$post[']],
    ];

    public function testTheOutsideHandlerOpensWithItsFloodCheck(): void
    {
        $this->assertSame(self::OUTSIDE_HANDLERS, array_keys(self::OUTSIDE_FLOOD));

        foreach (self::OUTSIDE_FLOOD as $method => [$event, $after]) {
            $this->assertContains($method, KnowledgeRepo::REQUEST_METHODS);
            $body = \Tests\Support\SourceOf::method(KnowledgeRepo::class, $method);
            $flood = strpos($body, '->is_allowed(KnowledgeRepo::' . $event) ?: strpos($body, '->is_allowed(self::' . $event);
            $this->assertNotFalse($flood, "{$method}() has no flood check");
            foreach ($after as $needle) {
                $at = strpos($body, $needle);
                $this->assertNotFalse($at, "{$method}() never reaches {$needle}");
                $this->assertLessThan($at, $flood, "{$method}() reaches {$needle} before its flood check");
            }
        }
    }

    /** A handler added to the list later is gated too: each opens with the sign-in check. */
    public function testEveryDeclaredHandlerOpensWithTheSignInGate(): void
    {
        foreach (array_diff(KnowledgeRepo::REQUEST_METHODS, self::OUTSIDE_HANDLERS) as $method) {
            $r = new ReflectionMethod(KnowledgeRepo::class, $method);
            $lines = array_slice(file($r->getFileName()), $r->getStartLine() - 1, $r->getEndLine() - $r->getStartLine() + 1);
            $body = trim(implode('', array_slice($lines, 2, 3)));

            $this->assertStringStartsWith('if (!$this->signed_in())', $body, "{$method}() does not open with the sign-in gate");
        }
    }

    /* ----------------------------------------------------------- anonymous */

    /** @return array<string, array{string, array, string}> */
    public static function handlers(): array
    {
        $post = ['q' => 'oyster', 'page' => 1, 'id' => 37, 'mdsg_krepo_id' => 37, 'share_with' => 28,
                 'share_note' => 'click here', 'title' => 'x', 'content' => 'x', 'revision_id' => 1,
                 'category_name' => 'x'];

        return [
            'widget'               => ['widget', [[], $post], 'empty'],
            'ajax_guide'           => ['ajax_guide', [[], $post], 'prompt'],
            'ajax_search'          => ['ajax_search', [[], $post], 'prompt'],
            'ajax_search_panel'    => ['ajax_search_panel', [[], $post], 'prompt'],
            'ajax_widget_search'   => ['ajax_widget_search', [[], $post], 'prompt'],
            'ajax_revisions'       => ['ajax_revisions', [[], $post], 'prompt'],
            'ajax_toggle_bookmark' => ['ajax_toggle_bookmark', [37], 'prompt'],
            // Email link (3.15.0): share_article answers its dialog, so it says to sign in
            'share_article'        => ['share_article', [[], $post], 'prompt'],
            'ajax_email_link_dialog' => ['ajax_email_link_dialog', [[], ['mdsg_krepo_id' => 37]], 'prompt'],
            // the Share dialog (3.15.0): its one-line refusal says to sign in
            'ajax_share_dialog'    => ['ajax_share_dialog', [[], ['target' => 'article', 'target_id' => 37]], 'prompt'],
            'submit_share'         => ['submit_share', [[], ['target' => 'article', 'target_id' => 37, 'access' => 'everyone']], 'prompt'],
            'save_article'         => ['save_article', [[], $post], 'refused'],
            'delete_article'       => ['delete_article', [37], 'refused'],
            'undelete_article'     => ['undelete_article', [37], 'refused'],
            'restore_revision'     => ['restore_revision', [[], $post], 'refused'],
            'save_category'        => ['save_category', [[], $post], 'refused'],
            'delete_category'      => ['delete_category', [4], 'refused'],
            //folders (3.12.0): JSON for the script, or nothing for a fragment
            'ajax_set_view'        => ['ajax_set_view', [[], ['view' => 'icons']], 'json'],
            'ajax_move_folder'     => ['ajax_move_folder', [[], ['folder' => 4, 'parent' => 0]], 'json'],
            'ajax_file_article'    => ['ajax_file_article', [[], ['article' => 37, 'folder' => 4]], 'json'],
            'ajax_folder_rows'     => ['ajax_folder_rows', [[], ['folder' => 4]], 'empty'],
            'ajax_new_folder'      => ['ajax_new_folder', [[], ['parent' => 4, 'title' => 'x']], 'json'],
            // importing files (3.14.0)
            'ajax_import_file'     => ['ajax_import_file', [[], ['folder' => 5]], 'json_signed_out'],
            'import_checked'       => ['import_checked', [[], $post], 'refused'],
            'import_checked_many'  => ['import_checked_many', [[], $post], 'refused'],
            // the Shared outside overview (3.17.0, Task 3): admin-only, so an
            // anonymous request gets the same "sign in" prompt as any other
            // handler here that opens with the sign-in gate
            'ajax_sharedoutside_table' => ['ajax_sharedoutside_table', [[], $post], 'prompt'],
            'submit_revoke_external'   => ['submit_revoke_external', [[], ['external_id' => 1]], 'prompt'],
            // "Your organization's name" (3.18.3), the same screen: a plain
            // save handler, refused like save_category/delete_category
            'submit_org_name'          => ['submit_org_name', [[], ['org_name' => 'Example University']], 'refused'],
        ];
    }

    public function testTheProviderCoversTheWholeSurface(): void
    {
        $this->assertEqualsCanonicalizing(array_values(array_diff(KnowledgeRepo::REQUEST_METHODS, self::OUTSIDE_HANDLERS)), array_keys(self::handlers()));
    }

    /** Nobody signed in: every handler says no without touching the database. */
    #[DataProvider('handlers')]
    public function testAnAnonymousRequestReachesNothing(string $method, array $args, string $expect): void
    {
        $repo = $this->repo(0, [], $this->dbThatMustNotBeUsed());

        $out = $repo->$method(...$args);

        match ($expect) {
            'empty'   => $this->assertSame('', $out),
            'prompt'  => $this->assertStringContainsString('Sign in', $out),
            'refused' => $this->assertFalse($out),
            'json'    => $this->assertSame(['ok' => false, 'error' => 'Sign in to use the Knowledge Repo.'], json_decode($out, true)),
            //ajax_import_file's sign-out answer also tells the page not to offer a retry
            'json_signed_out' => $this->assertSame(['ok' => false, 'error' => 'Sign in to use the Knowledge Repo.', 'signed_out' => true], json_decode($out, true)),
        };
    }

    /** A session with a user id but no Authenticated role is not signed in either. */
    public function testAUserIdWithoutTheAuthenticatedRoleIsNotEnough(): void
    {
        $repo = $this->repo(28, [], $this->dbThatMustNotBeUsed());

        //login_prompt() explains rather than offering a form to someone with a session
        $this->assertStringContainsString('permission', $repo->ajax_search([], ['q' => 'oyster']));
        $this->assertStringContainsString('Sign in', $repo->share_article([], ['mdsg_krepo_id' => 37, 'share_with' => 99]));
        $this->assertStringContainsString('Sign in', $repo->ajax_email_link_dialog([], ['mdsg_krepo_id' => 37]));
    }

    /* ------------------------------------------------------------- helpers */

    private function repo(int $me, array $roles, DB $db): KnowledgeRepo
    {
        $session = $me ? ['user' => ['user_id' => $me], 'user_roles' => $roles] : ['user_roles' => []];

        $core = $this->createStub(Core::class);
        $core->session = $session;

        $repo = (new ReflectionClass(KnowledgeRepo::class))->newInstanceWithoutConstructor();
        $repo->core = $core;
        $repo->db = $db;
        $repo->post = ['action' => 'ajax'];
        $repo->get = [];
        (new ReflectionProperty(KnowledgeRepo::class, 'me'))->setValue($repo, $me);
        (new ReflectionProperty(KnowledgeRepo::class, 'my_roles'))->setValue($repo, $roles);

        return $repo;
    }

    private function dbThatMustNotBeUsed(): DB
    {
        $db = $this->createMock(DB::class);
        $db->expects($this->never())->method($this->anything());

        return $db;
    }
}
