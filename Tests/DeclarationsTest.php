<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use PHPUnit\Framework\TestCase;

/**
 * What KnowledgeRepo's config.php declares to the rest of the framework:
 * the article_published action and the three shelf badges built on it
 * (moved from core's tests/Unit/Achievements/PointsSourcesTest), its
 * taggable table (moved from core's TaggableHardDeleteTest), and its sealed
 * columns (moved from core's SealedColumnsTest) — each when KnowledgeRepo
 * left the release.
 */
final class DeclarationsTest extends TestCase
{
    private static function config(): array
    {
        $config = null;
        include dirname(__DIR__) . '/config.php';

        return $config;
    }

    private static function statsWith(int $n): array
    {
        return ['actions' => ['knowledgerepo.article_published' => $n]];
    }

    private static function badge(string $key): array
    {
        return self::config()['badges'][$key] ?? [];
    }

    public function testTheArticlePublishedActionIsDeclared(): void
    {
        $action = self::config()['actions']['article_published'] ?? [];

        self::assertSame('Knowledge Repo articles published', $action['label'] ?? null);
        self::assertSame(1, $action['points'] ?? null);
    }

    /**
     * Calibrated, not invented — the rule badges.php states. The whole
     * shelf is 13 live public articles from two authors, so a ladder at
     * 1/3/10 is one somebody can climb and 25/50/100 would be decoration.
     */
    public function testTheShelfLadderIsReachable(): void
    {
        $stats = fn (int $n): array => self::statsWith($n);

        self::assertTrue((self::badge('first_light')['test'])($stats(1)), 'the first article earns something');
        self::assertFalse((self::badge('shelf_stocker')['test'])($stats(2)));
        self::assertTrue((self::badge('shelf_stocker')['test'])($stats(3)));
        self::assertTrue((self::badge('the_reference')['test'])($stats(10)));

        foreach (self::config()['badges'] as $key => $badge) {
            self::assertLessThanOrEqual(
                10,
                $badge['threshold'] ?? 0,
                "badge '{$key}' is pitched above anything the shelf has ever seen"
            );
        }
    }

    public function testEveryDeclaredBadgeSurvivesAStatsArrayWithNothingInIt(): void
    {
        $empty = ['earned' => 0, 'given' => 0, 'received' => 0, 'balance' => 0,
                  'app_ids' => 0, 'gift_senders' => 0, 'sources' => []];

        foreach (self::config()['badges'] as $key => $badge) {
            self::assertFalse(($badge['test'])($empty), "badge '{$key}' is awarded to somebody with nothing");
            self::assertSame(0, ($badge['progress'])($empty), "badge '{$key}' reports progress from nowhere");
        }
    }

    /** The shelf's articles take core's shared tags (estuaries\Tags, core 2.62.0). */
    public function testItDeclaresItsArticlesTaggable(): void
    {
        self::assertContains('mdsg_krepo', array_keys(self::config()['taggable'] ?? []));
    }

    /** The Secret Field is sealed with this server's secrets.key (estuaries\SealedColumns). */
    public function testItsSecretFieldIsSealed(): void
    {
        $sealed = self::config()['sealed'] ?? [];

        self::assertSame(['secret_field'], $sealed['mdsg_krepo'] ?? null);
        self::assertSame(['secret_field'], $sealed['mdsg_krepo_revisions'] ?? null);
    }
}
