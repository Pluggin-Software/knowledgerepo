<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use Tests\Support\Paths;
use estuaries\Guest;
use estuaries\Secrets;
use estuaries_modules\KnowledgeRepo\KnowledgeRepo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use estuaries_modules\KnowledgeRepo\Tests\Support\KnowledgeRepoGuestHarness;

/**
 * The outside door's link entrance (3.17.0): anyone with an open link,
 * /shared/link#k=TOKEN, reads what it opens on the public page, and nothing
 * else. A link visitor is anonymous: the session holds the ids of the links
 * that let it in and when, never the token and never a Guest identity, and
 * every read asks the database again.
 *
 * Tokens here are made-up constants; even so no assertion prints one on
 * failure (assertTrue with a message, never assertStringContainsString on a
 * page holding it).
 */
final class LinkDoorTest extends TestCase
{
    use KnowledgeRepoGuestHarness;

    private const TOKEN        = 'Lk_abcdefghijklmnopqrstuvwxyz0123456789ABCD';
    private const FOLDER_TOKEN = 'Lf_abcdefghijklmnopqrstuvwxyz0123456789ABCD';
    private const PW_TOKEN     = 'Lp_abcdefghijklmnopqrstuvwxyz0123456789ABCD';
    private const GUEST_TOKEN  = 'Tk_abcdefghijklmnopqrstuvwxyz0123456789ABCD';
    private const PASSWORD     = 'zz-right-horse';

    protected function setUp(): void
    {
        $this->setUpGuestDoor();
        //estuaries\Guest starts PHP's session on first use, which in the CLI
        //swaps $_SESSION for the stored (empty) one: start it now, before a
        //test puts a link session in it
        Guest::current();
        $this->admins = [28];
        $this->article(72);
        $this->link(5, 'article', 72, self::TOKEN);
    }

    protected function tearDown(): void
    {
        $this->tearDownGuestDoor();
        if ($this->config_root !== null) {
            @unlink($this->config_root . '/config/' . Secrets::KEY_FILE);
            @rmdir($this->config_root . '/config');
            @rmdir($this->config_root);
        }
    }

    /* -------------------------------------------------------------- helpers */

    /** A session a link let in, $ago seconds ago. */
    private function asLinkVisitor(int $id = 5, int $ago = 0): void
    {
        $_SESSION[KnowledgeRepo::LINK_SESSION_KEY] = [$id => time() - $ago];
    }

    private function read(string ...$url): array
    {
        $this->door($url)->view();

        return $this->last();
    }

    /** The landing page's post, as PostRouter builds the module: no page. */
    private function open(string $token): array
    {
        $this->door([], 0)->link_open([], ['token' => $token]);

        return $this->last();
    }

    private function password(string $password): array
    {
        $this->door([], 0)->link_password([], ['password' => $password]);

        return $this->last();
    }

    private function withPassword(): void
    {
        $this->link(9, 'article', 72, self::PW_TOKEN, [
            'password_hash' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
        ]);
    }

    private function folderLink(): void
    {
        $this->folder(4);
        $this->filed[4] = [72];
        $this->link(6, 'category', 4, self::FOLDER_TOKEN);
    }

    private function assertClosed(array $response, string $words = 'Nothing here.'): void
    {
        $this->assertSame(404, $response['status']);
        $this->assertStringContainsString($words, $response['body']);
        $this->assertStringNotContainsString('Printer notes', $response['body']);
        $this->assertNull($response['file']);
    }

    /**
     * What this module keeps in the session: its krepo_ keys. (The test
     * double of Core and the templates add their own, csrf_token and CoreObj.)
     */
    private function krepoSession(): array
    {
        return array_filter($_SESSION, static fn($k) => str_starts_with((string) $k, 'krepo'), ARRAY_FILTER_USE_KEY);
    }

    /** No link let this session in. */
    private function assertNotLetIn(): void
    {
        $this->assertArrayNotHasKey(KnowledgeRepo::LINK_SESSION_KEY, $_SESSION);
        $this->assertFalse(Guest::is_active());
    }

    private function linkFloodRows(): array
    {
        return array_values(array_filter($this->flood->rows, fn(array $r) => $r['event'] === KnowledgeRepo::LINK_FLOOD_EVENT));
    }

    private function selectsOnExternal(): array
    {
        return array_values(array_filter($this->db->callsTo('select'), fn(array $c) => str_contains($c['query'], 'mdsg_krepo_external')));
    }

    /* ------------------------------------------------------------ landing */

    public function testTheLandingPagePostsAnEmptyTokenFieldToLinkOpen(): void
    {
        $r = $this->read('link');

        $this->assertSame(200, $r['status']);
        $this->assertStringContainsString('Opening the shared item', $r['body']);
        $this->assertStringContainsString('<noscript><p>Please turn on JavaScript to open this link.</p></noscript>', $r['body']);
        $this->assertMatchesRegularExpression('~<form method="post" action="/shared/link" id="krepo-link-open"~', $r['body']);
        $this->assertStringContainsString('name="usemethod" value="link_open"', $r['body']);
        $this->assertStringContainsString('name="useclass" value="estuaries_modules\KnowledgeRepo\KnowledgeRepo"', $r['body']);
        $this->assertStringContainsString('name="token" value=""', $r['body']);
        $this->assertMatchesRegularExpression('/name=[\'"]_token[\'"]/', $r['body'], 'the form carries the CSRF token');
        $this->assertStringNotContainsString('name="id"', $r['body']);
        $this->assertStringContainsString('/modules/KnowledgeRepo/assets/js/javascript.js', $r['body']);
        $this->assertSame([], $this->writes());
    }

    public function testTheLandingScriptClearsTheFragmentBeforeItPosts(): void
    {
        $js = file_get_contents(Paths::module('KnowledgeRepo') . '/assets/js/javascript.js');
        $at = strpos($js, "getElementById('krepo-link-open')");
        $this->assertNotFalse($at);
        $landing = substr($js, $at, 1000);

        $this->assertStringContainsString('k=([A-Za-z0-9_-]{20,128})', $landing);
        $this->assertLessThan(strpos($landing, 'form.submit()'), strpos($landing, 'history.replaceState'));
        $this->assertStringContainsString('form.elements.token.value', $landing);
        //before the staff half, which needs jQuery the outside page does not have
        $this->assertLessThan(strpos($js, 'if (window.jQuery) jQuery(function ($) {'), $at);
    }

    public function testTheLinkRouteIsOnlyTheBareAddress(): void
    {
        $this->assertClosed($this->read('link', 'x'));
        $this->assertClosed($this->read('link', '5'));
    }

    public function testTheLandingIsClosedOffThePublicPage(): void
    {
        $this->door(['link'], 3)->rout_link();

        $this->assertClosed($this->last());
    }

    /* ------------------------------------------------------------ opening */

    public function testAValidTokenOpensTheArticleAndTheSessionHoldsOnlyTheLinkId(): void
    {
        $before = time();
        $r = $this->open(self::TOKEN);

        $this->assertSame(303, $r['status']);
        $this->assertSame('/shared/article/72', $r['location']);
        $this->assertSame([KnowledgeRepo::LINK_SESSION_KEY], array_keys($this->krepoSession()));
        $this->assertSame([5], array_keys($_SESSION[KnowledgeRepo::LINK_SESSION_KEY]));
        $this->assertNull(Guest::current());
        $this->assertGreaterThanOrEqual($before, $_SESSION[KnowledgeRepo::LINK_SESSION_KEY][5]);
        $this->assertFalse(Guest::is_active(), 'a link visitor is anonymous, not a guest');
        $this->assertSame([], $this->flood->rows, 'a good opening is not a failure');
        $this->assertSame([], $this->writes(), 'opening writes nothing; the read logs the view');
    }

    public function testAFolderLinkOpensTheFolder(): void
    {
        $this->folderLink();

        $r = $this->open(self::FOLDER_TOKEN);

        $this->assertSame(303, $r['status']);
        $this->assertSame('/shared/folder/4', $r['location']);
        $this->assertSame([6], array_keys($_SESSION[KnowledgeRepo::LINK_SESSION_KEY]));
    }

    public function testASecondLinkJoinsTheFirst(): void
    {
        $this->folderLink();
        $this->open(self::TOKEN);
        $this->open(self::FOLDER_TOKEN);

        $this->assertSame([5, 6], array_keys($_SESSION[KnowledgeRepo::LINK_SESSION_KEY]));
    }

    /** @return array<string, array{\Closure, string}> */
    public static function badLinks(): array
    {
        return [
            'unknown token'          => [static function (self $t): void {}, 'nope-nope-nope-nope-nope-nope-nope-nope-nop'],
            'malformed token'        => [static function (self $t): void {}, 'has spaces and <tags> in it, so not a token'],
            'empty token'            => [static function (self $t): void {}, ''],
            'withdrawn'              => [static function (self $t): void { $t->external[5]['revoked_at'] = date('Y-m-d H:i:s'); }, self::TOKEN],
            'expired'                => [static function (self $t): void { $t->external[5]['expires_at'] = date('Y-m-d H:i:s', time() - 60); }, self::TOKEN],
            'a guest invitation'     => [static function (self $t): void { $t->share(7, 'article', 72, self::GUEST_TOKEN); }, self::GUEST_TOKEN],
            'article deleted'        => [static function (self $t): void { $t->articles[72]['deleted'] = 1; }, self::TOKEN],
            'article unchecked'      => [static function (self $t): void { $t->articles[72]['import_unchecked'] = 1; }, self::TOKEN],
            'creator not an admin'   => [static function (self $t): void { $t->admins = []; }, self::TOKEN],
            'creator switched off'   => [static function (self $t): void { $t->accounts[28] = false; }, self::TOKEN],
            'creator lost the article' => [static function (self $t): void { $t->articles[72]['user_id'] = 40; }, self::TOKEN],
        ];
    }

    #[DataProvider('badLinks')]
    public function testALinkThatOpensNothingIsClosedAndCounted(\Closure $break, string $token): void
    {
        $break($this);

        $r = $this->open($token);

        $this->assertClosed($r, KnowledgeRepo::LINK_CLOSED);
        $this->assertNotLetIn();
        $this->assertCount(1, $this->flood->rows);
        $this->assertSame([KnowledgeRepo::LINK_FLOOD_EVENT, '198.51.100.7'], [$this->flood->rows[0]['event'], $this->flood->rows[0]['identifier']]);
        $this->assertSame(900, $this->flood->rows[0]['expires'] - $this->flood->rows[0]['created']);
    }

    public function testTheEleventhFailureIsRefusedBeforeAnyLookup(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->assertClosed($this->open('wrong-' . $i . '-xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx'), KnowledgeRepo::LINK_CLOSED);
        }

        //even the right token, now: the address is refused before it is looked at
        $r = $this->open(self::TOKEN);

        $this->assertSame(429, $r['status']);
        $this->assertStringContainsString('Too many tries', $r['body']);
        $this->assertNotLetIn();
        $this->assertSame([], $this->selectsOnExternal());

        //the window lapses and the right token works again
        $this->flood->time += 901;
        $this->assertSame(303, $this->open(self::TOKEN)['status']);
    }

    public function testAGuestsInvitationFailuresAndALinksAreCountedApart(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->sign_in('wrong-' . $i . '-xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx');
        }

        $this->assertSame(303, $this->open(self::TOKEN)['status']);
    }

    /* ----------------------------------------------------------- password */

    public function testAPasswordLinkShowsItsFormAndLetsNobodyInYet(): void
    {
        $this->withPassword();

        $r = $this->open(self::PW_TOKEN);

        $this->assertSame(200, $r['status']);
        $this->assertStringContainsString('This link needs a password', $r['body']);
        $this->assertMatchesRegularExpression('~<form method="post" action="/shared/link"~', $r['body']);
        $this->assertStringContainsString('name="usemethod" value="link_password"', $r['body']);
        $this->assertMatchesRegularExpression('/name=[\'"]_token[\'"]/', $r['body']);
        $this->assertStringContainsString('type="password" id="krepo-link-password" name="password"', $r['body']);
        $this->assertStringNotContainsString('Printer notes', $r['body']);
        //the form names no link: the session holds the one it is for
        preg_match_all('/<input[^>]*type="hidden"[^>]*name="([^"]+)"/', $r['body'], $m);
        $this->assertEqualsCanonicalizing(['useclass', 'usemethod'], array_values(array_diff($m[1], ['_token'])));
        $this->assertSame([KnowledgeRepo::LINK_PENDING_KEY => 9], $this->krepoSession());
        $this->assertSame([], $this->flood->rows);
    }

    public function testAWrongPasswordIsRefusedAndCountedForTheAddressAndTheLink(): void
    {
        $this->withPassword();
        $this->open(self::PW_TOKEN);

        $r = $this->password('not the password');

        $this->assertSame(200, $r['status']);
        $this->assertStringContainsString('That password isn’t right.', $r['body']);
        $this->assertStringContainsString('name="usemethod" value="link_password"', $r['body']);
        $this->assertStringNotContainsString('Printer notes', $r['body']);
        $this->assertNotLetIn();
        $this->assertSame(9, $_SESSION[KnowledgeRepo::LINK_PENDING_KEY], 'still waiting on the same link');
        $this->assertEqualsCanonicalizing(
            [[KnowledgeRepo::LINK_FLOOD_EVENT, '198.51.100.7'], [KnowledgeRepo::LINK_PW_FLOOD_EVENT, '9']],
            array_map(fn(array $r) => [$r['event'], $r['identifier']], $this->flood->rows)
        );
    }

    public function testTheRightPasswordOpensAndForgetsTheWait(): void
    {
        $this->withPassword();
        $this->open(self::PW_TOKEN);

        $r = $this->password(self::PASSWORD);

        $this->assertSame(303, $r['status']);
        $this->assertSame('/shared/article/72', $r['location']);
        $this->assertSame([KnowledgeRepo::LINK_SESSION_KEY], array_keys($this->krepoSession()));
        $this->assertSame([9], array_keys($_SESSION[KnowledgeRepo::LINK_SESSION_KEY]));
        $this->assertSame([], $this->flood->rows);

        //and the reader lets it in
        $this->assertSame(200, $this->read('article', '72')['status']);
    }

    public function testAnOpenedPasswordLinkDoesNotAskAgainInTheSameSession(): void
    {
        $this->withPassword();
        $this->asLinkVisitor(9);

        $r = $this->open(self::PW_TOKEN);

        $this->assertSame(303, $r['status']);
        $this->assertArrayNotHasKey(KnowledgeRepo::LINK_PENDING_KEY, $_SESSION);
    }

    public function testTheSessionNeverHoldsTheTokenOrThePassword(): void
    {
        $this->withPassword();
        $this->open(self::PW_TOKEN);
        $this->password('not the password');
        $this->password(self::PASSWORD);
        $this->read('article', '72');

        $session = serialize($_SESSION);
        $this->assertFalse(str_contains($session, self::PW_TOKEN), 'the session holds the token');
        $this->assertFalse(str_contains($session, self::PASSWORD), 'the session holds the password');
        $this->assertFalse(str_contains($session, 'not the password'));
        $mine = $this->krepoSession();
        $this->assertSame([KnowledgeRepo::LINK_SESSION_KEY], array_keys($mine));
        array_walk_recursive($mine, fn($v, $k) => $this->assertTrue(is_int($v) && is_int($k), 'the session holds link ids and times only'));
        $this->assertNull(Guest::current(), 'and no guest identity');
        foreach ($this->sent as $response) {
            $this->assertFalse(str_contains(serialize($response), self::PW_TOKEN), 'a response carries the token');
            $this->assertFalse(str_contains(serialize($response), self::PASSWORD), 'a response carries the password');
        }
        $this->assertFalse(str_contains(serialize($this->flood->rows), self::PW_TOKEN));
    }

    public function testTheTokenIsLookedUpByItsHashAndNeverSentToTheDatabase(): void
    {
        $this->open(self::TOKEN);

        $hashed = false;
        foreach (['select', 'insert', 'update', 'delete'] as $m) {
            foreach ($this->db->callsTo($m) as $call) {
                $this->assertFalse(str_contains($call['query'] . serialize($call['params']), self::TOKEN), 'the token reached the database');
                $hashed = $hashed || in_array(hash('sha256', self::TOKEN), $call['params'], true);
            }
        }
        $this->assertTrue($hashed, 'the lookup is by the hash');
        $this->assertFalse(str_contains((string) $this->last()['location'], self::TOKEN));
    }

    public function testThePasswordStepWithNothingWaitingIsClosedAndCounted(): void
    {
        $this->withPassword();

        $r = $this->password(self::PASSWORD);

        $this->assertClosed($r, KnowledgeRepo::LINK_CLOSED);
        $this->assertNotLetIn();
        $this->assertCount(1, $this->linkFloodRows());
    }

    public function testAWithdrawnLinkWaitingForItsPasswordIsClosed(): void
    {
        $this->withPassword();
        $this->open(self::PW_TOKEN);
        $this->external[9]['revoked_at'] = date('Y-m-d H:i:s');

        $r = $this->password(self::PASSWORD);

        $this->assertClosed($r, KnowledgeRepo::LINK_CLOSED);
        $this->assertNotLetIn();
        $this->assertArrayNotHasKey(KnowledgeRepo::LINK_PENDING_KEY, $_SESSION);
    }

    public function testTenWrongPasswordsLockTheLinkFromEveryAddress(): void
    {
        $this->withPassword();

        for ($i = 0; $i < 10; $i++) {
            $_SERVER['REMOTE_ADDR'] = '203.0.113.' . ($i + 1);
            $this->open(self::PW_TOKEN);
            $this->assertStringContainsString('isn’t right', $this->password('wrong ' . $i)['body']);
        }

        //a new address, the right password: the link itself is resting
        $_SERVER['REMOTE_ADDR'] = '192.0.2.50';
        $this->open(self::PW_TOKEN);
        $r = $this->password(self::PASSWORD);

        $this->assertSame(429, $r['status']);
        $this->assertStringContainsString('Too many wrong passwords for this link', $r['body']);
        $this->assertNotLetIn();

        $this->flood->time += 901;
        $this->assertSame(303, $this->password(self::PASSWORD)['status']);
    }

    public function testWrongPasswordsCountTowardTheAddressLimitToo(): void
    {
        $this->withPassword();
        $this->open(self::PW_TOKEN);
        for ($i = 0; $i < 10; $i++) {
            $this->password('wrong ' . $i);
        }

        $r = $this->password(self::PASSWORD);
        $this->assertSame(429, $r['status']);
        $this->assertStringContainsString('Too many tries', $r['body']);

        //and the address is now refused a token, before it is looked up
        $this->assertSame(429, $this->open(self::TOKEN)['status']);
        $this->assertSame([], $this->selectsOnExternal());
    }

    public function testAnOverlongPasswordIsWrongWithoutBeingChecked(): void
    {
        $this->withPassword();
        $this->open(self::PW_TOKEN);

        $r = $this->password(str_repeat('x', 5000));

        $this->assertStringContainsString('isn’t right', $r['body']);
        $this->assertNotLetIn();
    }

    /* ------------------------------------------------------------- reading */

    public function testALinkVisitorReadsTheArticleSharedPublicly(): void
    {
        $this->asLinkVisitor();
        $r = $this->read('article', '72');
        $html = $r['body'];

        $this->assertSame(200, $r['status']);
        $this->assertStringContainsString('<h1 class="krepo-outside-title">Printer notes</h1>', $html);
        $this->assertStringContainsString('<p>Use the <strong>back</strong> tray.</p>', $html);
        $this->assertStringContainsString('Shared publicly by Kevin Bruce', $html);
        $this->assertStringContainsString('<a class="krepo-outside-signout" href="/shared/signout">Close</a>', $html);
        $this->assertStringNotContainsString('Sign out', $html, 'an anonymous visitor has nothing to sign out of');
        $this->assertStringNotContainsString('ZZ-SECRET-ZZ', $html);
        foreach (KnowledgeRepo::OUTSIDER_HEADERS as $h) {
            $this->assertContains($h, $r['headers']);
        }

        //the view is logged against the link
        $logs = array_values(array_filter($this->db->callsTo('insert'), fn(array $c) => str_contains($c['query'], 'mdsg_krepo_external_log')));
        $this->assertCount(1, $logs);
        $this->assertSame(5, $logs[0]['params']['id']);
        $this->assertSame(72, $logs[0]['params']['article']);
        $this->assertCount(1, $this->db->callsTo('update'));
        $this->assertSame(5, $this->db->callsTo('update')[0]['params']['id']);
    }

    public function testTheVisitorCopiesTheLinkTheyCameBy(): void
    {
        $this->config_root = sys_get_temp_dir() . '/krepo_linkdoor_' . bin2hex(random_bytes(4));
        mkdir($this->config_root . '/config', 0700, true);
        $this->external[5]['token_sealed'] = Secrets::encrypt_with(self::TOKEN, (string) Secrets::key($this->config_root));
        $this->asLinkVisitor();

        $html = $this->read('article', '72')['body'];

        $this->assertTrue(str_contains($html, 'class="krepo-outside-copy" data-url="https://site.test/shared/link#k=' . self::TOKEN . '"'), 'no Copy public link holding the link');
        $this->assertSame(1, substr_count($html, self::TOKEN), 'the token appears once');
        $this->assertStringContainsString('Copy public link', $html);
        $this->assertStringContainsString('/modules/KnowledgeRepo/assets/js/javascript.js', $html, 'the copy button needs the script');

        //a withdrawn link: no copy (and no page)
        $this->external[5]['revoked_at'] = date('Y-m-d H:i:s');
        $this->assertClosed($this->read('article', '72'));
    }

    public function testAVisitorWhoseLinkWasReplacedIsClosed(): void
    {
        //"Make a new link": the old one is withdrawn, the new one never reached this session
        $this->external[5]['revoked_at'] = date('Y-m-d H:i:s');
        $this->link(11, 'article', 72, 'Ln_abcdefghijklmnopqrstuvwxyz0123456789ABCD');
        $this->asLinkVisitor(5);

        $this->assertClosed($this->read('article', '72'));
    }

    public function testAGuestGetsNoCopyButtonAndSignsOut(): void
    {
        $this->share(1, 'article', 72, self::GUEST_TOKEN);
        Guest::start(KnowledgeRepo::GUEST_TYPE, 1, ['email' => 'guest@partner.org', 'label' => 'guest@partner.org']);

        $html = $this->read('article', '72')['body'];

        $this->assertStringContainsString('Shared by Kevin Bruce', $html);
        $this->assertStringNotContainsString('Shared publicly', $html);
        $this->assertStringContainsString('>Sign out</a>', $html);
        $this->assertStringNotContainsString('krepo-outside-copy', $html);
    }

    public function testAFolderLinkListsTheFolderAndOpensWhatIsInItNow(): void
    {
        $this->folderLink();
        $this->article(73, ['title' => 'Budget memo']);
        $this->filed[4] = [72, 73];
        $this->asLinkVisitor(6);

        $r = $this->read('folder', '4');
        $this->assertSame(200, $r['status']);
        $this->assertStringContainsString('Board papers', $r['body']);
        $this->assertStringContainsString('<a href="/shared/article/72">Printer notes</a>', $r['body']);
        $this->assertStringContainsString('<a href="/shared/article/73">Budget memo</a>', $r['body']);
        $this->assertStringContainsString('Shared publicly by Kevin Bruce', $r['body']);
        $this->assertStringContainsString('>Close</a>', $r['body']);

        $this->assertSame(200, $this->read('article', '73')['status']);

        //moved out: closed on the next request
        $this->filed[4] = [72];
        $this->assertClosed($this->read('article', '73'));
    }

    public function testALinkReadsNothingElse(): void
    {
        $this->asLinkVisitor();
        $this->article(73, ['title' => 'Another']);
        $this->folder(4);
        $this->filed[4] = [72, 73];

        $this->assertClosed($this->read('article', '73'), 'Nothing here.');
        $this->assertClosed($this->read('folder', '4'), 'Nothing here.');
        $this->assertSame([], $this->writes());
    }

    public function testAFolderLinkDoesNotReachASubfolder(): void
    {
        $this->folderLink();
        $this->folder(8, ['title' => 'Inner', 'parent_id' => 4]);
        $this->article(74, ['title' => 'Deep']);
        $this->filed[8] = [74];
        $this->asLinkVisitor(6);

        $this->assertClosed($this->read('article', '74'));
        $this->assertClosed($this->read('folder', '8'));
    }

    /** @return array<string, array{\Closure}> */
    public static function accessEnds(): array
    {
        return [
            'withdrawn'            => [static function (self $t): void { $t->external[5]['revoked_at'] = date('Y-m-d H:i:s'); }],
            'expired'              => [static function (self $t): void { $t->external[5]['expires_at'] = date('Y-m-d H:i:s', time() - 1); }],
            'article deleted'      => [static function (self $t): void { $t->articles[72]['deleted'] = 1; }],
            'unchecked import'     => [static function (self $t): void { $t->articles[72]['import_unchecked'] = 1; }],
            'creator not an admin' => [static function (self $t): void { $t->admins = []; }],
            'creator switched off' => [static function (self $t): void { $t->accounts[28] = false; }],
            'creator handed it on' => [static function (self $t): void { $t->articles[72]['user_id'] = 40; }],
            'session over 12 hours' => [static function (self $t): void { $_SESSION[KnowledgeRepo::LINK_SESSION_KEY][5] = time() - 12 * 3600 - 1; }],
            'a guest of the link'  => [static function (self $t): void { $t->external[5]['kind'] = 'guest'; }],
        ];
    }

    #[DataProvider('accessEnds')]
    public function testAccessClosesOnTheNextRequest(\Closure $change): void
    {
        $this->asLinkVisitor();
        $this->assertSame(200, $this->read('article', '72')['status']);

        $change($this);
        $this->sent = [];

        $this->assertClosed($this->read('article', '72'));
        $this->assertSame([], $this->writes(), 'nothing is logged for a closed read');
    }

    /** @return array<string, array{\Closure}> */
    public static function folderAccessEnds(): array
    {
        return [
            'withdrawn'            => [static function (self $t): void { $t->external[6]['revoked_at'] = date('Y-m-d H:i:s'); }],
            'folder deleted'       => [static function (self $t): void { $t->folders[4]['deleted'] = 1; }],
            'folder made shelf'    => [static function (self $t): void { $t->folders[4]['is_private'] = 0; }],
            'creator not an admin' => [static function (self $t): void { $t->admins = []; }],
            'folder handed on'     => [static function (self $t): void { $t->folders[4]['user_id'] = 40; }],
        ];
    }

    #[DataProvider('folderAccessEnds')]
    public function testFolderAccessClosesOnTheNextRequest(\Closure $change): void
    {
        $this->folderLink();
        $this->asLinkVisitor(6);
        $this->assertSame(200, $this->read('folder', '4')['status']);
        $this->assertSame(200, $this->read('article', '72')['status']);

        $change($this);

        $this->assertClosed($this->read('folder', '4'));
        $this->assertClosed($this->read('article', '72'));
    }

    public function testAStaleSessionEntryIsDroppedFromTheSession(): void
    {
        $_SESSION[KnowledgeRepo::LINK_SESSION_KEY] = [5 => time() - 13 * 3600, 'x' => 'y', 6 => 'soon'];

        $this->assertClosed($this->read('article', '72'));
        $this->assertArrayNotHasKey(KnowledgeRepo::LINK_SESSION_KEY, $_SESSION);
    }

    public function testCloseForgetsTheLink(): void
    {
        $this->asLinkVisitor();
        $_SESSION['user'] = ['user_id' => 28];

        $r = $this->read('signout');

        $this->assertSame(200, $r['status']);
        $this->assertStringContainsString('You’ve closed the shared item.', $r['body']);
        $this->assertArrayNotHasKey(KnowledgeRepo::LINK_SESSION_KEY, $_SESSION);
        $this->assertSame(['user_id' => 28], $_SESSION['user'], 'a staff sign-in is left alone');
        $this->assertClosed($this->read('article', '72'));
    }

    public function testTheOriginalIsServedToALinkVisitorWhoMayReadTheArticle(): void
    {
        $root = sys_get_temp_dir() . '/krepo-link-' . bin2hex(random_bytes(4));
        mkdir($root . '/assets/uploads/krepo', 0777, true);
        file_put_contents($root . '/assets/uploads/krepo/notes.pdf', '%PDF-1.4 test');
        try {
            $this->article(72, [
                'imported_from' => 'notes.pdf',
                'content'       => '<p><a href="/assets/uploads/krepo/notes.pdf">Original: notes.pdf</a></p><p>Body</p>',
            ]);
            $this->asLinkVisitor();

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
            foreach (KnowledgeRepo::OUTSIDER_HEADERS as $h) {
                $this->assertContains($h, $r['headers']);
            }
            $logs = array_values(array_filter($this->db->callsTo('insert'), fn($c) => str_contains($c['query'], 'mdsg_krepo_external_log')));
            $this->assertCount(1, $logs);
            $this->assertSame(5, $logs[0]['params']['id']);

            //another article's original: closed
            $this->article(73, ['imported_from' => 'notes.pdf', 'content' => $this->articles[72]['content']]);
            $other = $this->door(['original', '73']);
            $other->core->app_root = $root;
            $other->view();
            $this->assertClosed($this->last());

            //withdrawn: the file is not sent
            $this->external[5]['revoked_at'] = date('Y-m-d H:i:s');
            $again = $this->door(['original', '72']);
            $again->core->app_root = $root;
            $again->view();
            $this->assertClosed($this->last());
        } finally {
            @unlink($root . '/assets/uploads/krepo/notes.pdf');
            @rmdir($root . '/assets/uploads/krepo');
            @rmdir($root . '/assets/uploads');
            @rmdir($root . '/assets');
            @rmdir($root);
        }
    }

    public function testNoLinkSessionMeansNoReading(): void
    {
        $this->assertClosed($this->read('article', '72'));
        $this->assertClosed($this->read('original', '72'));
    }

    public function testAPendingPasswordLetsNothingBeRead(): void
    {
        $this->withPassword();
        $this->open(self::PW_TOKEN);

        $this->assertClosed($this->read('article', '72'));
    }

    /** Signed in as staff with a link session: on the public page, still only the door. */
    public function testAStaffRouteOnThePublicPageIsClosedToALinkVisitor(): void
    {
        $this->asLinkVisitor();

        foreach ([[], ['index'], ['view', '72'], ['72'], ['docx', '72'], ['write'], ['categories'], ['link', 'x']] as $url) {
            $this->door($url, 39, 28)->view();
            $this->assertClosed($this->last());
        }
        $this->assertSame([], $this->writes());
    }

    public function testTheReaderIsClosedOffThePublicPage(): void
    {
        $this->asLinkVisitor();

        $this->door(['article', '72'], 3)->rout_shared();
        $this->assertClosed($this->last());
    }

    /* ------------------------------------------------------------ headers */

    public function testEveryLinkAnswerSendsTheOutsiderHeaders(): void
    {
        $this->withPassword();
        $this->read('link');                          //landing
        $this->open('nope-nope-nope-nope-nope-nope-nope-nope-nop'); //closed
        $this->open(self::PW_TOKEN);                  //password form
        $this->password('wrong');                     //password form again
        $this->password(self::PASSWORD);              //redirect
        $this->read('article', '72');                 //reader
        $this->read('signout');                       //closed by Close
        for ($i = 0; $i < 10; $i++) {
            $this->open('nope-' . $i . '-nope-nope-nope-nope-nope-nope-nop');
        }                                             //429

        $this->assertSame(429, $this->last()['status']);
        foreach ($this->sent as $response) {
            foreach (KnowledgeRepo::OUTSIDER_HEADERS as $h) {
                $this->assertContains($h, $response['headers']);
            }
        }
    }
}
