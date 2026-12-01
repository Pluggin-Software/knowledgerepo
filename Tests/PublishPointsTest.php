<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use Tests\Support\Paths;
use estuaries\Core;
use estuaries\ModuleInstaller;
use estuaries\Points;
use estuaries_modules\KnowledgeRepo\KnowledgeRepo;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Tests\Support\FakeDB;
use Tests\Support\SourceOf;
use Tests\Support\SqliteDB;
use Tests\Support\SwitchesModules;

/**
 * Publishing an article stamps knowledgerepo.article_published (3.18.0), once,
 * for its owner; the 3.18.0 migration stamps every article already public.
 */
final class PublishPointsTest extends TestCase
{
    use SwitchesModules;

    protected function setUp(): void
    {
        Points::reset();
        $this->switchModules(['KnowledgeRepo' => true]);
    }

    protected function tearDown(): void
    {
        $this->forgetModuleSwitches();
        Points::reset();
    }

    /**
     * error_log(), the same technique TaskHooksTest/DbIdentifierTest/PointsTest
     * use. PHPUnit's own per-test error_log capture runs between setUp() and
     * the test body and would otherwise swallow a setUp()-level ini_set() and
     * auto-print anything caught — so the redirect happens inside the test,
     * after PHPUnit's own capture has already taken over.
     */
    private function captureErrorLog(callable $fn): string
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'es-krepo-points-log-');
        $was = ini_set('error_log', $log);

        try {
            $fn();

            return (string) file_get_contents($log);
        } finally {
            ini_set('error_log', $was === false ? '' : $was);
            @unlink($log);
        }
    }

    private function repo(FakeDB $db): KnowledgeRepo
    {
        $core = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $core->db       = $db;
        $core->session  = [];
        $core->app_root = (string) Paths::web();

        $repo = (new ReflectionClass(KnowledgeRepo::class))->newInstanceWithoutConstructor();
        $repo->core = $core;
        $repo->db   = $db;

        return $repo;
    }

    private function call(KnowledgeRepo $repo, string $method, mixed ...$args): mixed
    {
        return (new ReflectionMethod(KnowledgeRepo::class, $method))->invoke($repo, ...$args);
    }

    private static function stamps(FakeDB $db): array
    {
        return array_values(array_filter($db->callsTo('insert'), static fn(array $c): bool => str_contains($c['query'], 'core_points')));
    }

    public function testTheActionIsDeclaredWithItsGoal(): void
    {
        $action = Points::actions($this->repo(new FakeDB())->core)[KnowledgeRepo::ACTION_PUBLISHED];

        self::assertSame(1, $action['points']);
        self::assertSame('Publish %d Knowledge Repo articles', $action['goal']);
        self::assertSame('Knowledge Repo articles published', $action['label']);
    }

    public function testAPublicArticleStampsItsOwner(): void
    {
        $db = new FakeDB();

        $this->call($this->repo($db), 'stamp_published', 20, 11, 'Boat ramps');

        $stamp = self::stamps($db)[0]['params'];
        self::assertSame([11, 'knowledgerepo.article_published', '20', 1, 'Published: Boat ramps'],
            [$stamp['user_id'], $stamp['action'], $stamp['ref'], $stamp['points'], $stamp['reason']]);
        self::assertNull($stamp['part']);
    }

    public function testStampIfPublicReadsTheRowAndStampsOnlyAPublicOne(): void
    {
        $db = new FakeDB();
        $db->answerByQuery(['FROM mdsg_krepo WHERE mdsg_krepo_id' => static fn(array $p): array =>
            $p['id'] === 20
                ? ['mdsg_krepo_id' => 20, 'user_id' => 11, 'title' => 'Boat ramps', 'is_private' => 0, 'deleted' => 0]
                : ['mdsg_krepo_id' => 21, 'user_id' => 11, 'title' => 'Draft', 'is_private' => 1, 'deleted' => 0]]);

        $repo = $this->repo($db);
        $this->call($repo, 'stamp_if_public', 20);
        $this->call($repo, 'stamp_if_public', 21);

        self::assertCount(1, self::stamps($db));
        self::assertSame('20', self::stamps($db)[0]['params']['ref']);
    }

    public function testASwitchedOffKnowledgeRepoStampsNothing(): void
    {
        $this->switchModules(['KnowledgeRepo' => false]);
        $db = new FakeDB();

        $logged = $this->captureErrorLog(function () use ($db): void {
            $this->call($this->repo($db), 'stamp_published', 20, 11, 'Boat ramps');
        });

        self::assertSame([], self::stamps($db));
        self::assertStringContainsString('is not declared', $logged);
    }

    /** Every write that can make an article public stamps it; the unique key makes it first-publish-only. */
    public function testEveryPathToPublicStamps(): void
    {
        self::assertStringContainsString('stamp_published(', SourceOf::method(KnowledgeRepo::class, 'save_article'));
        self::assertStringContainsString('stamp_if_public(', SourceOf::method(KnowledgeRepo::class, 'submit_share'));
        self::assertStringContainsString('stamp_if_public(', SourceOf::method(KnowledgeRepo::class, 'check_import'));
        self::assertStringContainsString('stamp_if_public(', SourceOf::method(KnowledgeRepo::class, 'undelete_article'));
    }

    public function testTheMigrationIsKeyedToItsFunction(): void
    {
        self::assertMatchesRegularExpression(
            "~'3\\.18\\.0'\\s*=>\\s*\\[\\s*'__run_update_function__'\\s*=>\\s*'krepo_3180_stamp_articles'~",
            (string) file_get_contents(Paths::web() . '/modules/KnowledgeRepo/updates.php')
        );
        $config = [];
        include Paths::web() . '/modules/KnowledgeRepo/config.php';
        self::assertSame('3.18.3', $config['version_number']);
    }

    public function testTheMigrationStampsEveryPublicUndeletedArticleOnce(): void
    {
        require_once Paths::web() . '/modules/KnowledgeRepo/updates.php';
        $db = new SqliteDB();
        $db->exec(SqliteDB::CORE_POINTS_DDL);
        $db->exec('CREATE TABLE mdsg_krepo (mdsg_krepo_id INTEGER PRIMARY KEY, user_id INT, title TEXT, is_private INT, deleted INT DEFAULT 0, date_added TEXT)');
        $db->exec("INSERT INTO mdsg_krepo VALUES
            (20, 10, 'Boat ramps', 0, 0, '2026-10-01 09:00:00'),
            (21, 11, 'Draft', 1, 0, '2026-10-01 09:00:00'),
            (22, 11, 'Gone', 0, 1, '2026-10-01 09:00:00'),
            (23, 11, 'Undated', 0, 0, NULL)");
        $module = (new ReflectionClass(ModuleInstaller::class))->newInstanceWithoutConstructor();
        $module->db = $db;

        $said = krepo_3180_stamp_articles($module);
        krepo_3180_stamp_articles($module);

        self::assertStringContainsString('Stamped 2', $said);
        self::assertSame([
            ['user_id' => 10, 'ref' => '20', 'points' => 1, 'reason' => 'Published: Boat ramps', 'part' => null, 'date_stamped' => '2026-10-01 09:00:00'],
            ['user_id' => 11, 'ref' => '23', 'points' => 1, 'reason' => 'Published: Undated', 'part' => null, 'date_stamped' => '1000-01-01 00:00:00'],
        ], $db->pdo->query("SELECT user_id, ref, points, reason, part, date_stamped FROM core_points WHERE action = 'knowledgerepo.article_published' ORDER BY ref")->fetchAll(\PDO::FETCH_ASSOC));
        self::assertNull($db->error_array);
    }
}
