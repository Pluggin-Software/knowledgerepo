<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use Tests\Support\Paths;
use estuaries\Core;
use estuaries\Cron;
use estuaries_modules\KnowledgeRepo\ExternalShares;
use estuaries_modules\KnowledgeRepo\KnowledgeRepo;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Tests\Support\FakeDB;

/**
 * The Shared outside overview and its nightly pruning (3.17.0, Task 3).
 *
 * The screen (rout_sharedoutside, ajax_sharedoutside_table) and its one
 * action (submit_revoke_external) are [Knowledge Repo] Admin / site admin
 * only — every handler gates itself, the same as the rest of the module.
 * GuestSweepTest's reflection sweep covers a guest and a link visitor
 * automatically (both fail signed_in() before is_admin is even asked); this
 * file covers signed-out and signed-in-but-not-admin, the list itself, and
 * ExternalShares::prune().
 *
 * Calls are scripted in the order the code under test makes them (a FakeDB's
 * willReturn() is a FIFO per method name), rather than matched by SQL
 * fragment, so a test is not pinned to exact whitespace in the query text.
 *
 * Every time here is an offset from an injected clock: no test names a date.
 */
final class SharedOutsideTest extends TestCase
{

    private int $now;

    protected function setUp(): void
    {
        $this->now = time();
    }

    private function at(int $offset_seconds): string
    {
        return date('Y-m-d H:i:s', $this->now + $offset_seconds);
    }

    /* ------------------------------------------------------------- harness */

    private function repo(int $me, array $roles, bool $admin, $db): KnowledgeRepo
    {
        $core = $this->createStub(Core::class);
        $core->session           = $me ? ['user' => ['user_id' => $me], 'user_roles' => $roles] : ['user_roles' => []];
        $core->app_root          = sys_get_temp_dir();
        $core->config_root       = sys_get_temp_dir();
        $core->full_base_web_url = 'https://site.test';

        $repo = (new ReflectionClass(KnowledgeRepo::class))->newInstanceWithoutConstructor();
        $repo->core        = $core;
        $repo->db          = $db;
        $repo->post        = ['action' => 'ajax'];
        $repo->get         = [];
        $repo->is_admin    = $admin;
        $repo->module_path = Paths::module('KnowledgeRepo');
        //resolved, as it ordinarily is (KnowledgeRepoGuestHarness's id);
        //m2's tests override this to prove the unresolved-role path
        $repo->module_config = ['roles' => ['[Knowledge Repo] Admin' => 77]];
        $repo->links       = [
            'index'         => '/apps/knowledge-repo',
            'article'       => '/apps/knowledge-repo/article',
            'sharedoutside' => '/apps/knowledge-repo/sharedoutside',
        ];
        (new ReflectionProperty(KnowledgeRepo::class, 'me'))->setValue($repo, $me);
        (new ReflectionProperty(KnowledgeRepo::class, 'my_roles'))->setValue($repo, $roles);
        (new ReflectionProperty(KnowledgeRepo::class, 'external_shares'))->setValue($repo, new ExternalShares($db, fn(): int => $this->now));

        return $repo;
    }

    private function dbThatMustNotBeUsed(): FakeDB
    {
        return new class extends FakeDB {
            public function select($prepared_query, $value_array = [], $return_single_layer_array = false, $test = null): mixed
            {
                throw new \LogicException('a refused request must never touch the database: ' . $prepared_query);
            }
        };
    }

    /** One overview row, as the listing SQL would answer it. */
    private function row(array $over = []): array
    {
        return $over + [
            'mdsg_krepo_external_id' => 5,
            'kind'                   => 'guest',
            'target_type'            => 'article',
            'target_id'              => 40,
            'email'                  => 'pat@partner.org',
            'created_by'             => 28,
            'expires_at'             => $this->at(86400),
            'revoked_at'             => null,
            'last_used_at'           => null,
            'article_title'          => 'Printer notes',
            'folder_title'           => null,
            'creator_name'           => 'Kevin Bruce',
            'views'                  => 0,
        ];
    }

    /** Queue the overview query's two selects: the COUNT, then the page of rows (skipped when $total is 0). */
    private function queueOverview(FakeDB $db, int $total, array $rows = []): void
    {
        $db->willReturn('select', ['c' => $total]);
        if ($total > 0) {
            $db->willReturn('select', $rows);
        }
    }

    /* ------------------------------------------------------------ refusals */

    public function testASignedOutRequestReachesNothing(): void
    {
        $repo = $this->repo(0, [], false, $this->dbThatMustNotBeUsed());

        $this->assertStringContainsString('Sign in', $repo->rout_sharedoutside());
        $this->assertStringContainsString('Sign in', $repo->ajax_sharedoutside_table([], ['q' => 'oyster']));
        $this->assertStringContainsString('Sign in', $repo->submit_revoke_external([], ['external_id' => 1]));
    }

    /** Signed in — a manager, a reader, anybody — but not an admin: told, and nothing is touched. */
    public function testASignedInNonAdminReachesNothing(): void
    {
        $repo = $this->repo(28, [3], false, $this->dbThatMustNotBeUsed());

        foreach ([
            $repo->rout_sharedoutside(),
            $repo->ajax_sharedoutside_table([], ['q' => 'oyster']),
            $repo->submit_revoke_external([], ['external_id' => 1]),
        ] as $out) {
            $this->assertStringContainsString('Knowledge Repo admin', $out);
        }
    }

    /* ----------------------------------------------------------- the table */

    public function testAnAdminSeesTheLiveShares(): void
    {
        $db = new FakeDB();
        $this->queueOverview($db, 1, [$this->row()]);
        $repo = $this->repo(28, [3], true, $db);

        $out = $repo->ajax_sharedoutside_table([], []);

        $this->assertStringContainsString('Printer notes', $out);
        $this->assertStringContainsString('Guest: pat@partner.org', $out);
        $this->assertStringContainsString('Kevin Bruce', $out);
        //M6: the ⋯ menu's Revoke asks for confirmation, through the
        //framework's data-confirm (html_element_post reads it and shows
        //window.confirm() before posting; never an inline onclick confirm)
        $this->assertStringContainsString('data-confirm="Revoke this share', $out);

        $count = $db->callsTo('select')[0];
        $this->assertStringContainsString('revoked_at IS NULL AND e.expires_at > :now', $count['query']);
        $this->assertArrayNotHasKey('cutoff', $count['params'], 'the live tab never asks for the 90-day cutoff');
        //I1: bound to the module's own injected clock, not a time() of this
        //query's own
        $this->assertSame($this->at(0), $count['params']['now']);
    }

    /**
     * I1 regression: shared_outside_table() used to read time() for itself,
     * racing the second boundary against the clock injected into
     * ExternalShares. Advancing the fake clock far past real wall-clock time
     * (still an offset from time(), never a named date) proves the bound
     * 'now' can only have come from the injected clock.
     */
    public function testTheOverviewUsesTheInjectedClockNotItsOwnRealTime(): void
    {
        $this->now += 365 * 86400;
        $db = new FakeDB();
        $this->queueOverview($db, 0);
        $repo = $this->repo(28, [3], true, $db);

        $repo->ajax_sharedoutside_table([], []);

        $count = $db->callsTo('select')[0];
        $this->assertSame($this->at(0), $count['params']['now']);
    }

    /** M4: the listing is named columns, never e.* — the token columns must not reach PHP at all. */
    public function testTheListingNeverSelectsTheTokenColumns(): void
    {
        $db = new FakeDB();
        $this->queueOverview($db, 1, [$this->row()]);
        $repo = $this->repo(28, [3], true, $db);

        $repo->ajax_sharedoutside_table([], []);

        $rows = $db->callsTo('select')[1];
        $this->assertStringNotContainsString('e.*', $rows['query']);
        $this->assertStringNotContainsString('token_hash', $rows['query']);
        $this->assertStringNotContainsString('token_sealed', $rows['query']);
    }

    /** The dead tab asks a different question: revoked or expired, within the last 90 days. */
    public function testTheDeadTabAsksForRevokedOrExpiredWithinNinetyDays(): void
    {
        $db = new FakeDB();
        $this->queueOverview($db, 0);
        $repo = $this->repo(28, [3], true, $db);

        $repo->ajax_sharedoutside_table([], ['dead' => '1']);

        $count = $db->callsTo('select')[0];
        $this->assertStringContainsString('e.revoked_at IS NOT NULL AND e.revoked_at >= :cutoff', $count['query']);
        $this->assertSame($this->at(-90 * 86400), $count['params']['cutoff']);
    }

    /** A guest's address, an article title and the creator's name are all searched over Search::where(). */
    public function testSearchIsThroughSearchWhereNotAHandRolledLike(): void
    {
        $db = new FakeDB();
        $this->queueOverview($db, 0);
        $repo = $this->repo(28, [3], true, $db);

        $repo->ajax_sharedoutside_table([], ['q' => 'oyster reef']);

        $count = $db->callsTo('select')[0];
        //two words: both must appear, Search::where's AND-of-words semantics
        $this->assertStringContainsString(' AND ', $count['query']);
        $this->assertStringContainsString('COALESCE(a.title, c.title)', $count['query']);
        $this->assertStringNotContainsString('%oyster reef%', $count['query'], 'never one hand-rolled LIKE over the whole phrase');
    }

    /** An unknown sort key falls back to the default rather than reaching the SQL. */
    public function testAnUnknownSortKeyFallsBackToTheDefault(): void
    {
        $db = new FakeDB();
        $this->queueOverview($db, 1, [$this->row()]);
        $repo = $this->repo(28, [3], true, $db);

        $repo->ajax_sharedoutside_table([], ['sort' => 'DROP TABLE users; --', 'dir' => 'desc']);

        $rows = $db->callsTo('select')[1];
        $this->assertStringContainsString('ORDER BY e.expires_at', $rows['query'], 'the default sort column, not the unknown key');
        $this->assertStringNotContainsString('DROP TABLE', $rows['query']);
    }

    /** A known sort key is looked up through the whitelist, never used as a column name. */
    public function testAKnownSortKeyUsesItsWhitelistedColumn(): void
    {
        $db = new FakeDB();
        $this->queueOverview($db, 1, [$this->row()]);
        $repo = $this->repo(28, [3], true, $db);

        $repo->ajax_sharedoutside_table([], ['sort' => 'creator', 'dir' => 'asc']);

        $rows = $db->callsTo('select')[1];
        $this->assertStringContainsString("ORDER BY TRIM(CONCAT_WS(' ', u.user_first, u.user_last)) ASC", $rows['query']);
    }

    /** Typing a search while on page 9 of a filtered set of 3 shows page 1, not an empty page. */
    public function testPagingIsClampedAfterFiltering(): void
    {
        $db = new FakeDB();
        //three results, one page at 25 a page
        $this->queueOverview($db, 3, [$this->row()]);
        $repo = $this->repo(28, [3], true, $db);

        $repo->ajax_sharedoutside_table([], ['page' => 9, 'q' => 'printer']);

        $rows = $db->callsTo('select')[1];
        $this->assertStringContainsString('OFFSET 0', $rows['query'], 'clamped to the one page there is');
    }

    /** A guest whose author has moved on, and a link whose creator has lost the admin role, are both flagged. */
    public function testAShareWhoseCreatorMayNoLongerManageItIsInactive(): void
    {
        $db = new FakeDB();
        $this->queueOverview($db, 2, [
            $this->row(['mdsg_krepo_external_id' => 5, 'kind' => 'guest']),
            $this->row(['mdsg_krepo_external_id' => 6, 'kind' => 'link', 'email' => null]),
        ]);
        //creator_may_manage()'s account lookup, for each row: not found, so it fails closed
        $db->willReturn('select', []);
        $db->willReturn('select', []);
        $repo = $this->repo(28, [3], true, $db);

        $out = $repo->ajax_sharedoutside_table([], []);

        $this->assertSame(2, substr_count($out, 'krepo-share-inactive-badge'), 'one inactive badge per row');
    }

    /** A share whose creator can still manage it is not flagged. */
    public function testAShareWhoseCreatorStillManagesItIsNotInactive(): void
    {
        $db = new FakeDB();
        $this->queueOverview($db, 1, [$this->row(['mdsg_krepo_external_id' => 5, 'kind' => 'guest', 'created_by' => 28])]);
        //the account exists and is active
        $db->willReturn('select', ['user_id' => 28]);
        //the article is the creator's own, so creator_may_manage() returns true without a second query
        $db->willReturn('select', ['user_id' => 28, 'is_private' => 0, 'deleted' => 0]);
        $repo = $this->repo(28, [3], true, $db);

        $out = $repo->ajax_sharedoutside_table([], []);

        $this->assertStringNotContainsString('krepo-share-inactive-badge', $out);
    }

    /* --------------------------------------------------------------- revoke */

    public function testRevokingAGuestShareCallsRevoke(): void
    {
        $db = new FakeDB();
        $db->willReturn('select', $this->row(['mdsg_krepo_external_id' => 5, 'kind' => 'guest']));
        $this->queueOverview($db, 0);
        $repo = $this->repo(28, [1], true, $db);

        $out = $repo->submit_revoke_external([], ['external_id' => 5]);

        $revoke = $db->callsTo('update')[0];
        $this->assertStringContainsString('revoked_at = :now', $revoke['query']);
        $this->assertStringNotContainsString('token_sealed', $revoke['query'], 'a guest row has no sealed token to clear');
        $this->assertSame(['now' => $this->at(0), 'by' => 28, 'id' => 5], $revoke['params']);
        $this->assertStringContainsString('no longer works', $out);
    }

    public function testRevokingALinkAlsoClearsItsSealedToken(): void
    {
        $db = new FakeDB();
        $db->willReturn('select', $this->row(['mdsg_krepo_external_id' => 6, 'kind' => 'link', 'email' => null]));
        $this->queueOverview($db, 0);
        $repo = $this->repo(28, [1], true, $db);

        $repo->submit_revoke_external([], ['external_id' => 6]);

        $revoke = $db->callsTo('update')[0];
        $this->assertStringContainsString('token_sealed = NULL', $revoke['query']);
        $this->assertStringContainsString("kind = 'link'", $revoke['query']);
        $this->assertSame(['now' => $this->at(0), 'by' => 28, 'id' => 6], $revoke['params']);
    }

    /** A non-existent or already-revoked id is refused: nothing written, and the table says so. */
    public function testRevokingAMissingOrAlreadyRevokedShareIsRefused(): void
    {
        $db = new FakeDB();
        $db->willReturn('select', []);
        $this->queueOverview($db, 0);
        $repo = $this->repo(28, [1], true, $db);

        $out = $repo->submit_revoke_external([], ['external_id' => 999]);

        $this->assertSame([], $db->callsTo('update'), 'nothing is revoked twice');
        $this->assertStringContainsString('no longer live', $out);
    }

    /* ------------------------------------------------------------- the cron */

    /** The declaration resolves to a real, public, callable method — read from disk, no database touched. */
    public function testTheCronDeclarationResolvesToARealMethod(): void
    {
        $web = Paths::web();

        $declared = Cron::declared($web, true);

        $this->assertArrayHasKey('krepo_prune_external', $declared);
        $entry = $declared['krepo_prune_external'];
        $this->assertNull($entry['problem'], (string) $entry['problem']);
        $this->assertSame(KnowledgeRepo::class, $entry['use_class']);
        $this->assertTrue(method_exists($entry['use_class'], $entry['method']));
        $this->assertTrue((new \ReflectionMethod($entry['use_class'], $entry['method']))->isPublic());
    }

    public function testTheCronMethodReportsCounts(): void
    {
        $db = new FakeDB();
        //no live links to check, so the closure is never asked anything
        $db->willReturn('select', []);
        $db->willReturn('select', ['c' => 0]);
        $db->willReturn('select', ['c' => 0]);
        $db->willReturn('select', ['c' => 0]);
        $db->willReturn('select', ['c' => 0]);
        $repo = $this->repo(0, [], false, $db);

        $out = $repo->cron_prune_external();

        $this->assertStringContainsString('0 link(s) withdrawn', $out);
        $this->assertStringContainsString('0 expired link(s)', $out);
        $this->assertStringContainsString('0 share(s)', $out);
        $this->assertStringContainsString('0 older view(s)', $out);
    }

    /**
     * m2: an unresolved [Knowledge Repo] Admin role id must never reach
     * holds_admin_role()'s roles-1-and-2-only fallback through the nightly
     * job — that would fail every plain KR admin's links and revoke them
     * for good. Step 1 is skipped entirely (no SELECT at all: only four of
     * the five calls happen), and the summary says so.
     */
    public function testTheCronSkipsStep1WhenTheRoleHasNotResolved(): void
    {
        $db = new FakeDB();
        $db->willReturn('select', ['c' => 0]);
        $db->willReturn('select', ['c' => 0]);
        $db->willReturn('select', ['c' => 0]);
        $db->willReturn('select', ['c' => 0]);
        $repo = $this->repo(0, [], false, $db);
        $repo->module_config = [];

        $out = $repo->cron_prune_external();

        $this->assertCount(4, $db->callsTo('select'), 'step 1 makes no SELECT at all when skipped');
        $this->assertStringContainsString('creator-check withdrawal was SKIPPED', $out);
        $this->assertStringContainsString('[Knowledge Repo] Admin', $out);
        $this->assertStringNotContainsString('link(s) withdrawn', $out);
    }

    /** The ordinary case: the role resolves, so step 1 runs and the summary names a count, not a skip. */
    public function testTheCronRunsStep1WhenTheRoleResolves(): void
    {
        $db = new FakeDB();
        $db->willReturn('select', []);
        $db->willReturn('select', ['c' => 0]);
        $db->willReturn('select', ['c' => 0]);
        $db->willReturn('select', ['c' => 0]);
        $db->willReturn('select', ['c' => 0]);
        $repo = $this->repo(0, [], false, $db);
        //the harness's default role (77) — explicit here for the contrast with the test above

        $out = $repo->cron_prune_external();

        $this->assertCount(5, $db->callsTo('select'), 'step 1 runs its SELECT when the role resolves');
        $this->assertStringContainsString('0 link(s) withdrawn', $out);
        $this->assertStringNotContainsString('SKIPPED', $out);
    }

    /* ===================================================================
     * ExternalShares::prune() — the nightly sweep itself
     * =================================================================== */

    private function shares(FakeDB $db): ExternalShares
    {
        return new ExternalShares($db, fn(): int => $this->now);
    }

    /**
     * Queue prune()'s five selects, in the order the method makes them:
     * the live links to re-check, then the four counts.
     */
    private function queuePrune(FakeDB $db, array $live_links = [], int $unsealed = 0, int $rows_deleted = 0, int $rows_log_deleted = 0, int $log_trimmed = 0): void
    {
        $db->willReturn('select', $live_links);
        $db->willReturn('select', ['c' => $unsealed]);
        $db->willReturn('select', ['c' => $rows_deleted]);
        $db->willReturn('select', ['c' => $rows_log_deleted]);
        $db->willReturn('select', ['c' => $log_trimmed]);
    }

    /** A live link whose creator can no longer vouch for it is withdrawn now, and nothing else is. */
    public function testALiveLinkItsCreatorMayNoLongerVouchForIsWithdrawn(): void
    {
        $db = new FakeDB();
        $ok_link  = $this->row(['mdsg_krepo_external_id' => 1, 'kind' => 'link', 'created_by' => 28]);
        $bad_link = $this->row(['mdsg_krepo_external_id' => 2, 'kind' => 'link', 'created_by' => 50]);
        $this->queuePrune($db, [$ok_link, $bad_link]);

        $asked = [];
        $result = $this->shares($db)->prune(function (array $row) use (&$asked): bool {
            $asked[] = (int) $row['mdsg_krepo_external_id'];

            return (int) $row['created_by'] === 28;
        });

        $this->assertSame([1, 2], $asked, 'every live link is asked');
        $this->assertSame(1, $result['links_revoked']);

        $revokes = array_values(array_filter($db->callsTo('update'), fn($u) => str_contains($u['query'], "kind = 'link'")
            && str_contains($u['query'], 'revoked_at = :now')));
        $this->assertCount(1, $revokes);
        $this->assertSame(2, $revokes[0]['params']['id']);
        $this->assertStringContainsString('token_sealed = NULL', $revokes[0]['query']);
        //M1: credited to the system (0), never the creator who did not act here
        $this->assertSame(0, $revokes[0]['params']['by']);
    }

    /**
     * m4: step 1's SELECT and step 2's UPDATE both carry kind = 'link', so
     * the sweep can never read or write a guest row. (Steps 3/4 — the
     * 90-day delete and the 365-day trim — are deliberately not scoped to a
     * kind; that is lifecycle 5's own rule, pinned by
     * testEveryShareSLogIsTrimmedToAYear's "not scoped to dead shares".)
     */
    public function testStep1AndStep2AreScopedToLinksOnly(): void
    {
        $db = new FakeDB();
        $this->queuePrune($db, [], unsealed: 1);

        $this->shares($db)->prune(fn(array $row): bool => true);

        $select = $db->callsTo('select')[0];
        $this->assertStringContainsString("kind = 'link'", $select['query']);

        $unseal = array_values(array_filter(
            $db->callsTo('update'),
            fn($u) => str_contains($u['query'], 'token_sealed = NULL') && str_contains($u['query'], 'expires_at <= :now') && !str_contains($u['query'], 'revoked_at')
        ))[0];
        $this->assertStringContainsString("kind = 'link'", $unseal['query']);
    }

    /** Step 1 is skipped entirely — not even its SELECT runs — when the caller has no working creator check (m2). */
    public function testANullClosureSkipsStep1Entirely(): void
    {
        $db = new FakeDB();
        //only steps 2–4's four selects are queued: a fifth (step 1's) would
        //starve the FIFO and surface as an unrelated wrong answer, which is
        //the point — step 1 must not ask for one at all
        $db->willReturn('select', ['c' => 0]);
        $db->willReturn('select', ['c' => 0]);
        $db->willReturn('select', ['c' => 0]);
        $db->willReturn('select', ['c' => 0]);

        $result = $this->shares($db)->prune(null);

        $this->assertSame(0, $result['links_revoked']);
        $this->assertCount(4, $db->callsTo('select'));
        $this->assertSame([], array_filter(
            $db->callsTo('update'),
            fn($u) => str_contains($u['query'], 'revoked_at = :now') && str_contains($u['query'], "kind = 'link'")
        ), 'no link is revoked when step 1 never ran');
    }

    /** No live link fails the check: nothing is revoked, and the count says so. */
    public function testNoLiveLinkNeedsWithdrawingReportsZero(): void
    {
        $db = new FakeDB();
        $this->queuePrune($db, [$this->row(['mdsg_krepo_external_id' => 1, 'kind' => 'link'])]);

        $result = $this->shares($db)->prune(fn(array $row): bool => true);

        $this->assertSame(0, $result['links_revoked']);
        $this->assertSame([], array_filter(
            $db->callsTo('update'),
            fn($u) => str_contains($u['query'], 'revoked_at = :now') && str_contains($u['query'], "kind = 'link'")
        ));
    }

    /** An expired link's sealed token is dropped now, counted before the UPDATE runs. */
    public function testAnExpiredLinksSealedTokenIsClearedImmediately(): void
    {
        $db = new FakeDB();
        $this->queuePrune($db, [], unsealed: 4);

        $result = $this->shares($db)->prune(fn(array $row): bool => true);

        $this->assertSame(4, $result['links_unsealed']);
        $clear = array_values(array_filter(
            $db->callsTo('update'),
            fn($u) => str_contains($u['query'], 'token_sealed = NULL') && str_contains($u['query'], 'expires_at <= :now') && !str_contains($u['query'], 'revoked_at')
        ));
        $this->assertCount(1, $clear);
        $this->assertSame(['now' => $this->at(0)], $clear[0]['params']);
    }

    /** Exactly the rows dead more than 90 days, and their log rows, are deleted — counted first. */
    public function testRowsDeadMoreThanNinetyDaysAreDeletedWithTheirLogs(): void
    {
        $db = new FakeDB();
        $this->queuePrune($db, [], rows_deleted: 7, rows_log_deleted: 20);

        $result = $this->shares($db)->prune(fn(array $row): bool => true);

        $this->assertSame(7, $result['rows_deleted']);
        $this->assertSame(20, $result['rows_log_deleted']);

        $cutoff = $this->at(-90 * 86400);

        $log_delete = array_values(array_filter($db->callsTo('delete'), fn($d) => str_contains($d['query'], 'DELETE l FROM mdsg_krepo_external_log')));
        $this->assertCount(1, $log_delete);
        $this->assertSame(['cutoff' => $cutoff], $log_delete[0]['params']);

        $row_delete = array_values(array_filter($db->callsTo('delete'), fn($d) => str_starts_with(trim($d['query']), 'DELETE FROM mdsg_krepo_external') && !str_contains($d['query'], '_log')));
        $this->assertCount(1, $row_delete);
        $this->assertSame(['cutoff' => $cutoff], $row_delete[0]['params']);

        //both the deletion's WHERE and the count's WHERE ask the identical question
        $this->assertStringContainsString('revoked_at IS NOT NULL AND revoked_at <= :cutoff', $row_delete[0]['query']);
        $this->assertStringContainsString('revoked_at IS NULL AND expires_at <= :cutoff', $row_delete[0]['query']);
    }

    /** The cutoff bound is exactly 90 days from the injected clock, never a hand-rolled date. */
    public function testTheCutoffIsExactlyNinetyDaysAgo(): void
    {
        $db = new FakeDB();
        $this->queuePrune($db);

        $this->shares($db)->prune(fn(array $row): bool => true);

        $expected = $this->at(-90 * 86400);
        foreach (array_merge($db->callsTo('select'), $db->callsTo('delete')) as $call) {
            //the log trim (select and delete alike) asks the 365-day cutoff instead
            if (array_key_exists('cutoff', $call['params']) && !str_contains($call['query'], 'date_viewed')) {
                $this->assertSame($expected, $call['params']['cutoff']);
            }
        }
    }

    /** Every share's log — live ones included — is trimmed to the last year, never only the dead ones'. */
    public function testEveryShareSLogIsTrimmedToAYear(): void
    {
        $db = new FakeDB();
        $this->queuePrune($db, [], log_trimmed: 112);

        $result = $this->shares($db)->prune(fn(array $row): bool => true);

        $this->assertSame(112, $result['log_trimmed']);

        $trim = array_values(array_filter(
            $db->callsTo('delete'),
            fn($d) => str_starts_with(trim($d['query']), 'DELETE FROM mdsg_krepo_external_log WHERE date_viewed')
        ));
        $this->assertCount(1, $trim);
        $this->assertSame(['cutoff' => $this->at(-365 * 86400)], $trim[0]['params']);
        //not scoped to dead shares: no revoked/expired condition, and no join to external_id
        $this->assertStringNotContainsString('revoked_at', $trim[0]['query']);
        $this->assertStringNotContainsString('external_id IN', $trim[0]['query']);
    }

    public function testPruneReturnsAllFiveCounts(): void
    {
        $db = new FakeDB();
        $this->queuePrune($db);

        $result = $this->shares($db)->prune(fn(array $row): bool => true);

        $this->assertSame(
            ['links_revoked', 'links_unsealed', 'rows_deleted', 'rows_log_deleted', 'log_trimmed'],
            array_keys($result)
        );
        $this->assertSame([0, 0, 0, 0, 0], array_values($result));
    }
}
