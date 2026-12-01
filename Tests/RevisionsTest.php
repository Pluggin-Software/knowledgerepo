<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use Tests\Support\Paths;
use estuaries_modules\KnowledgeRepo\KnowledgeRepo;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\FakeDB;

/**
 * Revision history (3.11.0): every edit kept as a revision, restore as a
 * pointer move that adds nothing (so every other version survives for a roll
 * forward), editors only, and a removed article can be brought back.
 *
 * The browser path was walked end to end against the local database; these pin
 * the rules a refactor could quietly loosen.
 */
final class RevisionsTest extends TestCase
{

    private FakeDB $db;

    private function repo(int $me = 7, bool $admin = false): KnowledgeRepo
    {
        $repo = (new ReflectionClass(KnowledgeRepo::class))->newInstanceWithoutConstructor();

        $this->db = new FakeDB();
        //has_column(): the 3.11.0 table and every column are there
        $this->db->answerByQuery(['information_schema' => ['c' => 1]]);
        $repo->db       = $this->db;
        $repo->is_admin = $admin;

        (new ReflectionProperty(KnowledgeRepo::class, 'me'))->setValue($repo, $me);
        (new ReflectionProperty(KnowledgeRepo::class, 'my_roles'))->setValue($repo, [3]);

        return $repo;
    }

    private function call(KnowledgeRepo $repo, string $method, ...$args)
    {
        return (new ReflectionMethod(KnowledgeRepo::class, $method))->invoke($repo, ...$args);
    }

    private static function source(): string
    {
        return (string) file_get_contents(Paths::module('KnowledgeRepo') . '/KnowledgeRepo.php');
    }

    /** "No version is deletable": nothing in the module may change or remove a revision row. */
    public function testHistoryIsAppendOnly(): void
    {
        $code = self::source() . file_get_contents(Paths::module('KnowledgeRepo') . '/updates.php');

        self::assertDoesNotMatchRegularExpression('~UPDATE\s+mdsg_krepo_revisions~i', $code);
        self::assertDoesNotMatchRegularExpression('~DELETE\s+(\w+\s+)?FROM\s+mdsg_krepo_revisions~i', $code);
    }

    /** An edit's revision is read back from the article as saved, numbered next, and pointed at. */
    public function testAnEditAppendsARevisionAndPointsAtIt(): void
    {
        $repo   = $this->repo();
        $newest = [3, 4]; //before the insert, then after it
        $this->db->answerByQuery([
            'SELECT k.current_revision' => ['current_revision' => 3, 'newest' => 3],
            'SELECT MAX(revision_no)'   => function () use (&$newest) { return ['n' => array_shift($newest) ?? 4]; },
        ]);

        $this->call($repo, 'record_revision', 37);

        $insert = $this->db->callsTo('insert')[0];
        self::assertStringContainsString('INSERT INTO mdsg_krepo_revisions', $insert['query']);
        self::assertStringContainsString('COALESCE(MAX(r.revision_no), 0) + 1', $insert['query']);
        self::assertStringContainsString('FROM mdsg_krepo k', $insert['query'], 'copied from the saved row, not the form');
        self::assertStringContainsString('k.secret_field', $insert['query'], 'the Secret Field is versioned');
        self::assertNull($insert['params']['based_on'], 'an edit on the newest needs no based_on');

        $pointer = $this->db->callsTo('update')[0];
        self::assertStringContainsString('current_revision = :no, date_modified = date_modified', $pointer['query']);
        self::assertSame(['no' => 4, 'id' => 37], $pointer['params']);
    }

    /** An edit made after a restore says which version it grew from. */
    public function testAnEditAfterARestoreRecordsWhatItGrewFrom(): void
    {
        $repo = $this->repo();
        $this->db->answerByQuery([
            'SELECT k.current_revision' => ['current_revision' => 1, 'newest' => 3],
            'SELECT MAX(revision_no)'   => ['n' => 3],
        ]);

        $this->call($repo, 'record_revision', 37);

        self::assertSame(1, $this->db->callsTo('insert')[0]['params']['based_on']);
    }

    /** Restore writes the old version back and moves the pointer; it adds NO revision. */
    public function testRestoreMovesThePointerAndAddsNothing(): void
    {
        $code    = self::source();
        $restore = substr($code, strpos($code, 'public function restore_revision('));
        $restore = substr($restore, 0, strpos($restore, "\n    }\n"));

        self::assertStringContainsString('UPDATE mdsg_krepo SET', $restore);
        self::assertStringContainsString('current_revision = :no', $restore);
        self::assertStringContainsString('secret_field = :secret_field', $restore);
        self::assertStringNotContainsString('record_revision', $restore);
        self::assertStringNotContainsString('INSERT', $restore);
        //privacy, sharing and filing are not versioned: a restore cannot change who reads it
        self::assertStringNotContainsString('is_private', $restore);
        self::assertStringContainsString('!$this->can_edit($article)', $restore);
    }

    /** "Current" is the pointer, not the newest revision. */
    public function testCurrentIsThePointer(): void
    {
        $repo = $this->repo();
        $this->db->answerByQuery(['SELECT k.current_revision' => ['current_revision' => 1, 'newest' => 3]]);
        self::assertSame(1, $this->call($repo, 'current_revision_no', 37));

        $repo = $this->repo();
        $this->db->answerByQuery(['SELECT k.current_revision' => ['current_revision' => null, 'newest' => 3]]);
        self::assertSame(3, $this->call($repo, 'current_revision_no', 37), 'a pointer never set reads as the newest');
    }

    /** A save that changes only privacy, filing, sharing, tags or the author is not a new version. */
    public function testOnlyAChangeToTheWordsIsARevision(): void
    {
        $code = self::source();
        $save = substr($code, strpos($code, 'public function save_article('));

        self::assertMatchesRegularExpression(
            '~\$title !== \(string\) \$existing\[\'title\'\]\s*\|\|\s*\$content !== \(string\) \$existing\[\'content\'\]\s*\|\|\s*\$secret_write~',
            $save
        );
        //and the pre-edit text is kept before the first save overwrites it
        self::assertLessThan(strpos($save, 'UPDATE mdsg_krepo SET title'), strpos($save, '$this->seed_revision($id)'));
    }

    /** History is for editors: a reader asking for ?revision= gets the current article. */
    public function testOnlyEditorsSeeHistory(): void
    {
        $code    = self::source();
        $article = substr($code, strpos($code, 'public function rout_article('));
        $article = substr($article, 0, strpos($article, "\n    }\n"));

        self::assertStringContainsString('$history  = $can_edit && $this->has_revisions()', $article);
        self::assertStringContainsString('$wanted   = $history ?', $article);

        $ajax = substr($code, strpos($code, 'public function ajax_revisions('));
        self::assertStringContainsString('!$this->can_edit($article)', substr($ajax, 0, 400));
    }

    public function testAPagerRequestFromANonReaderGetsNothing(): void
    {
        $repo = $this->repo();
        //get_article(): no row visible to this reader
        $this->db->answerByQuery(['FROM mdsg_krepo k' => []]);

        self::assertSame('', $repo->ajax_revisions([], ['id' => 37]));
        self::assertSame([], array_filter(
            $this->db->callsTo('select'),
            fn($c) => str_contains($c['query'], 'mdsg_krepo_revisions r')
        ));
    }

    /** The Removed list is exactly what can_manage() allows: your own, or any public one for a shelf admin. */
    public function testRemovedIsWhatYouCouldBringBack(): void
    {
        [$sql, $params] = $this->call($this->repo(7, false), 'removed_sql', 'k');
        self::assertSame('k.deleted = 1 AND (k.user_id = :rm_me)', $sql);
        self::assertSame(['rm_me' => 7], $params);

        [$sql] = $this->call($this->repo(7, true), 'removed_sql', 'k');
        self::assertSame('k.deleted = 1 AND (k.user_id = :rm_me OR k.is_private = 0)', $sql);
    }

    /** Bringing one back asks can_manage() of the removed row, and does not count as a revision. */
    public function testBringingBackIsManagingAndIsNotARevision(): void
    {
        $code = self::source();
        $back = substr($code, strpos($code, 'public function undelete_article('));
        $back = substr($back, 0, strpos($back, "\n    }\n"));

        self::assertStringContainsString('!$this->can_manage($row)', $back);
        self::assertStringContainsString('date_modified = date_modified', $back);
        self::assertStringNotContainsString('record_revision', $back);
    }

    /** The removed list swaps the visibility rule rather than narrowing it — it is the one list that may. */
    public function testTheRemovedListUsesItsOwnRule(): void
    {
        $code = self::source();
        $rows = substr($code, strpos($code, 'private function article_rows('));

        self::assertMatchesRegularExpression('~if \(\$removed\) \{\s*\[\$visible, \$params\] = \$this->removed_sql\(\'k\'\);~', $rows);
    }
}
