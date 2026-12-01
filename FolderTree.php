<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo;

/**
 * The Knowledge Repo's folders as a tree (3.12.0): categories nest through
 * mdsg_krepo_cats.parent_id, file-system style.
 *
 * Built from the folder rows ONE reader can see, so a folder whose parent they
 * cannot see (a shared subfolder of somebody's unshared private folder) sits
 * at their top level. Pure: rows in, answers out. The repo has a dozen or so
 * folders, so paths and branches are walks in memory rather than SQL.
 *
 * The rules every move obeys live here too (placement_problem()): shelf and
 * private are two trees, a private folder only goes inside its owner's own,
 * nothing goes into itself or its own branch, and the system folder stays at
 * the top holding no folders.
 */
final class FolderTree
{
    public const ID = 'mdsg_krepo_cats_id';

    /** @var array<int, array> folder rows by id */
    private array $rows = [];

    /** @var array<int, list<int>> child ids by parent id (0 = top level) */
    private array $kids = [];

    /** @param list<array> $rows mdsg_krepo_cats rows: id, parent_id, title, is_private, user_id, sort_order, is_system */
    public function __construct(array $rows)
    {
        foreach ($rows as $row) {
            $this->rows[(int) $row[self::ID]] = $row;
        }

        foreach ($this->rows as $id => $row) {
            $this->kids[$this->parent_of($id)][] = $id;
        }

        foreach ($this->kids as &$ids) {
            usort($ids, fn(int $a, int $b): int => $this->compare($this->rows[$a], $this->rows[$b]));
        }
        unset($ids);
    }

    private function compare(array $a, array $b): int
    {
        return ((int) ($a['sort_order'] ?? 0) <=> (int) ($b['sort_order'] ?? 0))
            ?: strnatcasecmp((string) ($a['title'] ?? ''), (string) ($b['title'] ?? ''))
            ?: ((int) $a[self::ID] <=> (int) $b[self::ID]);
    }

    /** The parent this reader sees: 0 (the top) when there is none, or one they cannot see. */
    private function parent_of(int $id): int
    {
        $parent = (int) ($this->rows[$id]['parent_id'] ?? 0);

        return $parent !== $id && isset($this->rows[$parent]) ? $parent : 0;
    }

    public function has(int $id): bool
    {
        return isset($this->rows[$id]);
    }

    public function get(int $id): ?array
    {
        return $this->rows[$id] ?? null;
    }

    /** @return list<array> every folder, in no particular order */
    public function all(): array
    {
        return array_values($this->rows);
    }

    /** @return list<array> a folder's children (null = the top level), in sort order, then title */
    public function children(?int $id): array
    {
        return array_map(fn(int $kid): array => $this->rows[$kid], $this->kids[(int) $id] ?? []);
    }

    /** @return list<array> the folder and its ancestors, from the top down; [] for one not here */
    public function path(int $id): array
    {
        $path = [];
        $seen = [];

        while ($id !== 0 && isset($this->rows[$id]) && !isset($seen[$id])) {
            $seen[$id] = true;
            array_unshift($path, $this->rows[$id]);
            $id = $this->parent_of($id);
        }

        return $path;
    }

    /** @return list<int> the folder and every folder inside it, at any depth */
    public function branch(int $id): array
    {
        if (!isset($this->rows[$id])) {
            return [];
        }

        $out   = [];
        $queue = [$id];
        while ($queue) {
            $next = array_shift($queue);
            if (isset($out[$next])) {
                continue;
            }
            $out[$next] = true;
            foreach ($this->kids[$next] ?? [] as $kid) {
                $queue[] = $kid;
            }
        }

        return array_keys($out);
    }

    /** @param list<int> $ids @return list<int> every branch, joined */
    public function branches(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            foreach ($this->branch((int) $id) as $in) {
                $out[$in] = true;
            }
        }

        return array_keys($out);
    }

    /**
     * Depth-first, each row with its 'depth': the order a tree picker or an
     * indented checkbox list draws them in.
     *
     * @param ?callable $keep fn(array $row): bool — which top-level folders to start from
     * @return list<array>
     */
    public function flat(?callable $keep = null): array
    {
        $out  = [];
        $walk = function (int $parent, int $depth) use (&$walk, &$out, $keep): void {
            foreach ($this->kids[$parent] ?? [] as $id) {
                if ($depth === 0 && $keep !== null && !$keep($this->rows[$id])) {
                    continue;
                }
                if (isset($out[$id])) {
                    continue;
                }
                $out[$id] = $this->rows[$id] + ['depth' => $depth];
                $walk($id, $depth + 1);
            }
        };
        $walk(0, 0);

        return array_values($out);
    }

    /**
     * Why $folder may not go inside $parent (null = the top level), or null
     * when it may. $folder may be a new one (id 0) not in the tree yet.
     */
    public function placement_problem(array $folder, ?array $parent): ?string
    {
        if ($parent === null) {
            return null;
        }

        $id     = (int) ($folder[self::ID] ?? 0);
        $target = (int) $parent[self::ID];

        if (!empty($folder['is_system'])) {
            return 'This folder stays at the top level.';
        }
        if (!empty($parent['is_system'])) {
            return 'That folder cannot hold other folders.';
        }
        if ((int) !empty($folder['is_private']) !== (int) !empty($parent['is_private'])) {
            return 'Community folders and private folders are kept apart: a folder can only go inside one of its own kind.';
        }
        if (!empty($folder['is_private']) && (int) ($folder['user_id'] ?? 0) !== (int) ($parent['user_id'] ?? 0)) {
            return 'A private folder can only go inside its owner’s own private folders.';
        }
        if ($id !== 0 && in_array($target, $this->branch($id), true)) {
            return 'A folder cannot go inside itself or one of its own folders.';
        }

        return null;
    }
}
