<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use Tests\Support\Paths;
use estuaries\Core;
use estuaries\Tags;
use estuaries_modules\KnowledgeRepo\ExternalShares;
use estuaries_modules\KnowledgeRepo\KnowledgeRepo;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Tests\Support\FakeDB;
use Tests\Support\MemoryFlood;

/**
 * Outside guests in the Share dialog (3.16.0): inviting, renewing and
 * withdrawing from submit_share(), and the guest rows ajax_share_dialog()
 * lists. ExternalShares is the real one, on a FakeDB; the invitation sender
 * is a recorder, so nothing reaches Mailer.
 */
final class ShareGuestsTest extends TestCase
{
    private FakeDB $db;

    /** @var array<int, array> article id => the row get_article() finds */
    private array $articles = [];

    /** @var array<int, array> folder id => the row get_category() finds */
    private array $folders = [];

    /** @var array<string, list<array>> "article:9" => mdsg_krepo_external rows guests_for() reads */
    private array $guests = [];

    /** @var string[] addresses an active account signs in with */
    private array $staff = [];

    /** @var list<array> page_url rows the public page lookup finds */
    private array $public_page = [['page_url' => '/shared']];

    /** @var list<array{email:string, subject:string, body:string, link:string, reply_to:?string}> */
    private array $sent = [];

    /** @var int[] accounts switched off: a share they made opens nothing */
    private array $inactive = [];

    private MemoryFlood $flood;

    private bool $mail_works = true;

    private array $saved_session = [];

    protected function setUp(): void
    {
        $this->saved_session = $_SESSION ?? [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->saved_session;
    }

    private function repo(int $me, array $roles = [3], bool $admin = false): KnowledgeRepo
    {
        $repo = (new ReflectionClass(KnowledgeRepo::class))->newInstanceWithoutConstructor();

        $this->db = new FakeDB();
        $this->db->tablesDefault(true);
        $this->db->tableExists('core_tags', false);

        $this->db->answerByQuery([
            'information_schema'                                 => ['c' => 1],
            'WHERE k.mdsg_krepo_id = :id AND'                    => fn(array $v) => $this->articles[$v['id']] ?? [],
            'ur.user_email AS email'                             => [],
            'WHERE c.mdsg_krepo_cats_id = :id AND c.deleted = 0' => fn(array $v) => $this->folders[$v['id']] ?? [],
            'WHERE ur.user_id = :owner'                          => ['user_email' => 'owner@example.org', 'name' => 'Olive Owner'],
            'FROM user_roles_lu rl'                              => [],
            'r.user_id <> :owner'                                => [],
            'FROM user_roles WHERE deleted = 0'                  => [],
            'LOWER(TRIM(user_email)) = :email'                   => fn(array $v) => in_array($v['email'], $this->staff, true) ? ['user_id' => 50] : [],
            "AND (roles IS NULL OR TRIM(roles) = '')"            => fn() => $this->public_page,
            'ORDER BY email, mdsg_krepo_external_id'             => fn(array $v) => $this->guests[$v['type'] . ':' . $v['target']] ?? [],
            //invite_guest(): nobody at this address has a share yet
            "WHERE kind = 'guest' AND target_type = :type AND target_id = :target AND email = :email" => [],
            'COUNT(*) AS c'                                      => ['c' => 0],
            //creator_may_manage(): the outside door's test of a share's creator
            'FROM user_registry WHERE user_id = :id AND active = 1' => fn(array $v) => in_array($v['id'], $this->inactive, true) ? [] : ['user_id' => $v['id']],
            'SELECT user_id, is_private, deleted FROM mdsg_krepo WHERE' => fn(array $v) => isset($this->articles[$v['id']]) ? $this->articles[$v['id']] + ['deleted' => 0] : [],
            'SELECT user_id, is_private, deleted FROM mdsg_krepo_cats WHERE' => fn(array $v) => isset($this->folders[$v['id']]) ? $this->folders[$v['id']] + ['deleted' => 0] : [],
        ]);

        $core = $this->createStub(Core::class);
        $core->full_base_web_url = 'https://site.test';
        $core->site    = ['core_sites_id' => 3, 'site_name' => 'Example Intranet'];
        $core->session = ['user' => ['user_id' => $me, 'user_first' => 'Me', 'user_last' => 'Myself', 'user_email' => 'me@example.org'], 'user_roles' => $roles];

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
        (new ReflectionProperty(KnowledgeRepo::class, 'share_notifier'))->setValue($repo, function (): void {});
        (new ReflectionProperty(KnowledgeRepo::class, 'external_shares'))->setValue($repo, new ExternalShares($this->db));
        $this->flood ??= new MemoryFlood();
        (new ReflectionProperty(KnowledgeRepo::class, 'guest_flood'))->setValue($repo, $this->flood);

        $this->sent = [];
        (new ReflectionProperty(KnowledgeRepo::class, 'guest_inviter'))->setValue(
            $repo,
            function (string $email, string $subject, string $body, string $link, ?string $reply_to): bool {
                $this->sent[] = compact('email', 'subject', 'body', 'link', 'reply_to');

                return $this->mail_works;
            }
        );

        return $repo;
    }

    private static function article(int $id, int $owner, int $private = 1): array
    {
        return ['mdsg_krepo_id' => $id, 'user_id' => $owner, 'is_private' => $private, 'title' => 'Printer notes',
                'content' => '<p>x</p>', 'date_modified' => null, 'user_first' => 'Olive', 'user_last' => 'Owner',
                'categories' => []];
    }

    private function guest(int $id, string $email, int $expires_in, ?int $opened_ago = null, int $by = 7): array
    {
        return [
            'created_by'             => $by,
            'mdsg_krepo_external_id' => $id,
            'email'                  => $email,
            'expires_at'             => date('Y-m-d H:i:s', time() + $expires_in),
            'last_used_at'           => $opened_ago === null ? null : date('Y-m-d H:i:s', time() - $opened_ago),
            'revoked_at'             => null,
        ];
    }

    /** The format the dialog uses, for a moment $offset seconds from now. */
    private static function short(int $offset): string
    {
        $at = time() + $offset;

        return date(date('Y', $at) === date('Y') ? 'M j' : 'M j, Y', $at);
    }

    /** @return list<array> writes to the outside-share table */
    private function guestWrites(): array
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

    /* ------------------------------------------------------ who may */

    public function testANonManagerChangesNoGuests(): void
    {
        $repo = $this->repo(7);
        //7 can read it through an edit share, but it is 8's
        $this->articles[9] = self::article(9, 8);
        $this->guests['article:9'] = [$this->guest(5, 'pat@partner.org', 86400)];

        $out = $repo->submit_share([], $this->post([
            'guest_invite' => [['email' => 'new@partner.org', 'days' => 30]],
            'guest_revoke' => [5],
            'guest_renew'  => [5 => 30],
        ]));

        self::assertSame('<p class="krepo-share-refused">That is not yours to share.</p>', $out);
        self::assertSame([], $this->writes());
        self::assertSame([], $this->sent);
    }

    public function testSignedOutChangesNoGuests(): void
    {
        $repo = $this->repo(0, []);
        $this->articles[9] = self::article(9, 7);

        $out = $repo->submit_share([], $this->post(['guest_invite' => [['email' => 'new@partner.org', 'days' => 30]]]));

        self::assertStringStartsWith('<p class="krepo-share-refused">', $out);
        self::assertSame([], $this->db->calls);
        self::assertSame([], $this->sent);
    }

    /* ------------------------------------------------------ refusals */

    public function testAStaffAddressIsRefusedAndNothingIsSaved(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);
        $this->staff = ['sam@example.org'];

        $out = $repo->submit_share([], $this->post([
            'grant'        => ['user:12' => 'viewer'],
            'guest_invite' => [['email' => 'ok@partner.org', 'days' => 7], ['email' => 'Sam@Example.org ', 'days' => 30]],
        ]));

        self::assertStringContainsString('sam@example.org has an account — add them as a person.', $out);
        self::assertSame([], $this->writes(), 'not the grants, not the other invitation');
        self::assertSame([], $this->sent);
        //the refused address goes back in the box; the other stays pending
        self::assertMatchesRegularExpression('~name="guest_invite_email"[^>]*value="sam@example.org"~', $out);
        self::assertStringContainsString('name="guest_invite[0][email]" value="ok@partner.org"', $out);
        self::assertStringNotContainsString('value="sam@example.org">', $out);
    }

    public function testAnInvalidAddressIsRefused(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);

        $out = $repo->submit_share([], $this->post(['guest_invite' => [['email' => 'not-an-address', 'days' => 30]]]));

        self::assertStringContainsString('not-an-address is not an email address.', $out);
        self::assertSame([], $this->writes());
        self::assertSame([], $this->sent);
    }

    public function testTwentySixInvitationsAreRefused(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);

        $invites = [];
        for ($i = 1; $i <= 26; $i++) {
            $invites[] = ['email' => "g{$i}@partner.org", 'days' => 30];
        }

        $out = $repo->submit_share([], $this->post(['guest_invite' => $invites]));

        self::assertStringContainsString('Invite up to 25 people at a time.', $out);
        self::assertSame([], $this->writes());
        self::assertSame([], $this->sent);
    }

    public function testTwentyFiveInvitationsAreSent(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);

        $invites = [];
        for ($i = 1; $i <= 25; $i++) {
            $invites[] = ['email' => "g{$i}@partner.org", 'days' => 30];
        }

        self::assertSame('~reload', $repo->submit_share([], $this->post(['guest_invite' => $invites])));
        self::assertCount(25, $this->sent);
    }

    public function testWithNoPublicPageNothingIsInvited(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);
        $this->public_page = [];

        $out = $repo->submit_share([], $this->post(['guest_invite' => [['email' => 'pat@partner.org', 'days' => 30]]]));

        self::assertStringContainsString('not set up on this site yet', $out);
        self::assertSame([], $this->writes());
        self::assertSame([], $this->sent);
    }

    public function testAShelfFolderTakesNoGuests(): void
    {
        $repo = $this->repo(7, [3], true);
        $this->folders[4] = ['mdsg_krepo_cats_id' => 4, 'title' => 'Software', 'is_private' => 0, 'user_id' => null, 'is_system' => 0];

        $out = $repo->submit_share([], $this->post(['guest_invite' => [['email' => 'pat@partner.org', 'days' => 30]]], 'folder', 4));
        self::assertStringContainsString('Only a private folder or an article', $out);
        self::assertSame([], $this->guestWrites());

        $dialog = $repo->ajax_share_dialog([], ['target' => 'folder', 'target_id' => 4]);
        self::assertStringNotContainsString('guest_invite_email', $dialog);
    }

    /* ------------------------------------------------------ revoke / renew */

    public function testRevokeAndRenewOfAnotherTargetsRowAreIgnored(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);
        $this->guests['article:9']  = [$this->guest(5, 'pat@partner.org', 86400)];
        //6 is somebody else's share, on article 10
        $this->guests['article:10'] = [$this->guest(6, 'lee@partner.org', 86400)];

        $out = $repo->submit_share([], $this->post(['guest_revoke' => [6, 'x', ['6']], 'guest_renew' => [6 => 30]]));

        self::assertSame('~reload', $out);
        self::assertSame([], $this->guestWrites());
    }

    public function testRevokeWithdrawsTheTargetsOwnGuest(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);
        $this->guests['article:9'] = [$this->guest(5, 'pat@partner.org', 86400)];

        //a renew of the same row in the same save is dropped: it is going
        self::assertSame('~reload', $repo->submit_share([], $this->post(['guest_revoke' => ['5', 5], 'guest_renew' => [5 => 30]])));

        $w = $this->guestWrites();
        self::assertCount(1, $w);
        self::assertStringContainsString('SET revoked_at = :now, revoked_by = :by', $w[0]['query']);
        self::assertSame(5, $w[0]['params']['id']);
        self::assertSame(7, $w[0]['params']['by']);
    }

    public function testRenewMovesTheExpiryAndTakesTheShareOver(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);
        $this->guests['article:9'] = [$this->guest(5, 'pat@partner.org', -86400)];

        self::assertSame('~reload', $repo->submit_share([], $this->post(['guest_renew' => [5 => '90']])));

        $w = $this->guestWrites();
        self::assertCount(1, $w);
        self::assertStringContainsString('created_by = :by', $w[0]['query']);
        self::assertSame(7, $w[0]['params']['by']);
        self::assertSame(5, $w[0]['params']['id']);
        self::assertSame([], $this->sent, 'a renewal sends nothing: the guest keeps the link they have');
    }

    public function testABlankOrUnknownRenewPeriodChangesNothing(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);
        $this->guests['article:9'] = [$this->guest(5, 'pat@partner.org', 86400)];

        $repo->submit_share([], $this->post(['guest_renew' => [5 => '']]));
        $repo->submit_share([], $this->post(['guest_renew' => [5 => '3']]));

        self::assertSame([], $this->guestWrites());
    }

    /* ------------------------------------------------------ inviting */

    /**
     * The date the invitation promises is the row's expires_at, read back
     * after the save (3.16.0, Task 3), not a second sum of now + days.
     */
    public function testTheInvitationsDateIsReadBackFromTheRow(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);
        $stored = time() + 33 * 86400;
        $this->db->answerByQuery([
            'SELECT expires_at FROM mdsg_krepo_external WHERE mdsg_krepo_external_id = :id' => fn(array $v) => $v['id'] === 101
                ? ['expires_at' => date('Y-m-d H:i:s', $stored)] : [],
        ]);

        $repo->submit_share([], $this->post(['guest_invite' => [['email' => 'pat@partner.org', 'days' => '30']]]));

        self::assertCount(1, $this->sent);
        self::assertStringContainsString('It works until ' . date('F j, Y', $stored), $this->sent[0]['body']);
    }

    public function testAValidInviteIsSavedOnceAndEmailedOnceWithTheTokenInTheFragment(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);

        $out = $repo->submit_share([], $this->post([
            'note'         => "See <b>this</b>\nsecond line",
            'guest_invite' => [['email' => ' Pat@Partner.org ', 'days' => '90']],
        ]));

        self::assertSame('~reload', $out);

        $inserts = array_values(array_filter($this->guestWrites(), static fn($c) => $c['method'] === 'insert'));
        self::assertCount(1, $inserts, 'invite_guest once');
        self::assertSame('pat@partner.org', $inserts[0]['params']['email']);
        self::assertSame('article', $inserts[0]['params']['type']);
        self::assertSame(9, $inserts[0]['params']['target']);
        self::assertSame(7, $inserts[0]['params']['created_by']);

        self::assertCount(1, $this->sent, 'the sender once');
        $mail = $this->sent[0];
        self::assertSame('pat@partner.org', $mail['email']);
        self::assertSame('Me Myself shared “Printer notes” with you', $mail['subject']);

        //the link: the public page's guest route, the token only after #t=
        self::assertStringStartsWith('https://site.test/shared/guest#t=', $mail['link']);
        $token = substr($mail['link'], strlen('https://site.test/shared/guest#t='));
        self::assertMatchesRegularExpression('~^[A-Za-z0-9_-]{43}$~', $token);
        $parts = parse_url($mail['link']);
        self::assertSame('/shared/guest', $parts['path']);
        self::assertArrayNotHasKey('query', $parts);
        self::assertSame('t=' . $token, $parts['fragment']);
        self::assertSame(ExternalShares::hash($token), $inserts[0]['params']['token_hash']);

        //the token is in no statement and no bound value
        $flat = [];
        array_walk_recursive($this->db->calls, function ($v) use (&$flat) { $flat[] = (string) $v; });
        foreach ($flat as $v) {
            self::assertStringNotContainsString($token, $v);
        }

        $body = $mail['body'];
        self::assertStringContainsString('<strong>Me Myself</strong> has shared the article &ldquo;Printer notes&rdquo;', $body);
        self::assertStringContainsString('See &lt;b&gt;this&lt;/b&gt;<br />', $body);
        self::assertStringContainsString('This link is for you; it signs you in to read this one item.', $body);
        self::assertStringContainsString(date('F j, Y', time() + 90 * 86400), $body);
        self::assertStringContainsString('href="' . $mail['link'] . '"', $body);
    }

    public function testAnAddressTypedButNotAddedIsInvitedOnSave(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);

        $repo->submit_share([], $this->post([
            'guest_invite'       => [['email' => 'pat@partner.org', 'days' => 30]],
            'guest_invite_email' => 'PAT@partner.org',
            'guest_invite_days'  => '7',
        ]));
        self::assertCount(1, $this->sent, 'the same address once');

        $repo->submit_share([], $this->post(['guest_invite_email' => 'lee@partner.org', 'guest_invite_days' => '7']));
        self::assertCount(2, $this->sent);
        self::assertSame('lee@partner.org', $this->sent[1]['email']);
        self::assertStringContainsString(date('F j, Y', time() + 7 * 86400), $this->sent[1]['body']);
    }

    public function testAFolderInvitationNamesTheFolder(): void
    {
        $repo = $this->repo(7);
        $this->folders[4] = ['mdsg_krepo_cats_id' => 4, 'title' => 'Minutes', 'is_private' => 1, 'user_id' => 7, 'is_system' => 0];

        self::assertSame('~reload', $repo->submit_share([], $this->post(['guest_invite' => [['email' => 'pat@partner.org', 'days' => 30]]], 'folder', 4)));

        $insert = array_values(array_filter($this->guestWrites(), static fn($c) => $c['method'] === 'insert'))[0];
        self::assertSame('category', $insert['params']['type']);
        self::assertSame(4, $insert['params']['target']);

        self::assertStringContainsString('the folder &ldquo;Minutes&rdquo;', $this->sent[0]['body']);
        self::assertStringContainsString('Open the folder', $this->sent[0]['body']);
        self::assertStringStartsWith('https://site.test/shared/guest#t=', $this->sent[0]['link']);
    }

    public function testAnInvitationThatCannotBeEmailedIsSaidSo(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);
        $this->mail_works = false;

        $out = $repo->submit_share([], $this->post(['guest_invite' => [['email' => 'pat@partner.org', 'days' => 30]]]));

        self::assertStringContainsString('the invitation to pat@partner.org could not be emailed', $out);
    }

    /* ------------------------------------------------------ the dialog */

    public function testTheDialogListsGuestsWithExpiryAndLastOpened(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);
        $this->guests['article:9'] = [
            $this->guest(5, 'pat@partner.org', 20 * 86400, 2 * 86400),
            $this->guest(6, 'lee@partner.org', -3 * 86400),
        ];

        $out = $repo->ajax_share_dialog([], ['target' => 'article', 'target_id' => 9]);

        self::assertStringContainsString('Guest · view only · expires ' . self::short(20 * 86400) . ' · last opened ' . self::short(-2 * 86400), $out);
        self::assertStringContainsString('Guest · view only · expired ' . self::short(-3 * 86400) . ' · never opened', $out);
        self::assertStringContainsString('class="krepo-share-guest is-expired" data-guest-id="6"', $out);
        self::assertStringContainsString('name="guest_renew[5]"', $out);
        self::assertStringContainsString('<option value="365">Renew for 1 year</option>', $out);
        self::assertStringContainsString('data-guest-id="5" aria-label="Remove pat@partner.org"', $out);

        //the invite box: four periods, 30 days chosen
        self::assertStringContainsString('Invite someone outside Example Intranet', $out);
        self::assertStringContainsString('type="email" id="krepo-share-guest-email" name="guest_invite_email"', $out);
        self::assertMatchesRegularExpression('~<option value="30" selected>30 days</option>~', $out);
        self::assertSame(4, preg_match_all('~<option value="(7|30|90|365)"(?: selected)?>(7 days|30 days|90 days|1 year)</option>~', $out));
        self::assertSame(0, substr_count($out, 'class="krepo-share-row"'), 'a guest is not a grant row');
        self::assertSame([], $this->writes());
    }

    /** A site with no name set reads "this site", never MDSG (3.18.2). */
    public function testABlankSiteNameReadsThisSite(): void
    {
        $repo = $this->repo(7);
        $repo->core->site = ['core_sites_id' => 3, 'site_name' => ''];
        $this->articles[9] = self::article(9, 7);

        $out = $repo->ajax_share_dialog([], ['target' => 'article', 'target_id' => 9]);

        self::assertStringContainsString('Invite someone outside this site', $out);
    }

    /**
     * The subfolder note belongs with the folder's invite box only: a guest
     * folder share covers what is filed directly in it, never a subfolder,
     * and the article dialog has no folder to say that about.
     */
    public function testTheSubfolderNoteShowsOnlyOnAFolderTarget(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);
        $this->folders[4]  = ['mdsg_krepo_cats_id' => 4, 'title' => 'Minutes', 'is_private' => 1, 'user_id' => 7, 'is_system' => 0];

        $article_dialog = $repo->ajax_share_dialog([], ['target' => 'article', 'target_id' => 9]);
        $folder_dialog   = $repo->ajax_share_dialog([], ['target' => 'folder', 'target_id' => 4]);

        self::assertStringNotContainsString('not its subfolders', $article_dialog);
        self::assertStringContainsString(
            'Guests see the articles filed directly in this folder — not its subfolders. Share a subfolder separately if they need it.',
            $folder_dialog
        );
    }

    public function testAGuestAddressIsTextNotMarkup(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);
        $this->guests['article:9'] = [$this->guest(5, '"><script>x()</script>@partner.org', 86400)];

        $out = $repo->ajax_share_dialog([], ['target' => 'article', 'target_id' => 9]);

        self::assertStringNotContainsString('<script>x()', $out);
        self::assertStringContainsString('&lt;script&gt;x()', $out);
    }

    public function testWithoutTheTableNoGuestsAreOffered(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);
        $this->db->answerByQuery(['information_schema' => fn(array $v) => ['c' => $v['tbl'] === 'mdsg_krepo_external' ? 0 : 1]]);

        $out = $repo->ajax_share_dialog([], ['target' => 'article', 'target_id' => 9]);

        self::assertStringContainsString('class="krepo-share"', $out);
        self::assertStringNotContainsString('guest_invite_email', $out);
    }

    /* ------------------------------------------------------ final fix wave */

    /** $n invitations already sent by $by inside the day's window. */
    private function alreadySent(int $by, int $n): void
    {
        $this->flood ??= new MemoryFlood();
        $this->flood->time = time();
        for ($i = 0; $i < $n; $i++) {
            $this->flood->register(KnowledgeRepo::GUEST_INVITE_FLOOD_EVENT, (string) $by, KnowledgeRepo::GUEST_INVITE_FLOOD_WINDOW);
        }
    }

    public function testTheFiftyFirstInvitationOfTheDayIsRefusedWithNothingWrittenOrSent(): void
    {
        $this->alreadySent(7, 50);
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);

        $out = $repo->submit_share([], $this->post([
            'grant'        => ['user:12' => 'viewer'],
            'guest_invite' => [['email' => 'pat@partner.org', 'days' => 30]],
        ]));

        self::assertStringContainsString("You've sent a lot of invitations today — try again tomorrow, or ask an admin.", html_entity_decode($out, ENT_QUOTES));
        self::assertSame([], $this->writes(), 'not the grant, not the invitation');
        self::assertSame([], $this->sent);
        self::assertSame(50, $this->flood->count(KnowledgeRepo::GUEST_INVITE_FLOOD_EVENT, '7', KnowledgeRepo::GUEST_INVITE_FLOOD_WINDOW));
        //the invitation stays pending in the dialog
        self::assertStringContainsString('name="guest_invite[0][email]" value="pat@partner.org"', $out);
    }

    public function testASaveThatWouldCrossTheLimitIsRefusedWhole(): void
    {
        $this->alreadySent(7, 49);
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);

        $out = $repo->submit_share([], $this->post(['guest_invite' => [
            ['email' => 'pat@partner.org', 'days' => 30],
            ['email' => 'lee@partner.org', 'days' => 30],
        ]]));

        self::assertStringContainsString('invitations today', $out);
        self::assertSame([], $this->writes());
        self::assertSame([], $this->sent);
    }

    public function testTheFiftiethInvitationIsSentAndCounted(): void
    {
        $this->alreadySent(7, 49);
        //another sender's day is theirs
        $this->alreadySent(8, 50);
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);

        self::assertSame('~reload', $repo->submit_share([], $this->post(['guest_invite' => [['email' => 'pat@partner.org', 'days' => 30]]])));
        self::assertCount(1, $this->sent);
        self::assertSame(50, $this->flood->count(KnowledgeRepo::GUEST_INVITE_FLOOD_EVENT, '7', KnowledgeRepo::GUEST_INVITE_FLOOD_WINDOW));

        //a re-invite counts as well: the next one is the 51st
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);
        $out = $repo->submit_share([], $this->post(['guest_invite' => [['email' => 'pat@partner.org', 'days' => 30]]]));
        self::assertStringContainsString('invitations today', $out);
        self::assertSame([], $this->sent);
    }

    public function testEveryInvitationSentIsCountedAgainstItsSender(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);

        $repo->submit_share([], $this->post(['guest_invite' => [
            ['email' => 'pat@partner.org', 'days' => 30],
            ['email' => 'lee@partner.org', 'days' => 7],
        ]]));

        self::assertSame(2, $this->flood->count(KnowledgeRepo::GUEST_INVITE_FLOOD_EVENT, '7', KnowledgeRepo::GUEST_INVITE_FLOOD_WINDOW));
        self::assertSame(50, KnowledgeRepo::GUEST_INVITE_FLOOD_LIMIT);
        self::assertSame(86400, KnowledgeRepo::GUEST_INVITE_FLOOD_WINDOW);
        self::assertSame('krepo_guest_invite', KnowledgeRepo::GUEST_INVITE_FLOOD_EVENT);
    }

    public function testAReplyToTheInvitationGoesToTheSharer(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);

        $repo->submit_share([], $this->post(['guest_invite' => [['email' => 'pat@partner.org', 'days' => 30]]]));

        self::assertCount(1, $this->sent);
        self::assertSame('me@example.org', $this->sent[0]['reply_to']);
    }

    public function testWithNoAddressInTheSessionTheReplyToIsReadFromTheAccount(): void
    {
        $repo = $this->repo(7);
        $repo->core->session = ['user' => ['user_id' => 7, 'user_first' => 'Me', 'user_last' => 'Myself'], 'user_roles' => [3]];
        $this->articles[9] = self::article(9, 7);
        $this->db->answerByQuery(['SELECT user_email FROM user_registry WHERE user_id = :id' => fn(array $v) => $v['id'] === 7 ? ['user_email' => 'me.too@example.org'] : []]);

        $repo->submit_share([], $this->post(['guest_invite' => [['email' => 'pat@partner.org', 'days' => 30]]]));

        self::assertSame('me.too@example.org', $this->sent[0]['reply_to']);
    }

    public function testThePageCountsOnlyGuestSharesTheOutsideDoorHonors(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);
        $this->folders[4]  = ['mdsg_krepo_cats_id' => 4, 'title' => 'Minutes', 'is_private' => 1, 'user_id' => 7, 'is_system' => 0];
        $this->inactive    = [30];
        $this->db->answerByQuery(['SELECT e.email, e.target_type, e.target_id, e.created_by' => [
            ['email' => 'pat@partner.org', 'target_type' => 'article', 'target_id' => 9, 'created_by' => 7],
            //handed over: 8 made it, the article is 7's now
            ['email' => 'lee@partner.org', 'target_type' => 'article', 'target_id' => 9, 'created_by' => 8],
            //made by an account since switched off
            ['email' => 'kim@partner.org', 'target_type' => 'article', 'target_id' => 9, 'created_by' => 30],
            //through the private folder it is filed in, which 7 owns
            ['email' => 'ann@partner.org', 'target_type' => 'category', 'target_id' => 4, 'created_by' => 7],
        ]]);

        $count = (new \ReflectionMethod(KnowledgeRepo::class, 'outside_guest_count'))->invoke($repo, 9);

        self::assertSame(2, $count);
    }

    public function testAGuestShareWhoseCreatorLostTheArticleShowsInactive(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);
        $this->guests['article:9'] = [
            $this->guest(5, 'pat@partner.org', 20 * 86400),
            //made by 8 before the article was handed to 7
            $this->guest(6, 'lee@partner.org', 20 * 86400, null, 8),
        ];

        $out = $repo->ajax_share_dialog([], ['target' => 'article', 'target_id' => 9]);

        self::assertStringContainsString('Guest · view only · expires ' . self::short(20 * 86400), $out);
        self::assertStringContainsString('class="krepo-share-guest is-inactive" data-guest-id="6"', $out);
        self::assertStringContainsString('Guest · view only · inactive — renew to restore · never opened', $out);
        self::assertStringContainsString('class="krepo-share-guest" data-guest-id="5"', $out);

        //Renew takes the share over, so it opens again under 7
        self::assertSame('~reload', $repo->submit_share([], $this->post(['guest_renew' => [6 => '30']])));
        $w = $this->guestWrites();
        self::assertCount(1, $w);
        self::assertSame(7, $w[0]['params']['by']);
        self::assertSame(6, $w[0]['params']['id']);
    }

    public function testWithNoPublicPageTheDialogSaysNothingAboutGuests(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 7);
        $this->guests['article:9'] = [$this->guest(5, 'pat@partner.org', 86400)];
        $this->public_page = [];

        $out = $repo->ajax_share_dialog([], ['target' => 'article', 'target_id' => 9]);

        self::assertStringContainsString('class="krepo-share"', $out);
        self::assertStringNotContainsString('Invite someone outside Example Intranet', $out);
        self::assertStringNotContainsString('guest_invite_email', $out);
        self::assertStringNotContainsString('pat@partner.org', $out);
        self::assertStringNotContainsString('Guest ·', $out);
    }
}
