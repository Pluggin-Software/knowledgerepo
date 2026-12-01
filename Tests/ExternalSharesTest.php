<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use Tests\Support\Paths;
use estuaries_modules\KnowledgeRepo\ExternalShares;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeDB;

/**
 * Outside shares (3.16.0): the store behind named guests.
 *
 * The clock is injected, so no test names a date: every time here is an offset
 * from NOW, whatever NOW happens to be.
 */
final class ExternalSharesTest extends TestCase
{

    /** Some fixed moment; only offsets from it matter. */
    private int $now;

    protected function setUp(): void
    {
        $this->now = time();
    }

    private function shares(FakeDB $db): ExternalShares
    {
        return new ExternalShares($db, fn(): int => $this->now);
    }

    private function at(int $offset_seconds): string
    {
        return date('Y-m-d H:i:s', $this->now + $offset_seconds);
    }

    /** A guest share row as the table holds it. */
    private function row(array $over = []): array
    {
        return $over + [
            'mdsg_krepo_external_id' => 5,
            'kind'                   => 'guest',
            'target_type'            => 'article',
            'target_id'              => 40,
            'email'                  => 'pat@partner.org',
            'token_hash'             => str_repeat('a', 64),
            'created_by'             => 28,
            'expires_at'             => $this->at(86400),
            'revoked_at'             => null,
            'revoked_by'             => null,
            'last_used_at'           => null,
        ];
    }

    /** Every value bound to any statement, flattened. */
    private function every_param(FakeDB $db): array
    {
        $out = [];
        array_walk_recursive($db->calls, function ($v) use (&$out) {
            $out[] = $v;
        });

        return $out;
    }

    // ---- tokens -----------------------------------------------------------

    public function testATokenIs32BytesOfBase64urlWithNoPadding(): void
    {
        $token = ExternalShares::new_token();

        self::assertSame(43, strlen($token));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $token);
        self::assertNotSame($token, ExternalShares::new_token());
        self::assertSame(hash('sha256', $token), ExternalShares::hash($token));
    }

    public function testAnInvitationStoresTheHashAndNeverTheToken(): void
    {
        $db = new FakeDB();
        $db->willReturn('insert', 77);

        $made = $this->shares($db)->invite_guest('article', 40, '  Pat@Partner.ORG ', 30, 28);

        self::assertSame(['id' => 77, 'token' => $made['token'], 'renewed' => false], $made);
        self::assertNotContains($made['token'], $this->every_param($db));
        foreach ($db->calls as $call) {
            self::assertStringNotContainsString($made['token'], $call['query']);
        }

        $insert = $db->callsTo('insert')[0];
        self::assertSame(hash('sha256', $made['token']), $insert['params']['token_hash']);
        self::assertSame('pat@partner.org', $insert['params']['email']);
        self::assertSame($this->at(30 * 86400), $insert['params']['expires_at']);
        self::assertSame(28, $insert['params']['created_by']);
        self::assertStringContainsString("'guest'", $insert['query']);
    }

    public function testABadAddressIsRefused(): void
    {
        $db = new FakeDB();

        $this->expectException(\InvalidArgumentException::class);
        $this->shares($db)->invite_guest('article', 40, 'not an address', 30, 28);
    }

    public function testOnlyTheOfferedExpiriesAreAccepted(): void
    {
        foreach (ExternalShares::EXPIRY_DAYS as $days) {
            $db = new FakeDB();
            $this->shares($db)->invite_guest('article', 40, 'pat@partner.org', $days, 28);
            self::assertSame($this->at($days * 86400), $db->callsTo('insert')[0]['params']['expires_at']);
        }
        self::assertContains(ExternalShares::DEFAULT_DAYS, ExternalShares::EXPIRY_DAYS);

        $this->expectException(\InvalidArgumentException::class);
        $this->shares(new FakeDB())->invite_guest('article', 40, 'pat@partner.org', 14, 28);
    }

    public function testOnlyArticlesAndFoldersCanBeShared(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->shares(new FakeDB())->invite_guest('user', 40, 'pat@partner.org', 30, 28);
    }

    public function testInvitingTheSameAddressAgainRenewsTheOneRow(): void
    {
        $db = new FakeDB();
        $db->answerByQuery(['FROM mdsg_krepo_external' => [['mdsg_krepo_external_id' => 5]]]);

        $made = $this->shares($db)->invite_guest('category', 9, 'pat@partner.org', 90, 31);

        self::assertSame(['id' => 5, 'token' => $made['token'], 'renewed' => true], $made);
        self::assertSame([], $db->callsTo('insert'));

        $update = $db->callsTo('update');
        self::assertCount(1, $update);
        self::assertStringContainsString('revoked_at = NULL', $update[0]['query']);
        self::assertStringContainsString('revoked_by = NULL', $update[0]['query']);
        self::assertSame(hash('sha256', $made['token']), $update[0]['params']['hash']);
        self::assertSame($this->at(90 * 86400), $update[0]['params']['expires']);
        self::assertSame(5, $update[0]['params']['id']);
        self::assertNotContains($made['token'], $this->every_param($db));

        $lookup = $db->callsTo('select')[0];
        self::assertSame(
            ['type' => 'category', 'target' => 9, 'email' => 'pat@partner.org'],
            $lookup['params']
        );
    }

    // ---- revoke / renew / find --------------------------------------------

    public function testRevokeStampsWhoAndWhen(): void
    {
        $db = new FakeDB();
        $this->shares($db)->revoke(5, 28);

        $u = $db->callsTo('update')[0];
        self::assertStringContainsString('revoked_at = :now', $u['query']);
        self::assertSame(['now' => $this->at(0), 'by' => 28, 'id' => 5], $u['params']);
    }

    public function testRenewMovesTheExpiryFromNow(): void
    {
        $db = new FakeDB();
        $this->shares($db)->renew(5, 7);

        $u = $db->callsTo('update')[0];
        self::assertSame(['expires' => $this->at(7 * 86400), 'id' => 5], $u['params']);

        $this->expectException(\InvalidArgumentException::class);
        $this->shares($db)->renew(5, 3);
    }

    public function testRenewByAManagerTakesTheShareOver(): void
    {
        $db = new FakeDB();
        $this->shares($db)->renew(5, 30, 41);

        $u = $db->callsTo('update')[0];
        self::assertStringContainsString('created_by = :by', $u['query']);
        self::assertSame(['expires' => $this->at(30 * 86400), 'by' => 41, 'id' => 5], $u['params']);
        self::assertStringNotContainsString('token_hash', $u['query'], 'a renewal keeps the link the guest has');
    }

    public function testATokenFindsItsLiveShareByHash(): void
    {
        $db = new FakeDB();
        $db->willReturn('select', [$this->row()]);

        $found = $this->shares($db)->find_guest_by_token('the-token');

        self::assertSame(5, $found['mdsg_krepo_external_id']);
        $q = $db->callsTo('select')[0];
        self::assertSame(hash('sha256', 'the-token'), $q['params']['hash']);
        self::assertNotContains('the-token', $this->every_param($db));
    }

    public function testARevokedOrExpiredOrMissingTokenFindsNothing(): void
    {
        foreach ([
            [$this->row(['revoked_at' => $this->at(-60)])],
            [$this->row(['expires_at' => $this->at(-1)])],
            [$this->row(['expires_at' => $this->at(0)])],
            [],
        ] as $answer) {
            $db = new FakeDB();
            $db->willReturn('select', $answer);
            self::assertNull($this->shares($db)->find_guest_by_token('the-token'));
        }

        self::assertNull($this->shares(new FakeDB())->find_guest_by_token(''));
    }

    public function testTheDialogListsLiveAndExpiredGuestsButNotRevokedOnes(): void
    {
        $db = new FakeDB();
        $db->willReturn('select', [
            $this->row(['mdsg_krepo_external_id' => 1, 'email' => 'a@x.org']),
            $this->row(['mdsg_krepo_external_id' => 2, 'email' => 'b@x.org', 'expires_at' => $this->at(-3600)]),
        ]);

        $guests = $this->shares($db)->guests_for('article', 40);

        self::assertSame([1, 2], array_column($guests, 'id'));
        self::assertSame([false, true], array_column($guests, 'expired'));
        self::assertSame(['id', 'email', 'expires_at', 'last_used_at', 'expired', 'created_by'], array_keys($guests[0]));
        //created_by: the dialog asks whether the outside door would still honor it
        self::assertSame(28, $guests[0]['created_by']);
        self::assertStringContainsString('revoked_at IS NULL', $db->callsTo('select')[0]['query']);
    }

    // ---- guest_may_read ----------------------------------------------------

    /**
     * A database for guest_may_read: the article's deleted flag, the guest's
     * share rows, and which folders the article is filed in.
     */
    private function reading(array $shares, int $deleted = 0, array $in_folders = []): FakeDB
    {
        $db = new FakeDB();
        $db->answerByQuery([
            'FROM mdsg_krepo_cats_lu' => fn(array $p) => [
                'c' => in_array((int) $p['folder'], $in_folders, true) ? 1 : 0,
            ],
            'FROM mdsg_krepo_external' => $shares,
            'FROM mdsg_krepo '        => $deleted < 0 ? [] : ['deleted' => $deleted],
        ]);

        return $db;
    }

    private function may(FakeDB $db, bool $creator_ok = true): ?int
    {
        return $this->shares($db)->guest_may_read('Pat@Partner.org', 40, fn(array $r): bool => $creator_ok);
    }

    public function testADirectShareLetsTheGuestRead(): void
    {
        $db = $this->reading([$this->row()]);

        self::assertSame(5, $this->may($db));

        $q = array_values(array_filter($db->callsTo('select'), fn($c) => str_contains($c['query'], 'mdsg_krepo_external')))[0];
        self::assertSame('pat@partner.org', $q['params']['email']);
    }

    public function testAShareOfAnotherArticleDoesNot(): void
    {
        self::assertNull($this->may($this->reading([$this->row(['target_id' => 41])])));
    }

    public function testAFolderShareCoversAnArticleFiledInItNow(): void
    {
        $folder = $this->row(['mdsg_krepo_external_id' => 8, 'target_type' => 'category', 'target_id' => 9]);

        self::assertSame(8, $this->may($this->reading([$folder], 0, [9])));
    }

    public function testAnArticleThatLeftTheFolderIsClosed(): void
    {
        $folder = $this->row(['target_type' => 'category', 'target_id' => 9]);

        self::assertNull($this->may($this->reading([$folder], 0, [12])));
    }

    public function testRevokedExpiredOrDeletedIsClosed(): void
    {
        self::assertNull($this->may($this->reading([$this->row(['revoked_at' => $this->at(-5)])])));
        self::assertNull($this->may($this->reading([$this->row(['expires_at' => $this->at(-5)])])));
        self::assertNull($this->may($this->reading([$this->row()], 1)));
        self::assertNull($this->may($this->reading([$this->row()], -1)), 'an article that is not there');
    }

    public function testASharerWhoLostTheRightToManageClosesIt(): void
    {
        $seen = [];
        $db   = $this->reading([$this->row()]);
        $id   = $this->shares($db)->guest_may_read('pat@partner.org', 40, function (array $r) use (&$seen): bool {
            $seen[] = $r['created_by'];

            return false;
        });

        self::assertNull($id);
        self::assertSame([28], $seen);
    }

    public function testTheFirstShareWhoseSharerStillManagesItWins(): void
    {
        $db = $this->reading([
            $this->row(['mdsg_krepo_external_id' => 5, 'created_by' => 50]),
            $this->row(['mdsg_krepo_external_id' => 6, 'target_type' => 'category', 'target_id' => 9, 'created_by' => 28]),
        ], 0, [9]);

        $id = $this->shares($db)->guest_may_read('pat@partner.org', 40, fn(array $r): bool => $r['created_by'] === 28);

        self::assertSame(6, $id);
    }

    public function testTheGuestsFoldersAreItsLiveFolderShares(): void
    {
        $db = new FakeDB();
        $db->willReturn('select', [
            $this->row(['mdsg_krepo_external_id' => 8, 'target_type' => 'category', 'target_id' => 9, 'folder_title' => 'Plans']),
            $this->row(['mdsg_krepo_external_id' => 9, 'target_type' => 'category', 'target_id' => 10, 'expires_at' => $this->at(-1)]),
            $this->row(['mdsg_krepo_external_id' => 10, 'target_type' => 'category', 'target_id' => 11, 'created_by' => 50]),
        ]);

        $folders = $this->shares($db)->guest_folders('pat@partner.org', fn(array $r): bool => $r['created_by'] === 28);

        self::assertSame([8], array_column($folders, 'mdsg_krepo_external_id'));
        $q = $db->callsTo('select')[0];
        self::assertStringContainsString("target_type = 'category'", $q['query']);
        self::assertStringContainsString('mdsg_krepo_cats', $q['query']);
    }

    // ---- log_view ----------------------------------------------------------

    public function testAViewIsLoggedAndStampsLastUsed(): void
    {
        $db = new FakeDB();
        $this->shares($db)->log_view(5, 40, '203.0.113.9', str_repeat('x', 400));

        $ins = $db->callsTo('insert')[0];
        self::assertStringContainsString('mdsg_krepo_external_log', $ins['query']);
        self::assertSame(255, strlen($ins['params']['ua']));
        self::assertSame(['id' => 5, 'article' => 40, 'ip' => '203.0.113.9', 'ua' => str_repeat('x', 255)], $ins['params']);

        $up = $db->callsTo('update')[0];
        self::assertStringContainsString('last_used_at = :now', $up['query']);
        self::assertSame(['now' => $this->at(0), 'id' => 5], $up['params']);
    }

    public function testAFolderViewLogsNoArticle(): void
    {
        $db = new FakeDB();
        $this->shares($db)->log_view(8, null, '203.0.113.9', 'Agent');

        self::assertNull($db->callsTo('insert')[0]['params']['article']);
    }

    // ---- open links (3.17.0) -----------------------------------------------

    /** A sealer that is plainly not the token, so a test can see it was used. */
    private static function sealer(): \Closure
    {
        return static fn(string $token): string => 'esx2:test:' . strrev($token);
    }

    private function link(array $over = []): array
    {
        return $this->row($over + [
            'mdsg_krepo_external_id' => 12,
            'kind'                   => 'link',
            'email'                  => null,
            'token_sealed'           => 'esx2:test:sealed',
            'password_hash'          => null,
        ]);
    }

    public function testALinkStoresTheHashAndTheSealedTokenAndNeverTheToken(): void
    {
        $db = new FakeDB();
        $db->willReturn('insert', 31);

        $made = $this->shares($db)->create_link('article', 40, 30, null, 28, self::sealer());

        self::assertSame(['id' => 31, 'token' => $made['token']], $made);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $made['token']);
        //no assertNotContains: a failure would print the token
        self::assertFalse(in_array($made['token'], $this->every_param($db), true), 'the token is bound to no statement');
        foreach ($db->calls as $call) {
            self::assertFalse(str_contains($call['query'], $made['token']), 'the token is in no SQL');
        }

        $insert = $db->callsTo('insert')[0];
        self::assertStringContainsString("'link'", $insert['query']);
        self::assertSame(hash('sha256', $made['token']), $insert['params']['token_hash']);
        self::assertSame('esx2:test:' . strrev($made['token']), $insert['params']['token_sealed']);
        self::assertNull($insert['params']['password_hash']);
        self::assertSame($this->at(30 * 86400), $insert['params']['expires_at']);
        self::assertSame(28, $insert['params']['created_by']);
    }

    public function testMakingALinkWithdrawsTheOldOnesInOneTransactionAndLeavesOneLive(): void
    {
        $db = new FakeDB();
        $db->willReturn('insert', 31);
        $this->shares($db)->create_link('category', 9, 7, null, 28, self::sealer());

        $steps = array_values(array_filter($db->calls, fn($c) => in_array($c['method'], ['begin_transaction', 'insert', 'update', 'commit', 'roll_back'], true)));
        self::assertSame(['begin_transaction', 'update', 'insert', 'update', 'commit'], array_column($steps, 'method'));

        $revoke = $steps[1];
        self::assertStringContainsString("kind = 'link'", $revoke['query']);
        self::assertStringContainsString('token_sealed = NULL', $revoke['query']);
        self::assertStringContainsString('revoked_at IS NULL', $revoke['query']);
        //m1: live only — an already-expired link is left for prune() to sweep
        self::assertStringContainsString('expires_at > :now', $revoke['query']);
        self::assertSame(['now' => $this->at(0), 'by' => 28, 'type' => 'category', 'target' => 9], $revoke['params']);

        //afterwards every OTHER live link on the target goes too, so a link
        //another admin made in the same moment cannot stay live beside it
        $recheck = $steps[3];
        self::assertStringContainsString('mdsg_krepo_external_id <> :id', $recheck['query']);
        self::assertStringContainsString('revoked_at IS NULL', $recheck['query']);
        self::assertStringContainsString('token_sealed = NULL', $recheck['query']);
        self::assertStringContainsString('expires_at > :now', $recheck['query']);
        self::assertSame(['now' => $this->at(0), 'by' => 28, 'type' => 'category', 'target' => 9, 'id' => 31], $recheck['params']);
    }

    /**
     * m1: making a link must not re-stamp an already-expired link as
     * revoked today — that would restart its 90-day prune clock and show it
     * as freshly "(revoked)" on the overview's dead tab, for a share that
     * had already been closed for a long time. Both withdrawal UPDATEs
     * carry the same expires_at > :now guard as the live-only lookups
     * elsewhere in this class (find_live_by_id, live_link_for, …).
     */
    public function testAnAlreadyExpiredLinkIsNotReStampedRevokedWhenANewOneIsMade(): void
    {
        $db = new FakeDB();
        $db->willReturn('insert', 31);
        $this->shares($db)->create_link('article', 40, 7, null, 28, self::sealer());

        $updates = $db->callsTo('update');
        self::assertCount(2, $updates, 'the pre-insert withdrawal and the post-insert recheck');
        foreach ($updates as $u) {
            self::assertStringContainsString('revoked_at IS NULL', $u['query']);
            self::assertStringContainsString('expires_at > :now', $u['query']);
            //the same bound value answers both halves of "live"
            self::assertSame($this->at(0), $u['params']['now']);
        }
    }

    public function testAFailedInsertRollsTheWithdrawalBack(): void
    {
        $db = new FakeDB();
        $db->willReturn('insert', false);

        try {
            $this->shares($db)->create_link('article', 40, 30, null, 28, self::sealer());
            self::fail('a failed insert reported a link');
        } catch (\RuntimeException) {
            $methods = array_column($db->calls, 'method');
            self::assertContains('roll_back', $methods);
            self::assertNotContains('commit', $methods);
        }
    }

    public function testACallersTransactionIsLeftToTheCaller(): void
    {
        $db = new FakeDB();
        $db->begin_transaction();
        $this->shares($db)->create_link('article', 40, 30, null, 28, self::sealer());

        self::assertNotContains('commit', array_column($db->calls, 'method'));
        self::assertTrue($db->in_transaction());
    }

    public function testANewLinkKeepsTheOldPasswordOnlyWhenAskedAndNoneIsGiven(): void
    {
        $db = new FakeDB();
        $db->answerByQuery(['SELECT password_hash FROM mdsg_krepo_external' => ['password_hash' => '$2y$10$kept']]);
        $this->shares($db)->create_link('article', 40, 30, null, 28, self::sealer(), keep_password: true);
        self::assertSame('$2y$10$kept', $db->callsTo('insert')[0]['params']['password_hash']);
        $read = array_values(array_filter($db->callsTo('select'), fn($c) => str_contains($c['query'], 'password_hash')))[0];
        self::assertStringContainsString("kind = 'link'", $read['query']);
        self::assertStringContainsString('revoked_at IS NULL AND expires_at > :now', $read['query']);

        //a typed password replaces it
        $db = new FakeDB();
        $db->answerByQuery(['SELECT password_hash FROM mdsg_krepo_external' => ['password_hash' => '$2y$10$kept']]);
        $this->shares($db)->create_link('article', 40, 30, 'tide-chart-22', 28, self::sealer(), keep_password: true);
        self::assertTrue(password_verify('tide-chart-22', (string) $db->callsTo('insert')[0]['params']['password_hash']));

        //not asked: none
        $db = new FakeDB();
        $db->answerByQuery(['SELECT password_hash FROM mdsg_krepo_external' => ['password_hash' => '$2y$10$kept']]);
        $this->shares($db)->create_link('article', 40, 30, null, 28, self::sealer());
        self::assertNull($db->callsTo('insert')[0]['params']['password_hash']);
    }

    public function testALinkPasswordIsEightToSeventyTwoBytes(): void
    {
        self::assertNull(ExternalShares::link_password_problem(str_repeat('a', 8)));
        self::assertNull(ExternalShares::link_password_problem(str_repeat('a', 72)));
        self::assertStringContainsString('at least 8', (string) ExternalShares::link_password_problem('seven77'));
        self::assertStringContainsString('at most 72', (string) ExternalShares::link_password_problem(str_repeat('a', 73)));
        //bytes, not characters: 37 two-byte letters are 74 bytes
        self::assertStringContainsString('at most 72', (string) ExternalShares::link_password_problem(str_repeat('é', 37)));

        $db = new FakeDB();
        try {
            $this->shares($db)->create_link('article', 40, 30, str_repeat('a', 73), 28, self::sealer());
            self::fail('a 73-byte password was accepted');
        } catch (\InvalidArgumentException) {
            self::assertSame([], $db->calls, 'nothing written');
        }
    }

    public function testALinkPasswordIsHashedAndAtLeastEightCharacters(): void
    {
        $db   = new FakeDB();
        $this->shares($db)->create_link('article', 40, 30, 'harbor-lights', 28, self::sealer());
        $hash = $db->callsTo('insert')[0]['params']['password_hash'];

        self::assertNotSame('harbor-lights', $hash);
        self::assertTrue(password_verify('harbor-lights', (string) $hash));
        self::assertFalse(in_array('harbor-lights', $this->every_param($db), true));

        $db = new FakeDB();
        try {
            $this->shares($db)->create_link('article', 40, 30, 'short', 28, self::sealer());
            self::fail('a seven-character password was accepted');
        } catch (\InvalidArgumentException) {
            self::assertSame([], $db->calls, 'nothing written');
        }
    }

    public function testALinkThatCannotBeSealedIsNotMade(): void
    {
        $db = new FakeDB();
        $this->expectException(\RuntimeException::class);

        try {
            $this->shares($db)->create_link('article', 40, 30, null, 28, static fn(string $t): string => '');
        } finally {
            self::assertSame([], $db->calls);
        }
    }

    public function testOnlyTheOfferedExpiriesMakeALink(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->shares(new FakeDB())->create_link('article', 40, 14, null, 28, self::sealer());
    }

    public function testRevokingALinkDropsItsSealedCopy(): void
    {
        $db = new FakeDB();
        $this->shares($db)->revoke_link(12, 28);

        $q = $db->callsTo('update')[0];
        self::assertStringContainsString('token_sealed = NULL', $q['query']);
        self::assertStringContainsString("kind = 'link'", $q['query']);
        self::assertSame(['now' => $this->at(0), 'by' => 28, 'id' => 12], $q['params']);
    }

    public function testTheLiveLinkReportsItsViewsAndNeverItsPasswordHash(): void
    {
        $db = new FakeDB();
        $db->willReturn('select', [$this->link(['password_hash' => '$2y$x', 'views' => '3', 'last_used_at' => $this->at(-60)])]);

        $live = $this->shares($db)->live_link_for('article', 40);

        self::assertSame([
            'id'           => 12,
            'expires_at'   => $this->at(86400),
            'has_password' => true,
            'created_by'   => 28,
            'token_sealed' => 'esx2:test:sealed',
            'last_used_at' => $this->at(-60),
            'views'        => 3,
            'target_type'  => 'article',
            'target_id'    => 40,
        ], $live);
        $q = $db->callsTo('select')[0];
        self::assertStringContainsString('FROM mdsg_krepo_external_log', $q['query']);
        self::assertStringContainsString("e.kind = 'link'", $q['query']);
        self::assertSame(['type' => 'article', 'target' => 40, 'now' => $this->at(0)], $q['params']);
    }

    public function testNoLiveLinkWhenWithdrawnExpiredOrMissing(): void
    {
        foreach ([[$this->link(['revoked_at' => $this->at(-5)])], [$this->link(['expires_at' => $this->at(-5)])], []] as $answer) {
            $db = new FakeDB();
            $db->willReturn('select', $answer);
            self::assertNull($this->shares($db)->live_link_for('article', 40));
        }
    }

    public function testALinkTokenFindsOnlyALiveLink(): void
    {
        $db = new FakeDB();
        $db->willReturn('select', [$this->link()]);
        self::assertSame(12, $this->shares($db)->find_link_by_token('the-token')['mdsg_krepo_external_id']);
        self::assertSame(hash('sha256', 'the-token'), $db->callsTo('select')[0]['params']['hash']);
        self::assertStringContainsString("kind = 'link'", $db->callsTo('select')[0]['query']);

        foreach ([[$this->row()], [$this->link(['revoked_at' => $this->at(-5)])], [$this->link(['expires_at' => $this->at(-1)])], []] as $answer) {
            $db = new FakeDB();
            $db->willReturn('select', $answer);
            self::assertNull($this->shares($db)->find_link_by_token('the-token'), 'a guest row, withdrawn, expired or missing');
        }
        self::assertNull($this->shares(new FakeDB())->find_link_by_token(''));
    }

    private function link_reading(?array $link, int $deleted = 0, array $in_folders = []): FakeDB
    {
        $db = new FakeDB();
        $db->answerByQuery([
            'FROM mdsg_krepo_cats_lu' => fn(array $p) => ['c' => in_array((int) $p['folder'], $in_folders, true) ? 1 : 0],
            'FROM mdsg_krepo_external' => $link ?? [],
            'FROM mdsg_krepo '        => $deleted < 0 ? [] : ['deleted' => $deleted],
        ]);

        return $db;
    }

    public function testALinkReadsItsArticleOrWhatItsFolderHoldsNow(): void
    {
        $ok = fn(array $r): bool => true;

        self::assertTrue($this->shares($this->link_reading($this->link()))->link_may_read(12, 40, $ok));
        self::assertFalse($this->shares($this->link_reading($this->link()))->link_may_read(12, 41, $ok), 'another article');

        $folder = $this->link(['target_type' => 'category', 'target_id' => 9]);
        self::assertTrue($this->shares($this->link_reading($folder, 0, [9]))->link_may_read(12, 40, $ok));
        self::assertFalse($this->shares($this->link_reading($folder, 0, [10]))->link_may_read(12, 40, $ok), 'filed elsewhere now');
    }

    public function testALinkIsClosedWhenWithdrawnExpiredDeletedAGuestsOrItsCreatorMayNotVouch(): void
    {
        $ok = fn(array $r): bool => true;

        self::assertFalse($this->shares($this->link_reading($this->link(['revoked_at' => $this->at(-5)])))->link_may_read(12, 40, $ok));
        self::assertFalse($this->shares($this->link_reading($this->link(['expires_at' => $this->at(-5)])))->link_may_read(12, 40, $ok));
        self::assertFalse($this->shares($this->link_reading($this->link(), 1))->link_may_read(12, 40, $ok));
        self::assertFalse($this->shares($this->link_reading($this->link(), -1))->link_may_read(12, 40, $ok));
        self::assertFalse($this->shares($this->link_reading($this->row()))->link_may_read(5, 40, $ok), 'a guest share is not a link');
        self::assertFalse($this->shares($this->link_reading(null))->link_may_read(12, 40, $ok));

        $asked = [];
        self::assertFalse($this->shares($this->link_reading($this->link()))->link_may_read(12, 40, function (array $r) use (&$asked): bool {
            $asked[] = $r['mdsg_krepo_external_id'];

            return false;
        }));
        self::assertSame([12], $asked);
    }

    public function testTheOpenLinkMigrationAddsTheColumnOnce(): void
    {
        require_once Paths::module('KnowledgeRepo') . '/updates.php';

        foreach ([0 => true, 1 => false] as $has => $adds) {
            $db = new FakeDB();
            $db->tableExists('mdsg_krepo_external', true);
            $db->answerByQuery(['information_schema.columns' => ['c' => $has]]);

            $log = krepo_open_links((object) ['db' => $db]);

            $scripts = $db->callsTo('install_script');
            if ($adds) {
                self::assertCount(1, $scripts);
                self::assertMatchesRegularExpression('/ALTER TABLE mdsg_krepo_external ADD COLUMN token_sealed text NULL/', $scripts[0]['query']);
                self::assertStringContainsString('added mdsg_krepo_external.token_sealed', $log);
            } else {
                self::assertSame([], $scripts, 'a second run changes nothing');
                self::assertStringContainsString('already there', $log);
            }
        }

        $db = new FakeDB();
        $db->tableExists('mdsg_krepo_external', false);
        krepo_open_links((object) ['db' => $db]);
        self::assertSame([], $db->callsTo('install_script'), 'no table: 3.16.0 makes it from the install script, column and all');

        $updates = (static function (): array {
            require Paths::module('KnowledgeRepo') . '/updates.php';

            return $updates;
        })();
        self::assertSame('krepo_open_links', $updates['3.17.0']['__run_update_function__'] ?? null);
    }

    public function testTheInstallScriptHasTheSealedColumnAndItIsDeclared(): void
    {
        $sql = (string) file_get_contents(Paths::module('KnowledgeRepo') . '/assets/install/mdsg_krepo_external.sql');
        self::assertMatchesRegularExpression('/token_sealed\s+text\s+null/i', $sql);

        $config = (static function (): array {
            require Paths::module('KnowledgeRepo') . '/config.php';

            return $config;
        })();
        self::assertSame(['token_sealed'], $config['sealed']['mdsg_krepo_external'] ?? null);
        self::assertSame(['token_sealed'], \estuaries\SealedColumns::declared(Paths::web())['mdsg_krepo_external']['columns'] ?? null);
    }

    // ---- schema and migration ----------------------------------------------

    public function testTheInstallScriptsAndTheModuleAgree(): void
    {
        $config = (static function (): array {
            require Paths::module('KnowledgeRepo') . '/config.php';

            return $config;
        })();

        self::assertSame('3.18.3', $config['version_number']);
        foreach (['mdsg_krepo_external', 'mdsg_krepo_external_log'] as $table) {
            self::assertContains($table, $config['db_tables']);
            $sql = (string) file_get_contents(Paths::module('KnowledgeRepo') . "/assets/install/{$table}.sql");
            self::assertStringContainsString("create table {$table}", $sql);
        }

        $sql = (string) file_get_contents(Paths::module('KnowledgeRepo') . '/assets/install/mdsg_krepo_external.sql');
        self::assertMatchesRegularExpression('/token_hash\s+char\(64\)\s+not null/i', $sql);
        self::assertMatchesRegularExpression('/unique \(kind, target_type, target_id, email\)/i', $sql);
        self::assertDoesNotMatchRegularExpression('/\btoken\s+(varchar|char|text)/i', $sql, 'no column holds the token itself');
    }

    public function testTheKeyIsRegistered(): void
    {
        $updates = (static function (): array {
            require Paths::module('KnowledgeRepo') . '/updates.php';

            return $updates;
        })();

        self::assertSame('krepo_external_shares', $updates['3.16.0']['__run_update_function__'] ?? null);
    }

    /**
     * @param bool  $tables  whether both tables are there already
     * @param array $sites   site id => what the site has: 'ours' (a /shared page), 'taken' (/shared is another page's), 'both' (both addresses taken)
     */
    private function migrate(bool $tables, array $sites): array
    {
        require_once Paths::module('KnowledgeRepo') . '/updates.php';

        $db = new FakeDB();
        $db->tableExists('mdsg_krepo_external', $tables);
        $db->tableExists('mdsg_krepo_external_log', $tables);
        $db->answerByQuery([
            'information_schema.columns' => ['c' => 1],
            'AND page_url IN' => function (array $p) use ($sites) {
                $state = $sites[(int) $p['site']] ?? 'none';
                $rows  = [];
                if ($state === 'ours') {
                    $rows[] = ['core_pages_id' => 90, 'page_url' => '/shared', 'module_id' => 'KnowledgeRepo'];
                }
                if ($state === 'taken' || $state === 'both') {
                    $rows[] = ['core_pages_id' => 91, 'page_url' => '/shared', 'module_id' => ''];
                }
                if ($state === 'both') {
                    $rows[] = ['core_pages_id' => 92, 'page_url' => '/kr-shared', 'module_id' => 'Other'];
                }

                return $rows;
            },
            'GROUP BY core_sites_id' => array_map(
                fn($id) => ['core_sites_id' => $id, 'user_id' => 28],
                array_keys($sites)
            ),
        ]);
        $module     = new \stdClass();
        $module->db = $db;

        $log = krepo_external_shares($module);

        return [$log, $db];
    }

    public function testTheMigrationMakesBothTablesAndThePublicPage(): void
    {
        [$log, $db] = $this->migrate(false, [3 => 'none']);

        $scripts = array_column($db->callsTo('install_script'), 'query');
        self::assertCount(2, $scripts);
        self::assertStringContainsString('create table mdsg_krepo_external', $scripts[0]);
        self::assertStringContainsString('create table mdsg_krepo_external_log', $scripts[1]);

        $inserts = $db->callsTo('insert');
        self::assertCount(1, $inserts);
        $p = $inserts[0]['params'];
        self::assertStringContainsString('INSERT INTO core_pages', $inserts[0]['query']);
        self::assertSame(3, $p['site']);
        self::assertSame('/shared', $p['url']);
        self::assertSame('Shared document', $p['title']);
        self::assertSame('KnowledgeRepo', $p['module']);
        self::assertSame(28, $p['user']);
        // anyone: no roles at all, published, the whole page the module's
        self::assertStringContainsString('NULL', self::column_value($inserts[0]['query'], 'roles'));
        self::assertSame('1', self::column_value($inserts[0]['query'], 'is_published'));
        self::assertSame('1', self::column_value($inserts[0]['query'], 'full_page_module'));
        self::assertSame('1', self::column_value($inserts[0]['query'], 'owns_subpaths'));
        self::assertSame('0', self::column_value($inserts[0]['query'], 'parent_id'));

        // in no menu
        foreach ($db->calls as $call) {
            self::assertStringNotContainsString('core_nav', $call['query']);
        }
        self::assertStringContainsString('/shared', $log);
    }

    /** The literal written for one column of an INSERT (col, ...) VALUES (v, ...). */
    private static function column_value(string $sql, string $column): string
    {
        self::assertMatchesRegularExpression('/\((.*?)\)\s*VALUES\s*\((.*)\)/s', $sql);
        preg_match('/\((.*?)\)\s*VALUES\s*\((.*)\)/s', $sql, $m);
        $cols = array_map('trim', explode(',', $m[1]));
        $vals = array_map('trim', explode(',', $m[2]));
        $i    = array_search($column, $cols, true);
        self::assertNotFalse($i, "no {$column} column");

        return $vals[$i];
    }

    public function testASecondRunCreatesNothing(): void
    {
        [$log, $db] = $this->migrate(true, [3 => 'ours']);

        self::assertSame([], $db->callsTo('install_script'));
        self::assertSame([], $db->callsTo('insert'));
        self::assertStringContainsString('already', $log);
    }

    public function testATakenAddressFallsBackAndSaysSo(): void
    {
        [$log, $db] = $this->migrate(true, [3 => 'taken']);

        self::assertSame('/kr-shared', $db->callsTo('insert')[0]['params']['url']);
        self::assertStringContainsString('/kr-shared', $log);
        self::assertStringContainsString('/shared is taken', $log);
    }

    public function testASiteWithBothAddressesTakenGetsNoPageAndIsNamed(): void
    {
        [$log, $db] = $this->migrate(true, [3 => 'both', 1 => 'none']);

        $inserts = $db->callsTo('insert');
        self::assertCount(1, $inserts);
        self::assertSame(1, $inserts[0]['params']['site']);
        self::assertStringContainsString('site 3', $log);
        self::assertStringContainsString('by hand', $log);
    }

    public function testASiteWithNoKnowledgeRepoPageGetsNone(): void
    {
        [, $db] = $this->migrate(true, []);

        self::assertSame([], $db->callsTo('insert'));
    }

    // ---- the public page answers the outside door only ----------------------

    private function on_public_page(?array $page_vars, $roles): bool
    {
        $repo = (new \ReflectionClass(\estuaries_modules\KnowledgeRepo\KnowledgeRepo::class))->newInstanceWithoutConstructor();
        $db   = new FakeDB();
        $db->answerByQuery(['FROM core_pages' => $roles === false ? [] : ['roles' => $roles]]);
        $repo->db = $db;
        if ($page_vars !== null) {
            $repo->module_page_vars = $page_vars;
        }

        return (new \ReflectionMethod($repo, 'on_public_page'))->invoke($repo);
    }

    /**
     * The page open to anyone serves no staff route: the shelf, an article and
     * its downloads would otherwise answer a visitor with no account.
     */
    public function testAPageOpenToAnyoneIsThePublicPage(): void
    {
        self::assertTrue($this->on_public_page(['core_pages_id' => 39], null));
        self::assertTrue($this->on_public_page(['core_pages_id' => 39], ''));
        self::assertFalse($this->on_public_page(['core_pages_id' => 3], '3'));
        self::assertFalse($this->on_public_page(['core_pages_id' => 3], '1,2,3'));
        //read as core reads a page's roles (Modules::page_admits()): no role id is anyone
        self::assertTrue($this->on_public_page(['core_pages_id' => 39], ','), 'a comma names no role');
        self::assertTrue($this->on_public_page(['core_pages_id' => 39], '0'), 'role 0 is no role');
        //a page id whose row cannot be read gets the closed door, not the shelf (3.16.0, Task 3)
        self::assertTrue($this->on_public_page(['core_pages_id' => 3], false), 'no such page: fail closed');
        self::assertFalse($this->on_public_page([], null), 'a build with no page: PostRouter, the dashboard');
        self::assertFalse($this->on_public_page(null, null), 'a build that never set page vars');
    }

    /** On the public page view() is the outside door and nothing else (GuestDoorTest drives it). */
    public function testViewIsClosedOnThePublicPage(): void
    {
        $source = \Tests\Support\SourceOf::method(\estuaries_modules\KnowledgeRepo\KnowledgeRepo::class, 'view');

        self::assertMatchesRegularExpression('/if \(\$this->on_public_page\(\)\)\s*\{\s*return \$this->outside_door\(\);/', $source);
        self::assertLessThan(strpos($source, 'parent::view'), strpos($source, 'on_public_page'));
    }
}
