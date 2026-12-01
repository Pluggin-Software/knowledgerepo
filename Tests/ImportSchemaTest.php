<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use Tests\Support\Paths;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeDB;

/** 3.14.0's two columns: in the install script, and added once by the migration. */
final class ImportSchemaTest extends TestCase
{

    public function testTheInstallScriptHasBothColumns(): void
    {
        $sql = (string) file_get_contents(Paths::module('KnowledgeRepo') . '/assets/install/mdsg_krepo.sql');

        self::assertMatchesRegularExpression('/imported_from\s+varchar\(255\)\s+null/i', $sql);
        self::assertMatchesRegularExpression('/import_unchecked\s+tinyint\(1\)\s+default 0\s+not null/i', $sql);
    }

    private function migrate(int $has): array
    {
        require_once Paths::module('KnowledgeRepo') . '/updates.php';
        $db = new FakeDB();
        $db->answerByQuery(['information_schema.columns' => ['c' => $has]]);
        $module = new \stdClass();
        $module->db = $db;

        $log = krepo_import_columns($module);

        return [$log, array_column($db->callsTo('install_script'), 'query')];
    }

    public function testTheMigrationAddsWhatIsMissing(): void
    {
        [, $ran] = $this->migrate(0);

        self::assertCount(2, $ran);
        self::assertStringContainsString('ADD COLUMN imported_from', $ran[0]);
        self::assertStringContainsString('ADD COLUMN import_unchecked', $ran[1]);
    }

    public function testASecondRunChangesNothing(): void
    {
        [$log, $ran] = $this->migrate(1);

        self::assertSame([], $ran);
        self::assertStringContainsString('already', $log);
    }

    public function testTheKeyIsRegistered(): void
    {
        $updates = (static function (): array {
            require Paths::module('KnowledgeRepo') . '/updates.php';

            return $updates;
        })();

        self::assertSame('krepo_import_columns', $updates['3.14.0']['__run_update_function__'] ?? null);
    }
}
