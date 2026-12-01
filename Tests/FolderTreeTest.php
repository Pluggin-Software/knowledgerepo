<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use estuaries_modules\KnowledgeRepo\FolderTree;
use PHPUnit\Framework\TestCase;

/**
 * Folders nest (Knowledge Repo 3.12.0). FolderTree is the tree built from the
 * folder rows a reader can see: children, paths, branches, and the rules every
 * move obeys — two trees, no loops, the system folder stays put.
 */
final class FolderTreeTest extends TestCase
{
    private static function row(int $id, ?int $parent, string $title, bool $private = false, ?int $owner = null,
                                int $sort = 0, bool $system = false): array
    {
        return ['mdsg_krepo_cats_id' => $id, 'parent_id' => $parent, 'title' => $title, 'is_private' => (int) $private,
                'user_id' => $owner, 'sort_order' => $sort, 'is_system' => (int) $system];
    }

    /** Shelf: Software(1) > Adobe(2) > Acrobat(3); Software > Microsoft(4); Hardware(5). Private of 28: Minutes(10) > 2026(11). System(7). */
    private function tree(): FolderTree
    {
        return new FolderTree([
            self::row(2, 1, 'Adobe'),
            self::row(5, null, 'Hardware', sort: 2),
            self::row(1, null, 'Software', sort: 1),
            self::row(3, 2, 'Acrobat'),
            self::row(4, 1, 'Microsoft'),
            self::row(10, null, 'Minutes', true, 28),
            self::row(11, 10, '2026', true, 28),
            self::row(7, null, 'My Personal Articles', system: true),
        ]);
    }

    private static function ids(array $rows): array
    {
        return array_map(static fn(array $r): int => (int) $r['mdsg_krepo_cats_id'], $rows);
    }

    public function testChildrenAreInSortOrderThenTitle(): void
    {
        $t = $this->tree();

        self::assertSame([10, 7, 1, 5], self::ids($t->children(null)), 'sort_order, then title');
        self::assertSame([2, 4], self::ids($t->children(1)));
        self::assertSame([], self::ids($t->children(3)));
    }

    public function testAPathRunsFromTheTopDown(): void
    {
        self::assertSame([1, 2, 3], self::ids($this->tree()->path(3)));
        self::assertSame([], $this->tree()->path(99));
    }

    public function testABranchIsTheFolderAndEverythingInIt(): void
    {
        $t = $this->tree();

        self::assertEqualsCanonicalizing([1, 2, 3, 4], $t->branch(1));
        self::assertSame([3], $t->branch(3));
        self::assertEqualsCanonicalizing([10, 11, 1, 2, 3, 4], $t->branches([10, 1]));
    }

    public function testAFolderWhoseParentTheReaderCannotSeeSitsAtTheTop(): void
    {
        //a shared subfolder of somebody's private folder that is not shared
        $t = new FolderTree([self::row(11, 10, '2026', true, 28)]);

        self::assertSame([11], self::ids($t->children(null)));
        self::assertSame([11], self::ids($t->path(11)));
    }

    public function testBrokenDataCannotLoopForever(): void
    {
        $t = new FolderTree([self::row(1, 2, 'A'), self::row(2, 1, 'B')]);

        self::assertLessThanOrEqual(2, count($t->path(1)));
        self::assertEqualsCanonicalizing([1, 2], $t->branch(1));
    }

    public function testFlatListsDepthFirstWithDepth(): void
    {
        $flat = $this->tree()->flat(static fn(array $r): bool => !(int) $r['is_private'] && !(int) $r['is_system']);

        self::assertSame([1, 2, 3, 4, 5], self::ids($flat));
        self::assertSame([0, 1, 2, 1, 0], array_column($flat, 'depth'));
    }

    /* ---- the rules ---------------------------------------------------- */

    public function testTheTopLevelIsAlwaysAllowed(): void
    {
        $t = $this->tree();
        self::assertNull($t->placement_problem($t->get(3), null));
        self::assertNull($t->placement_problem(self::row(0, null, 'New', true, 28), null));
    }

    public function testShelfAndPrivateAreTwoTrees(): void
    {
        $t = $this->tree();

        self::assertNotNull($t->placement_problem($t->get(5), $t->get(10)), 'shelf into private');
        self::assertNotNull($t->placement_problem($t->get(11), $t->get(1)), 'private into shelf');
        self::assertNotNull($t->placement_problem(self::row(0, null, 'Mine', true, 99), $t->get(10)), "into someone else's private folder");
        self::assertNull($t->placement_problem(self::row(0, null, 'More', true, 28), $t->get(10)), 'into my own');
        self::assertNull($t->placement_problem($t->get(5), $t->get(2)), 'shelf into shelf');
    }

    public function testNothingMovesIntoItselfOrItsOwnBranch(): void
    {
        $t = $this->tree();

        self::assertNotNull($t->placement_problem($t->get(1), $t->get(1)));
        self::assertNotNull($t->placement_problem($t->get(1), $t->get(3)), 'into its grandchild');
        self::assertNull($t->placement_problem($t->get(3), $t->get(4)), 'a sideways move is fine');
    }

    public function testTheSystemFolderStaysAtTheTopAndHoldsNothing(): void
    {
        $t = $this->tree();

        self::assertNotNull($t->placement_problem($t->get(7), $t->get(1)));
        self::assertNotNull($t->placement_problem($t->get(5), $t->get(7)));
    }
}
