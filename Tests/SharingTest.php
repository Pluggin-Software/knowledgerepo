<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use estuaries_modules\KnowledgeRepo\KnowledgeRepo;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\FakeDB;

/**
 * Sharing private articles and private categories (3.5.0).
 *
 * Who can SEE what is SQL and was checked against the local database; these pin
 * the rules around it that a refactor could quietly loosen.
 */
final class SharingTest extends TestCase
{
    private function repo(int $me, array $roles, ?FakeDB $db = null): KnowledgeRepo
    {
        $repo = (new ReflectionClass(KnowledgeRepo::class))->newInstanceWithoutConstructor();
        $repo->db = $db ?? new FakeDB();

        (new ReflectionProperty(KnowledgeRepo::class, 'me'))->setValue($repo, $me);
        (new ReflectionProperty(KnowledgeRepo::class, 'my_roles'))->setValue($repo, $roles);

        return $repo;
    }

    private function call(KnowledgeRepo $repo, string $method, ...$args)
    {
        return (new ReflectionMethod(KnowledgeRepo::class, $method))->invoke($repo, ...$args);
    }

    /** With no roles the role half is left out: IN () is a syntax error. */
    public function testNoRolesMeansNoEmptyInList(): void
    {
        [$sql, $params] = $this->call($this->repo(7, []), 'grantee_sql', 's', 'p');

        self::assertStringNotContainsString('IN (', $sql);
        self::assertSame(['p_me' => 7], $params);
    }

    public function testEveryRoleIsBoundNotInterpolated(): void
    {
        [$sql, $params] = $this->call($this->repo(7, [3, 24]), 'grantee_sql', 's', 'p');

        self::assertStringContainsString('IN (:p_r0, :p_r1)', $sql);
        self::assertSame(['p_me' => 7, 'p_r0' => 3, 'p_r1' => 24], $params);
    }

    /** Before 3.5.0 has run, visibility must not name the shares table. */
    public function testAnUnmigratedDatabaseKeepsAuthorOnlyPrivacy(): void
    {
        $db = new FakeDB();
        $db->willReturn('select', ['c' => 0]);

        [$sql] = $this->call($this->repo(7, [3], $db), 'visibility_sql', 'k');

        self::assertStringNotContainsString('mdsg_krepo_shares', $sql);
        self::assertStringContainsString('k.user_id = :me', $sql);
    }

    public function testAMigratedDatabaseSharesByArticleAndByFolder(): void
    {
        $db = new FakeDB();
        $db->willReturn('select', ['c' => 1]);
        $db->willReturn('select', ['c' => 1]);

        [$sql] = $this->call($this->repo(7, [3], $db), 'visibility_sql', 'k');

        self::assertStringContainsString("target_type = 'article'", $sql);
        //a folder share is resolved beforehand into the folders it covers (3.12.0)
        self::assertStringContainsString('vcat.user_id = :vis_folder_owner OR', $sql);
        //a public category grants nothing: it is everybody's already
        self::assertStringContainsString('vcat.is_private = 1', $sql);
    }

    /**
     * Sharing a folder shares its whole branch (3.12.0): a folder inside a
     * shared one is covered with no share of its own, and nothing outside it is.
     */
    public function testSharingAFolderSharesEverythingInsideIt(): void
    {
        $db = new FakeDB();
        $db->answerByQuery([
            'FROM mdsg_krepo_shares sf' => [['target_id' => 10]],
            'WHERE deleted = 0 AND is_private = 1' => [
                ['mdsg_krepo_cats_id' => 10, 'parent_id' => null, 'title' => 'Minutes', 'is_private' => 1, 'user_id' => 8, 'sort_order' => 0, 'is_system' => 0],
                ['mdsg_krepo_cats_id' => 11, 'parent_id' => 10, 'title' => '2026', 'is_private' => 1, 'user_id' => 8, 'sort_order' => 0, 'is_system' => 0],
                ['mdsg_krepo_cats_id' => 12, 'parent_id' => 11, 'title' => 'March', 'is_private' => 1, 'user_id' => 8, 'sort_order' => 0, 'is_system' => 0],
                ['mdsg_krepo_cats_id' => 20, 'parent_id' => null, 'title' => 'Other', 'is_private' => 1, 'user_id' => 8, 'sort_order' => 0, 'is_system' => 0],
            ],
        ]);
        foreach ([1, 1, 1] as $c) {   //has_sharing() twice, has_folders()
            $db->willReturn('select', ['c' => $c]);
        }

        [$sql, $params] = $this->call($this->repo(7, [3], $db), 'visibility_sql', 'k');

        self::assertStringContainsString('vcat.mdsg_krepo_cats_id IN (', $sql);
        $folders = array_values(array_filter($params, fn($v, $k) => str_starts_with((string) $k, 'vis_c_f'), ARRAY_FILTER_USE_BOTH));
        self::assertEqualsCanonicalizing([10, 11, 12], $folders, 'the shared folder and both levels inside it; not 20');
    }

    public function testNoFolderSharedMeansNoFolderGrants(): void
    {
        $db = new FakeDB();
        $db->answerByQuery(['FROM mdsg_krepo_shares sf' => []]);
        $db->willReturn('select', ['c' => 1]);
        $db->willReturn('select', ['c' => 1]);

        [$sql] = $this->call($this->repo(7, [3], $db), 'visibility_sql', 'k');

        self::assertStringContainsString('OR 0 = 1', $sql, 'never IN (), a syntax error');
    }

    /** An edit share is on the words; it never reaches privacy, filing or removal. */
    public function testAnEditShareNeverManages(): void
    {
        $repo = $this->repo(7, [3]);

        self::assertFalse($this->call($repo, 'can_manage', ['mdsg_krepo_id' => 1, 'user_id' => 8, 'is_private' => 1]));
        self::assertTrue($this->call($repo, 'can_manage', ['mdsg_krepo_id' => 1, 'user_id' => 7, 'is_private' => 1]));
    }

    public function testAnAdminStillCannotManageSomebodyElsesPrivateArticle(): void
    {
        $repo = $this->repo(7, [1, 2]);
        $repo->is_admin = true;

        self::assertFalse($this->call($repo, 'can_manage', ['mdsg_krepo_id' => 1, 'user_id' => 8, 'is_private' => 1]));
        self::assertTrue($this->call($repo, 'can_manage', ['mdsg_krepo_id' => 1, 'user_id' => 8, 'is_private' => 0]));
    }

    /** A private category is its owner's; an edit share lets you file, not decide. */
    public function testOnlyTheOwnerManagesAPrivateCategory(): void
    {
        $repo = $this->repo(7, [3]);
        $repo->is_admin = true;

        self::assertTrue($this->call($repo, 'can_manage_category', ['is_private' => 1, 'user_id' => 7]));
        self::assertFalse($this->call($repo, 'can_manage_category', ['is_private' => 1, 'user_id' => 8]));
        self::assertTrue($this->call($repo, 'can_manage_category', ['is_private' => 0, 'user_id' => null]));
        self::assertFalse($this->call($repo, 'can_manage_category', ['is_private' => 0, 'is_system' => 1]));
    }

    public function testEditBeatsReadAndTheOwnerAndUnknownIdsAreDropped(): void
    {
        $db = new FakeDB();
        //the users that exist, then the roles that exist
        $db->willReturn('select', [['id' => 5], ['id' => 7], ['id' => 9]]);
        $db->willReturn('select', [['id' => 24]]);

        $wanted = $this->call($this->repo(7, [3], $db), 'wanted_shares', [
            'share_read_users' => [5, 7, 9, 404],
            'share_edit_users' => [9],
            'share_read_roles' => [24, 999],
        ], 7);

        self::assertSame(['user:5' => 0, 'user:9' => 1, 'role:24' => 0], $wanted);
    }
}
