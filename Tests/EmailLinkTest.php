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
use ReflectionProperty;
use Tests\Support\FakeDB;

/**
 * Email link (3.15.0): a reader who is not a manager tells colleagues about a
 * public article, with an optional note. ajax_email_link_dialog() draws the
 * modal; share_article() sends it. It grants nothing, and a private article
 * is never sent.
 *
 * The sender seam ($link_sender) stands in for CoreNotifications and the
 * mail, so nothing here reaches Mailer.
 */
final class EmailLinkTest extends TestCase
{
    private FakeDB $db;

    /** @var array<int, array> article id => the row get_article() finds, absent = invisible */
    private array $articles = [];

    /** @var array<int, array> user id => the active account the recipient lookup finds */
    private array $accounts = [];

    /** @var list<array{array, array, string, string, string}> what the sender was asked: article, people, content, from, note */
    private array $sent = [];

    /** @var string[] names the fake sender reports as failed */
    private array $fail = [];

    private array $saved_session = [];

    private ?string $message = null;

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
            'information_schema'              => ['c' => 1],
            'WHERE k.mdsg_krepo_id = :id AND' => fn(array $v) => $this->articles[$v['id']] ?? [],
            //the recipients: only the ids asked for that are real, active accounts
            'r.user_id IN ('                  => fn(array $v) => array_values(array_filter(
                array_map(fn($uid) => $this->accounts[$uid] ?? null, array_values($v))
            )),
            //share_people_options(), for the picker
            'r.user_id <> :owner'             => [['user_id' => 12, 'name' => 'Pat <Smith>'], ['user_id' => 13, 'name' => 'Sam Jones']],
            'COUNT(*) AS c'                   => ['c' => 0],
        ]);

        $this->message = null;
        $core = $this->createStub(Core::class);
        $core->full_base_web_url = 'https://site.test';
        $core->session = ['user' => ['user_id' => $me, 'user_first' => 'Me', 'user_last' => 'Myself'], 'user_roles' => $roles];
        $core->method('set_message_success')->willReturnCallback(function ($m) {
            $this->message = (string) $m;

            return true;
        });

        $repo->core        = $core;
        $repo->db          = $this->db;
        $repo->links       = ['article' => '/k/article', 'index' => '/k'];
        $repo->module_path = Paths::module('KnowledgeRepo');
        $repo->is_admin    = $admin;
        (new ReflectionProperty(KnowledgeRepo::class, 'url_up_to_module'))->setValue($repo, '/k');
        (new ReflectionProperty(KnowledgeRepo::class, 'me'))->setValue($repo, $me);
        (new ReflectionProperty(KnowledgeRepo::class, 'my_roles'))->setValue($repo, $roles);
        (new ReflectionProperty(KnowledgeRepo::class, 'tags'))->setValue(
            $repo,
            new Tags($this->db, [KnowledgeRepo::TAG_TABLE => ['label' => 'Knowledge Repo articles', 'owner' => 'KnowledgeRepo']])
        );

        $this->sent = [];
        (new ReflectionProperty(KnowledgeRepo::class, 'link_sender'))->setValue(
            $repo,
            function (array $article, array $people, string $content, string $from, string $note): array {
                $this->sent[] = [$article, $people, $content, $from, $note];

                return $this->fail;
            }
        );

        return $repo;
    }

    private static function article(int $id, int $owner, int $private): array
    {
        return ['mdsg_krepo_id' => $id, 'user_id' => $owner, 'is_private' => $private, 'title' => 'Printer <notes>',
                'content' => '<p>x</p>', 'date_modified' => null, 'user_first' => 'Olive', 'user_last' => 'Owner',
                'categories' => []];
    }

    private function account(int $uid, string $first, string $email = ''): void
    {
        $this->accounts[$uid] = ['user_id' => $uid, 'user_email' => $email ?: strtolower($first) . '@example.org',
                                 'user_first' => $first, 'user_last' => 'Test'];
    }

    /** @return int[] the ids the sender was handed */
    private function sentTo(): array
    {
        self::assertCount(1, $this->sent, 'one send');

        return array_map(static fn($p) => (int) $p['user_id'], $this->sent[0][1]);
    }

    /* ------------------------------------------------------- share_article */

    public function testThreeRecipientsAreAllToldAndNeverTheSender(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 8, 0);
        foreach ([7 => 'Me', 8 => 'Olive', 12 => 'Pat', 13 => 'Sam'] as $uid => $first) {
            $this->account($uid, $first);
        }

        //the sender among them, a duplicate, the owner (fine), a zero
        $out = $repo->share_article([], ['mdsg_krepo_id' => 9, 'share_with' => ['12', '13', '7', '12', '8', '0'], 'share_note' => '']);

        self::assertSame('~reload', $out);
        self::assertEqualsCanonicalizing([12, 13, 8], $this->sentTo());
        self::assertSame('Sent to 3 people.', $this->message);
        self::assertSame('Me Myself', $this->sent[0][3]);
    }

    public function testTheSingleShareWithIsStillAccepted(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 8, 0);
        $this->account(12, 'Pat');

        self::assertSame('~reload', $repo->share_article([], ['mdsg_krepo_id' => 9, 'share_with' => '12']));
        self::assertSame([12], $this->sentTo());
        self::assertSame('Sent to Pat Test.', $this->message);
    }

    public function testUnknownOrInactiveIdsAreDropped(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 8, 0);
        $this->account(12, 'Pat');

        //99 has no active account: the lookup does not find it
        $repo->share_article([], ['mdsg_krepo_id' => 9, 'share_with' => [12, 99]]);
        self::assertSame([12], $this->sentTo());

        $lookup = array_values(array_filter($this->db->calls, static fn($c) => str_contains($c['query'], 'r.user_id IN (')));
        self::assertCount(1, $lookup);
        self::assertStringContainsString('r.deleted = 0 AND r.active = 1', $lookup[0]['query']);
        self::assertSame(['u0' => 12, 'u1' => 99], $lookup[0]['params']);
    }

    public function testNobodyRealMeansNothingIsSent(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 8, 0);

        $out = $repo->share_article([], ['mdsg_krepo_id' => 9, 'share_with' => [99]]);
        self::assertStringContainsString('Choose somebody to send it to.', $out);
        self::assertSame([], $this->sent);

        //only the sender
        $out = $repo->share_article([], ['mdsg_krepo_id' => 9, 'share_with' => [7]]);
        self::assertStringContainsString('Choose somebody to send it to.', $out);
        self::assertSame([], $this->sent);
    }

    public function testAPrivateArticleIsRefusedEvenToSomebodyWhoCanReadIt(): void
    {
        $repo = $this->repo(7);
        //visible to 7 (shared with them), but private
        $this->articles[9] = self::article(9, 8, 1);
        $this->account(12, 'Pat');

        $out = $repo->share_article([], ['mdsg_krepo_id' => 9, 'share_with' => [12]]);

        self::assertStringStartsWith('<p class="krepo-share-refused">', $out);
        self::assertSame([], $this->sent);
        self::assertNull($this->message);
    }

    public function testAnArticleTheReaderCannotSeeIsRefused(): void
    {
        $repo = $this->repo(7);
        $this->account(12, 'Pat');

        $out = $repo->share_article([], ['mdsg_krepo_id' => 9, 'share_with' => [12]]);

        self::assertStringStartsWith('<p class="krepo-share-refused">', $out);
        self::assertSame([], $this->sent);
    }

    public function testMoreThanTwentyFiveIsRefusedAndNobodyIsTold(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 8, 0);
        $ids = range(100, 125);
        foreach ($ids as $uid) {
            $this->account($uid, 'P' . $uid);
        }

        $out = $repo->share_article([], ['mdsg_krepo_id' => 9, 'share_with' => $ids, 'share_note' => 'keep me']);

        self::assertStringContainsString('Choose up to 25 people.', $out);
        self::assertStringContainsString('keep me', $out, 'the note survives the refusal');
        self::assertSame([], $this->sent);

        //exactly 25 is fine
        $repo->share_article([], ['mdsg_krepo_id' => 9, 'share_with' => array_slice($ids, 0, 25)]);
        self::assertCount(25, $this->sentTo());
    }

    public function testTheNoteIsTrimmedEscapedAndCapped(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 8, 0);
        $this->account(12, 'Pat');

        $repo->share_article([], ['mdsg_krepo_id' => 9, 'share_with' => [12],
                                  'share_note' => "  <script>x</script>\nline two  "]);

        [, , $content, , $note] = $this->sent[0];
        self::assertSame("<script>x</script>\nline two", $note, 'trimmed; the email template escapes it');
        self::assertStringContainsString('&lt;script&gt;x&lt;/script&gt;<br />', $content);
        self::assertStringNotContainsString('<script>', $content);
        self::assertStringContainsString('"Printer &lt;notes&gt;"', $content, 'the title is escaped too');

        $this->sent = [];
        $out = $repo->share_article([], ['mdsg_krepo_id' => 9, 'share_with' => [12], 'share_note' => str_repeat('a', 1001)]);
        self::assertStringContainsString('Keep the note to 1,000 characters.', $out);
        self::assertSame([], $this->sent);

        $repo->share_article([], ['mdsg_krepo_id' => 9, 'share_with' => [12], 'share_note' => str_repeat('a', 1000)]);
        self::assertCount(1, $this->sent);
    }

    public function testAFailedEmailIsNamed(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 8, 0);
        $this->account(12, 'Pat');
        $this->account(13, 'Sam');
        $this->fail = ['Sam Test'];

        self::assertSame('~reload', $repo->share_article([], ['mdsg_krepo_id' => 9, 'share_with' => [12, 13]]));
        self::assertStringStartsWith('Sent to 2 people. Sam Test will find it in their notifications', $this->message);
    }

    public function testNothingIsWrittenToTheArticleOrItsShares(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 8, 0);
        $this->account(12, 'Pat');

        $repo->share_article([], ['mdsg_krepo_id' => 9, 'share_with' => [12]]);

        $writes = array_filter($this->db->calls, static fn($c) => in_array($c['method'], ['insert', 'update', 'delete'], true));
        self::assertSame([], array_values($writes), 'it grants nothing');
    }

    /* ----------------------------------------------- ajax_email_link_dialog */

    public function testTheDialogRefusesSignedOutAndReadsNothing(): void
    {
        $repo = $this->repo(0, []);
        $this->articles[9] = self::article(9, 8, 0);

        $out = $repo->ajax_email_link_dialog([], ['mdsg_krepo_id' => 9]);

        self::assertStringContainsString('Sign in', $out);
        self::assertSame([], $this->db->calls);
    }

    public function testTheDialogRefusesAPrivateOrInvisibleArticle(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 8, 1);

        self::assertStringStartsWith('<p class="krepo-share-refused">', $repo->ajax_email_link_dialog([], ['mdsg_krepo_id' => 9]));
        self::assertStringStartsWith('<p class="krepo-share-refused">', $repo->ajax_email_link_dialog([], ['mdsg_krepo_id' => 10]));
        self::assertStringStartsWith('<p class="krepo-share-refused">', $repo->ajax_email_link_dialog([], ['id' => 9]), 'never id');
    }

    public function testTheDialogPostsToShareArticleWithItsOwnFieldNames(): void
    {
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 8, 0);

        $html = html_entity_decode($repo->ajax_email_link_dialog([], ['mdsg_krepo_id' => 9]));

        self::assertMatchesRegularExpression('~name="usemethod"[^>]*value="share_article"~', $html);
        self::assertMatchesRegularExpression('~name=["\']mdsg_krepo_id["\'][^>]*value=["\']9["\']|value=["\']9["\'][^>]*name=["\']mdsg_krepo_id["\']~', $html);
        self::assertMatchesRegularExpression("~name=['\"]share_with\[\]['\"]~", $html);
        self::assertStringContainsString("multiple='multiple'", $html);
        self::assertStringNotContainsString("<option value=''>", $html, 'no blank chip to pick');
        self::assertStringContainsString("<option value='12'", $html);
        self::assertStringContainsString('name="share_note"', $html);
        self::assertStringContainsString('maxlength="1000"', $html);
        self::assertStringContainsString("es_load('select2')", $html, 'select2 arrives through es_load only');
        self::assertStringContainsString('maximumSelectionLength: 25', $html);
        self::assertStringContainsString('es_ajax_submit', $html);
        self::assertStringContainsString('Printer <notes>', $html);
        //the sender is not offered to themselves
        $people = array_values(array_filter($this->db->calls, static fn($c) => str_contains($c['query'], 'r.user_id <> :owner')));
        self::assertSame(7, $people[0]['params']['owner']);
        self::assertDoesNotMatchRegularExpression('~name=["\']id["\']|method_attribute_to_pass~', $html);
    }

    public function testShareArticleIsAHandlerAndSoIsTheDialog(): void
    {
        self::assertContains('share_article', KnowledgeRepo::REQUEST_METHODS);
        self::assertContains('ajax_email_link_dialog', KnowledgeRepo::REQUEST_METHODS);
    }

    /* ---------------------------------------------------------- the button */

    private static function articlePage(array $values): string
    {
        return html_entity_decode(Templater::fill_template(
            Paths::module('KnowledgeRepo') . '/assets/templates/content-article.twig',
            null,
            $values + [
                'links'       => ['index' => '/k', 'article' => '/k/article', 'write' => '/k/write', 'docx' => '/d', 'pdf' => '/p', 'delete' => '/x'],
                'article'     => self::article(9, 8, 0) + ['secret' => ['stored' => false], 'tags' => [], 'categories' => []],
                'import'      => ['banner' => false, 'checked' => true, 'from' => ''],
                'classname'   => KnowledgeRepo::class,
                'bookmark'    => '<button id="bm">Bookmark</button>',
                'article_url' => 'https://site.test/k/article/9',
            ]
        ));
    }

    /** The article page as this reader gets it, through rout_article() and the real get_article(). */
    private function page(KnowledgeRepo $repo, int $id): string
    {
        $repo->get = [];
        $repo->url_array = [1 => $id];

        return html_entity_decode($repo->rout_article());
    }

    public function testTheButtonFollowsCopyLinkInRowOne(): void
    {
        $html = self::articlePage(['can_share' => false, 'can_email_link' => true]);
        $row1 = substr($html, strpos($html, 'class="krepo-actions-row"'));

        self::assertStringContainsString('data-usemethod="ajax_email_link_dialog"', $row1);
        self::assertStringContainsString('data-mdsg_krepo_id="9"', $row1);
        self::assertLessThan(strpos($row1, 'krepo-email-link'), strpos($row1, 'krepo-copy-link'), 'right after Copy link');
        self::assertDoesNotMatchRegularExpression('~data-id=~', $html);
    }

    public function testTheButtonIsNeverBesideShareOrARevision(): void
    {
        $manager = self::articlePage(['can_share' => true, 'can_email_link' => true]);
        self::assertStringNotContainsString('krepo-email-link', $manager);

        $old = self::articlePage(['can_share' => false, 'can_email_link' => true, 'can_edit' => true, 'history' => true,
                                  'revision' => ['revision_no' => 2, 'is_baseline' => 1], 'current_revision' => 3]);
        self::assertStringNotContainsString('krepo-email-link', $old);

        $private = self::articlePage(['can_share' => false, 'can_email_link' => false]);
        self::assertStringNotContainsString('krepo-email-link', $private);
        self::assertStringContainsString('krepo-copy-link', $private, 'Copy link stays');
    }

    public function testThePageOffersItToAReaderOfAPublicArticleOnly(): void
    {
        //a reader of somebody else's public article
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 8, 0);
        self::assertStringContainsString('ajax_email_link_dialog', $this->page($repo, 9));

        //the author: a manager, with Share instead
        $repo = $this->repo(8);
        $this->articles[9] = self::article(9, 8, 0);
        self::assertStringNotContainsString('ajax_email_link_dialog', $this->page($repo, 9));

        //a private article shared with the reader: no button
        $repo = $this->repo(7);
        $this->articles[9] = self::article(9, 8, 1);
        $page = $this->page($repo, 9);
        self::assertStringNotContainsString('ajax_email_link_dialog', $page);
        self::assertStringContainsString('krepo-copy-link', $page);
    }
}
