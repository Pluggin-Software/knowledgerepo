<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use estuaries_modules\KnowledgeRepo\KnowledgeRepo;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Tests\Support\FakeDB;

/**
 * A database that has not had 3.3.2 yet still gets a search. (3.3.4)
 *
 * The live failure: a red "Unknown column 'k.content_text'" on the DASHBOARD,
 * which is the front page of the site for every user — not on an admin screen
 * somebody had chosen to open.
 *
 * Code and schema arrive separately here. Migrations run from
 * set_module_config() on instantiation, but ONLY if updates.php is on the
 * server: Modules.php wraps the whole step in file_exists() and says nothing
 * when it is absent. So an SFTP deploy carrying KnowledgeRepo.php and leaving
 * updates.php behind produces a module whose search names a column nobody has
 * created — in silence, until somebody types.
 *
 * MySQL does not degrade there. A missing column in a MATCH list is an error,
 * not an empty result, so the entire search failed rather than narrowing.
 *
 * Falling back to a title LIKE finds FEWER things and says nothing false about
 * the ones it finds, and it heals itself the moment the migration runs.
 */
final class SearchSurvivesAnUnmigratedDatabaseTest extends TestCase
{
    /** A repo whose database does or does not have the 3.3.2 column. */
    private function repo(bool $migrated): KnowledgeRepo
    {
        $repo = (new ReflectionClass(KnowledgeRepo::class))->newInstanceWithoutConstructor();

        $db = new FakeDB();
        //the information_schema probe: one row carrying one count
        $db->willReturn('select', ['c' => $migrated ? 1 : 0]);

        $repo->db = $db;

        return $repo;
    }

    /** @return array{0: string, 1: array} */
    private function searchSql(KnowledgeRepo $repo, string $q = 'oyster reef'): array
    {
        return (new ReflectionMethod(KnowledgeRepo::class, 'search_sql'))
            ->invoke($repo, $q, 'k');
    }

    /** The shape that works, and must keep working once the column is there. */
    public function testAMigratedDatabaseUsesTheFulltextIndex(): void
    {
        [$sql] = $this->searchSql($this->repo(true));

        self::assertStringContainsString('MATCH(k.title, k.content_text)', $sql);
        self::assertStringContainsString('IN BOOLEAN MODE', $sql);
    }

    /** THE regression. The column must not be named when it is not there. */
    public function testAnUnmigratedDatabaseNeverNamesTheMissingColumn(): void
    {
        [$sql] = $this->searchSql($this->repo(false));

        self::assertStringNotContainsString(
            'content_text',
            $sql,
            'naming a column that does not exist is a database error, not an empty result'
        );
        self::assertStringNotContainsString('MATCH', $sql, 'MATCH without its index errors too');
    }

    /** Narrower, not broken: it still searches, by title. */
    public function testAnUnmigratedDatabaseStillSearchesTheTitle(): void
    {
        [$sql, $params] = $this->searchSql($this->repo(false));

        self::assertStringContainsString('k.title LIKE', $sql);
        self::assertContains('%oyster%', $params);
        self::assertContains('%reef%', $params);
    }

    /**
     * The fallback goes through Search::where() like everything else, so it
     * keeps the system-wide semantics: each word its own ANDed group.
     */
    public function testTheFallbackStillNarrowsOnASecondWord(): void
    {
        [$one] = $this->searchSql($this->repo(false), 'oyster');
        [$two] = $this->searchSql($this->repo(false), 'oyster reef');

        self::assertSame(1, substr_count($one, ' AND '), 'the leading AND only');
        self::assertSame(2, substr_count($two, ' AND '), 'plus one joining the two terms');
    }

    /** An empty query filters on nothing, on either schema. */
    public function testAnEmptyQueryFiltersOnNothingEitherWay(): void
    {
        self::assertSame(['', []], $this->searchSql($this->repo(false), ''));
        self::assertSame(['', []], $this->searchSql($this->repo(true), ''));
    }

    /**
     * Both callers splice the fragment straight after an existing condition, so
     * it has to carry its own leading AND on every path.
     */
    public function testBothPathsKeepTheLeadingAnd(): void
    {
        foreach ([true, false] as $migrated) {
            [$sql] = $this->searchSql($this->repo($migrated));
            self::assertStringStartsWith(' AND ', $sql, $migrated ? 'migrated' : 'unmigrated');
        }
    }

    /**
     * The probe is one query however many times it is asked — the shelf and the
     * widget both ask, and the answer cannot change mid-request.
     */
    public function testTheSchemaProbeIsMemoised(): void
    {
        $repo = $this->repo(true);

        $this->searchSql($repo, 'one');
        $this->searchSql($repo, 'two');
        $this->searchSql($repo, 'three');

        self::assertCount(1, $repo->db->callsTo('select'));
    }
}
