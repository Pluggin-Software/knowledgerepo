<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use Tests\Support\Paths;
use estuaries\Guest;
use estuaries_modules\KnowledgeRepo\KnowledgeRepo;
use PHPUnit\Framework\TestCase;
use estuaries_modules\KnowledgeRepo\Tests\Support\KnowledgeRepoGuestHarness;

/**
 * The outside door (3.16.0): an outside guest signs in with the token from
 * their invitation and reads what was shared with them on the public page,
 * and nothing else. Every read asks the database again, so a share that stops
 * being good stops working on the very next request.
 */
final class GuestDoorTest extends TestCase
{
    use KnowledgeRepoGuestHarness;

    private const TOKEN  = 'Tk_abcdefghijklmnopqrstuvwxyz0123456789ABCDE';
    private const FOLDER_TOKEN = 'Fk_abcdefghijklmnopqrstuvwxyz0123456789ABCDE';

    protected function setUp(): void
    {
        $this->setUpGuestDoor();
        $this->article(72);
        $this->share(1, 'article', 72, self::TOKEN);
    }

    protected function tearDown(): void
    {
        $this->tearDownGuestDoor();
    }

    private function asGuest(string $email = 'guest@partner.org', int $id = 1): void
    {
        Guest::start(KnowledgeRepo::GUEST_TYPE, $id, ['email' => $email, 'label' => $email]);
    }

    private function read(string ...$url): array
    {
        $this->door($url)->view();

        return $this->last();
    }

    private function assertClosed(array $response, string $words = 'Nothing here.'): void
    {
        $this->assertSame(404, $response['status']);
        $this->assertStringContainsString($words, $response['body']);
        $this->assertStringNotContainsString('Printer notes', $response['body']);
    }

    /* -------------------------------------------------------------- sign-in */

    public function testTheLandingPagePostsAnEmptyTokenFieldToGuestSignin(): void
    {
        $r = $this->read('guest');

        $this->assertSame(200, $r['status']);
        $this->assertStringContainsString('Opening your shared item', $r['body']);
        $this->assertStringContainsString('<noscript><p>Please turn on JavaScript to open this link.</p></noscript>', $r['body']);
        $this->assertMatchesRegularExpression('~<form method="post" action="/shared/guest" id="krepo-guest-signin"~', $r['body']);
        $this->assertStringContainsString('name="usemethod" value="guest_signin"', $r['body']);
        $this->assertStringContainsString('name="token" value=""', $r['body']);
        $this->assertMatchesRegularExpression('/name=[\'"]_token[\'"]/', $r['body'], 'the form carries the CSRF token');
        $this->assertStringNotContainsString('name="id"', $r['body']);
        $this->assertStringContainsString('/modules/KnowledgeRepo/assets/js/javascript.js', $r['body']);
    }

    public function testTheLandingScriptClearsTheFragmentBeforeItPosts(): void
    {
        $js = file_get_contents(Paths::module('KnowledgeRepo') . '/assets/js/javascript.js');
        $landing = substr($js, strpos($js, "getElementById('krepo-guest-signin')"), 1200);

        $this->assertLessThan(strpos($landing, 'form.submit()'), strpos($landing, 'history.replaceState'));
        $this->assertStringContainsString('form.elements.token.value', $landing);
        //the landing page has no jQuery: the staff half of the file must not need it there
        $this->assertStringContainsString('if (window.jQuery) jQuery(function ($) {', $js);
    }

    public function testAValidTokenSignsInAndOpensTheArticle(): void
    {
        $r = $this->sign_in(self::TOKEN);

        $this->assertSame(303, $r['status']);
        $this->assertSame('/shared/article/72', $r['location']);
        $this->assertTrue(Guest::is_active(KnowledgeRepo::GUEST_TYPE));
        $this->assertSame('guest@partner.org', Guest::email());
        $this->assertSame(1, Guest::id(KnowledgeRepo::GUEST_TYPE));
        $this->assertSame([], $this->flood->rows, 'a good sign-in is not a failure');
    }

    public function testAFolderInvitationOpensTheFolder(): void
    {
        $this->folder(5);
        $this->share(2, 'category', 5, self::FOLDER_TOKEN);

        $r = $this->sign_in(self::FOLDER_TOKEN);

        $this->assertSame(303, $r['status']);
        $this->assertSame('/shared/folder/5', $r['location']);
    }

    /** @return array<string, array{\Closure}> */
    public static function badLinks(): array
    {
        return [
            'unknown token' => [fn(self $t) => null, 'not-the-token-at-all-0000000000000000000000'],
            'empty token'   => [fn(self $t) => null, ''],
            'expired'       => [fn(self $t) => $t->external[1]['expires_at'] = date('Y-m-d H:i:s', time() - 60), self::TOKEN],
            'revoked'       => [fn(self $t) => $t->external[1]['revoked_at'] = date('Y-m-d H:i:s', time() - 60), self::TOKEN],
            'article gone'  => [fn(self $t) => $t->articles[72]['deleted'] = 1, self::TOKEN],
            'creator left'  => [fn(self $t) => $t->accounts[28] = false, self::TOKEN],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badLinks')]
    public function testALinkThatOpensNothingIsClosedAndCounted(\Closure $break, string $token): void
    {
        $break($this);

        $r = $this->sign_in($token);

        $this->assertClosed($r, KnowledgeRepo::LINK_CLOSED);
        $this->assertFalse(Guest::is_active());
        $this->assertCount(1, $this->flood->rows);
        $this->assertSame(['krepo_guest_signin', '198.51.100.7'], [$this->flood->rows[0]['event'], $this->flood->rows[0]['identifier']]);
        $this->assertSame(900, $this->flood->rows[0]['expires'] - $this->flood->rows[0]['created']);
    }

    public function testTheEleventhFailureIsRefusedBeforeAnyLookup(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->assertClosed($this->sign_in('wrong-' . $i . '-xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx'), KnowledgeRepo::LINK_CLOSED);
        }

        //even the right token, now: the address is refused before it is looked at
        $repo = $this->door();
        $repo->guest_signin([], ['token' => self::TOKEN]);

        $this->assertSame(429, $this->last()['status']);
        $this->assertStringContainsString('Too many tries', $this->last()['body']);
        $this->assertFalse(Guest::is_active());
        $this->assertSame([], array_filter($this->db->callsTo('select'), fn($c) => str_contains($c['query'], 'mdsg_krepo_external')));

        //the window lapses and the right token works again
        $this->flood->time += 901;
        $this->assertSame(303, $this->sign_in(self::TOKEN)['status']);
    }

    public function testTheTokenIsNeverRecordedAnywhereButTheHash(): void
    {
        $this->sign_in(self::TOKEN);
        $signin = $this->db;
        $this->read('article', '72');
        $reader = $this->db;

        $this->assertStringNotContainsString(self::TOKEN, (string) $this->sent[0]['location']);
        $this->assertStringNotContainsString(self::TOKEN, serialize($_SESSION), 'the session holds the address, never the token');
        $this->assertStringNotContainsString(self::TOKEN, serialize($this->flood->rows));
        foreach ($this->sent as $response) {
            $this->assertStringNotContainsString(self::TOKEN, serialize($response));
        }
        $hashed = false;
        foreach ([$signin, $reader] as $db) {
            foreach (['select', 'insert', 'update', 'delete'] as $m) {
                foreach ($db->callsTo($m) as $call) {
                    $this->assertStringNotContainsString(self::TOKEN, $call['query'] . serialize($call['params']));
                    $hashed = $hashed || in_array(hash('sha256', self::TOKEN), $call['params'], true);
                }
            }
        }
        $this->assertTrue($hashed, 'the lookup is by the hash');
    }

    public function testSigningOutEndsTheGuestSession(): void
    {
        $this->asGuest();
        $r = $this->read('signout');

        $this->assertSame(200, $r['status']);
        $this->assertStringContainsString('You’ve signed out.', $r['body']);
        $this->assertFalse(Guest::is_active());
        $this->assertClosed($this->read('article', '72'));
    }

    /* -------------------------------------------------------------- reading */

    public function testTheReaderShowsTheArticleAndNothingElse(): void
    {
        $this->asGuest();
        $r = $this->read('article', '72');
        $html = $r['body'];

        $this->assertSame(200, $r['status']);
        $this->assertStringContainsString('<h1 class="krepo-outside-title">Printer notes</h1>', $html);
        $this->assertStringContainsString('<p>Use the <strong>back</strong> tray.</p>', $html);
        $this->assertStringContainsString('Shared by Kevin Bruce', $html);
        $this->assertStringContainsString('href="/shared/signout"', $html);

        $this->assertStringNotContainsString('ZZ-SECRET-ZZ', $html);
        foreach (['Secret', 'revision', 'Revision', 'History', 'Edit', 'Share this', 'Change sharing', 'Email link', 'krepo-share', 'usemethod', 'es_ajax', 'Remove', 'tag', 'Bookmark', '/apps/knowledge-repo', 'Download the original'] as $absent) {
            $this->assertStringNotContainsString($absent, $html, "the outside page shows {$absent}");
        }
        //a bare document: no theme, no navigation, no site scripts
        $this->assertStringStartsWith('<!DOCTYPE html>', ltrim(preg_replace('/\{#.*?#\}/s', '', $html)));
        $this->assertStringNotContainsString('<nav', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $html);

        //the Secret Field is not even read
        foreach ($this->db->callsTo('select') as $call) {
            $this->assertStringNotContainsString('secret_field', $call['query']);
            $this->assertDoesNotMatchRegularExpression('/SELECT\s+(k\.)?\*\s+FROM\s+mdsg_krepo\b(?!_)/', $call['query']);
        }

        //what the fake filters on is what the SQL says: no deleted article, no unchecked import
        $reads = array_values(array_filter($this->db->callsTo('select'), fn($c) => str_contains($c['query'], 'SELECT mdsg_krepo_id, title, content, imported_from')));
        $this->assertCount(1, $reads);
        $this->assertStringContainsString('deleted = 0', $reads[0]['query']);
        $this->assertStringContainsString('import_unchecked = 0', $reads[0]['query']);

        //the view is logged, against the share, with the address it came from
        $log = array_values(array_filter($this->db->callsTo('insert'), fn($c) => str_contains($c['query'], 'mdsg_krepo_external_log')));
        $this->assertCount(1, $log);
        $this->assertSame(['id' => 1, 'article' => 72, 'ip' => '198.51.100.7', 'ua' => 'GuestDoorTest'], $log[0]['params']);
    }

    public function testTheBodyIsCleanedOnTheWayOut(): void
    {
        $this->article(72, ['content' => '<p>ok</p><script>steal()</script><img src="x" onerror="steal()">']);
        $this->asGuest();
        $html = $this->read('article', '72')['body'];

        $this->assertStringNotContainsString('steal()', $html);
        $this->assertStringContainsString('<p>ok</p>', $html);
    }

    public function testATitleIsText(): void
    {
        $this->article(72, ['title' => '<b>Bold</b> & co']);
        $this->asGuest();
        $html = $this->read('article', '72')['body'];

        $this->assertStringContainsString('&lt;b&gt;Bold&lt;/b&gt; &amp; co', $html);
        $this->assertStringNotContainsString('<b>Bold</b>', $html);
    }

    public function testASharedFolderListsWhatIsInItNow(): void
    {
        $this->folder(5);
        $this->article(80, ['title' => 'Agenda']);
        $this->article(81, ['title' => 'Minutes']);
        $this->article(82, ['title' => 'Deleted one', 'deleted' => 1]);
        $this->article(83, ['title' => 'Unchecked import', 'import_unchecked' => 1]);
        $this->article(84, ['title' => 'In another folder']);
        $this->filed = [5 => [80, 81, 82, 83], 6 => [84]];
        $this->share(2, 'category', 5, self::FOLDER_TOKEN);
        $this->asGuest();

        $r = $this->read('folder', '5');

        $this->assertSame(200, $r['status']);
        $this->assertStringContainsString('<h1 class="krepo-outside-title">Board papers</h1>', $r['body']);
        $this->assertStringContainsString('<a href="/shared/article/80">Agenda</a>', $r['body']);
        $this->assertStringContainsString('<a href="/shared/article/81">Minutes</a>', $r['body']);
        foreach (['Deleted one', 'Unchecked import', 'In another folder'] as $absent) {
            $this->assertStringNotContainsString($absent, $r['body']);
        }
        $log = array_values(array_filter($this->db->callsTo('insert'), fn($c) => str_contains($c['query'], 'mdsg_krepo_external_log')));
        $this->assertSame(['id' => 2, 'article' => null], array_intersect_key($log[0]['params'], ['id' => 0, 'article' => 0]));

        $list = array_values(array_filter($this->db->callsTo('select'), fn($c) => str_contains($c['query'], 'SELECT k.mdsg_krepo_id, k.title')));
        $this->assertStringContainsString('k.deleted = 0', $list[0]['query']);
        $this->assertStringContainsString('k.import_unchecked = 0', $list[0]['query']);

        //an article in it opens through the folder share
        $this->assertSame(200, $this->read('article', '80')['status']);
        //one in another folder does not
        $this->assertClosed($this->read('article', '84'));
        $this->assertClosed($this->read('article', '83'), 'Nothing here.');
    }

    /**
     * A folder share covers only the articles filed directly in that folder,
     * never a subfolder's: deliberately different from a staff folder share,
     * which covers the whole branch. folder_holds() checks membership in the
     * shared folder alone, so a subfolder (even one nested under it with
     * parent_id) gets nothing from its parent's share.
     */
    public function testASubfolderIsNotCoveredByItsParentsShare(): void
    {
        $this->folder(5);
        $this->folder(6, ['parent_id' => 5, 'title' => 'Subfolder']);
        $this->article(90, ['title' => 'Buried']);
        $this->filed = [5 => [], 6 => [90]];
        $this->share(2, 'category', 5, self::FOLDER_TOKEN);
        $this->asGuest();

        //the subfolder's own list is closed: no share names it
        $this->assertClosed($this->read('folder', '6'));

        //an article filed only in the subfolder is not reached by the parent's share
        $this->assertClosed($this->read('article', '90'));
    }

    public function testAnotherArticleOrFolderIsClosed(): void
    {
        $this->article(73, ['title' => 'Someone else', 'is_private' => 0]);
        $this->folder(6);
        $this->asGuest();

        $this->assertClosed($this->read('article', '73'));
        $this->assertClosed($this->read('folder', '6'));
        $this->assertClosed($this->read('article', '999'));
    }

    /** @return array<string, array{\Closure}> */
    public static function accessEnds(): array
    {
        return [
            'share revoked'           => [fn(self $t) => $t->external[1]['revoked_at'] = date('Y-m-d H:i:s')],
            'share expired'           => [fn(self $t) => $t->external[1]['expires_at'] = date('Y-m-d H:i:s', time() - 1)],
            'article deleted'         => [fn(self $t) => $t->articles[72]['deleted'] = 1],
            'article unchecked'       => [fn(self $t) => $t->articles[72]['import_unchecked'] = 1],
            'creator switched off'    => [fn(self $t) => $t->accounts[28] = false],
            'article handed over'     => [fn(self $t) => $t->articles[72]['user_id'] = 50],
            'another guest address'   => [fn(self $t) => $t->external[1]['email'] = 'someone@else.org'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('accessEnds')]
    public function testAccessClosesOnTheNextRequest(\Closure $change): void
    {
        $this->asGuest();
        $this->assertSame(200, $this->read('article', '72')['status']);

        $change($this);

        $this->assertClosed($this->read('article', '72'));
    }

    /** @return array<string, array{\Closure}> */
    public static function folderAccessEnds(): array
    {
        return [
            'article taken out'   => [fn(self $t) => $t->filed[5] = []],
            'folder deleted'      => [fn(self $t) => $t->folders[5]['deleted'] = 1],
            'folder made shelf'   => [fn(self $t) => $t->folders[5]['is_private'] = 0],
            'folder handed over'  => [fn(self $t) => $t->folders[5]['user_id'] = 50],
            'creator switched off' => [fn(self $t) => $t->accounts[28] = false],
            'share revoked'       => [fn(self $t) => $t->external[2]['revoked_at'] = date('Y-m-d H:i:s')],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('folderAccessEnds')]
    public function testFolderAccessClosesOnTheNextRequest(\Closure $change): void
    {
        unset($this->external[1]);
        $this->folder(5);
        $this->article(80, ['title' => 'Agenda']);
        $this->filed = [5 => [80]];
        $this->share(2, 'category', 5, self::FOLDER_TOKEN);
        $this->asGuest();
        $this->assertSame(200, $this->read('article', '80')['status']);

        $change($this);

        $this->assertClosed($this->read('article', '80'));
    }

    /**
     * A public article an admin shared outside: good while they hold the
     * role and it stays public; either change closes it.
     */
    public function testAnAdminsShareOfAPublicArticleLastsWhileTheyMayManageIt(): void
    {
        $this->article(72, ['user_id' => 50, 'is_private' => 0]);
        $this->external[1]['created_by'] = 40;
        $this->admins = [40];
        $this->asGuest();

        $this->assertSame(200, $this->read('article', '72')['status']);
        $this->assertStringContainsString('Shared by Ada Admin', $this->last()['body']);

        $this->admins = [];
        $this->assertClosed($this->read('article', '72'));

        $this->admins = [40];
        $this->articles[72]['is_private'] = 1;
        $this->assertClosed($this->read('article', '72'));
    }

    public function testAGuestOfAnotherModuleIsNobodyHere(): void
    {
        Guest::start('conference_attendee', 1, ['email' => 'guest@partner.org']);

        $this->assertClosed($this->read('article', '72'));
    }

    public function testTheOriginalIsServedToAGuestWhoMayReadTheArticle(): void
    {
        $root = sys_get_temp_dir() . '/krepo-guest-' . bin2hex(random_bytes(4));
        mkdir($root . '/assets/uploads/krepo', 0777, true);
        file_put_contents($root . '/assets/uploads/krepo/notes.pdf', '%PDF-1.4 test');
        try {
            $this->article(72, [
                'imported_from' => 'notes.pdf',
                'content'       => '<p><a href="/assets/uploads/krepo/notes.pdf">Original: notes.pdf</a></p><p>Body</p>',
            ]);
            $this->asGuest();

            $page = $this->door(['article', '72']);
            $page->core->app_root = $root;
            $page->view();
            $this->assertStringContainsString('<a href="/shared/original/72">Download the original</a>', $this->last()['body']);

            $repo = $this->door(['original', '72']);
            $repo->core->app_root = $root;
            $repo->view();
            $r = $this->last();

            $this->assertSame(realpath($root . '/assets/uploads/krepo/notes.pdf'), $r['file']);
            $this->assertContains('Content-Type: application/pdf', $r['headers']);
            $this->assertContains('Content-Disposition: inline; filename="notes.pdf"', $r['headers']);
            foreach (KnowledgeRepo::OUTSIDER_HEADERS as $h) {
                $this->assertContains($h, $r['headers']);
            }
            $this->assertCount(1, array_filter($this->db->callsTo('insert'), fn($c) => str_contains($c['query'], 'mdsg_krepo_external_log')));

            //revoked: the file is not sent
            $this->external[1]['revoked_at'] = date('Y-m-d H:i:s');
            $again = $this->door(['original', '72']);
            $again->core->app_root = $root;
            $again->view();
            $this->assertNull($this->last()['file']);
            $this->assertClosed($this->last(), 'Nothing here.');
        } finally {
            @unlink($root . '/assets/uploads/krepo/notes.pdf');
            @rmdir($root . '/assets/uploads/krepo');
            @rmdir($root . '/assets/uploads');
            @rmdir($root . '/assets');
            @rmdir($root);
        }
    }

    /* ------------------------------------------------------- the public page */

    public function testEveryOutsideAnswerSendsTheOutsiderHeaders(): void
    {
        $this->read('guest');
        $this->sign_in(self::TOKEN);
        $this->sign_in('nope-nope-nope-nope-nope-nope-nope-nope-nop');
        $this->read('article', '72');
        $this->read('index');
        $this->read('signout');

        $this->assertCount(6, $this->sent);
        foreach ($this->sent as $response) {
            foreach (KnowledgeRepo::OUTSIDER_HEADERS as $h) {
                $this->assertContains($h, $response['headers']);
            }
        }
    }

    /** @return array<string, array{list<string>}> */
    public static function staffAddresses(): array
    {
        return [
            'the page itself'  => [[]],
            'the shelf'        => [['index']],
            'an article'       => [['view', '72']],
            'the staff reader' => [['72']],
            'the Word file'    => [['docx', '72']],
            'the PDF'          => [['pdf', '72']],
            'the editor'       => [['write']],
            'folders'          => [['categories']],
            'delete'           => [['delete', '72']],
            'a long guest'     => [['guest', 'x']],
            'article no id'    => [['article']],
            'article, not id'  => [['article', 'x72']],
            'original no id'   => [['original']],
            'shared'           => [['shared', 'article', '72']],
            'path'             => [['path']],
        ];
    }

    /** Signed in as staff AND as the guest: on the public page, still only the door. */
    #[\PHPUnit\Framework\Attributes\DataProvider('staffAddresses')]
    public function testAStaffRouteOnThePublicPageIsTheClosedPage(array $url): void
    {
        $this->asGuest();
        $this->door($url, 39, 28)->view();

        $this->assertClosed($this->last());
        $this->assertSame([], $this->writes());
    }

    public function testTheOutsideRoutesAreClosedOffThePublicPage(): void
    {
        $this->asGuest();

        foreach (['rout_guest', 'rout_shared', 'rout_guest_signout', 'rout_original'] as $route) {
            $this->sent = [];
            $out = $this->door(['article', '72'], 3)->{$route}();
            if ($route === 'rout_original') {
                $this->assertSame('<p>Sign in to use the Knowledge Repo.</p>', $out);
                continue;
            }
            $this->assertClosed($this->last());
        }
        $this->assertTrue(Guest::is_active(), 'signout on the staff page did nothing');
    }

    public function testAnUnknownPageGetsTheClosedDoor(): void
    {
        $this->asGuest();
        $this->door(['index'], 12345, 28)->view();

        $this->assertClosed($this->last());
    }

    public function testNoStaffSessionMeansNoStaffRouteAnywhere(): void
    {
        //off the public page too: a direct call with nobody signed in is refused
        foreach (['rout_index', 'rout_article', 'rout_docx', 'rout_pdf', 'rout_write', 'rout_delete', 'rout_categories', 'rout_editcategory', 'rout_deletecategory'] as $route) {
            $repo = $this->door(['x', '72'], 3);
            $this->assertSame('<p>Sign in to use the Knowledge Repo.</p>', $repo->{$route}(), $route);
        }
    }
}
