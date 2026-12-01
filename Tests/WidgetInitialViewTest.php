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
use Tests\Support\SourceOf;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use estuaries\Templater;

/**
 * The widget's initial view (3.6.0): the latest articles written or revised,
 * shown before a search and again when the box is cleared.
 *
 * The danger is a list built with its own WHERE, which would put a private
 * article in front of everyone on the dashboard. These pin that it carries the
 * shared visibility rule.
 */
final class WidgetInitialViewTest extends TestCase
{
    private function repo(FakeDB $db): KnowledgeRepo
    {
        $repo = (new ReflectionClass(KnowledgeRepo::class))->newInstanceWithoutConstructor();
        $repo->db = $db;

        (new ReflectionProperty(KnowledgeRepo::class, 'me'))->setValue($repo, 7);
        (new ReflectionProperty(KnowledgeRepo::class, 'my_roles'))->setValue($repo, [3]);

        return $repo;
    }

    private function recentQuery(FakeDB $db): array
    {
        (new ReflectionMethod(KnowledgeRepo::class, 'recent_rows'))->invoke($this->repo($db), 5);

        $calls = $db->callsTo('select');

        return end($calls);
    }

    public function testTheListCarriesTheSharedVisibilityRule(): void
    {
        $db = new FakeDB();
        //has_sharing(): the shares table and its migration are both there
        $db->willReturn('select', ['c' => 1]);
        $db->willReturn('select', ['c' => 1]);

        $sql = $this->recentQuery($db)['query'];

        self::assertStringContainsString('k.deleted = 0', $sql);
        self::assertStringContainsString('k.is_private = 0', $sql);
        self::assertStringContainsString("target_type = 'article'", $sql);
        //a folder share arrives already resolved into folder ids (3.12.0)
        self::assertStringContainsString('vcat.is_private = 1', $sql);
    }

    public function testItListsFiveNewestFirst(): void
    {
        $db = new FakeDB();
        $db->willReturn('select', ['c' => 0]);

        $sql = $this->recentQuery($db)['query'];

        self::assertMatchesRegularExpression('/ORDER BY touched DESC, k\.mdsg_krepo_id DESC\s+LIMIT 5\b/', $sql);
    }

    private function render(array $values): string
    {
        $dir = Paths::module('KnowledgeRepo') . '/assets/templates/';
        $twig = new Environment(
            new ArrayLoader(['t' => file_get_contents($dir . 'content-widget-list.twig')]),
            ['autoescape' => false]
        );

        return $twig->render('t', $values + ['links' => ['article' => '/k/article'], 'frag' => '']);
    }

    public function testTheInitialViewSaysNewOrEditedAndWhen(): void
    {
        $html = $this->render(['recent' => true, 'rows' => [
            ['mdsg_krepo_id' => 1, 'title' => 'A', 'is_private' => 0, 'is_mine' => 0,
             'touched' => '2026-10-01 09:00:00', 'is_edited' => 1],
            ['mdsg_krepo_id' => 2, 'title' => 'B', 'is_private' => 0, 'is_mine' => 0,
             'touched' => '2026-09-20 09:00:00', 'is_edited' => 0],
        ]]);

        self::assertStringContainsString('Recently added or edited', $html);
        self::assertStringContainsString('Edited Oct 1, 2026', $html);
        self::assertStringContainsString('New Sep 20, 2026', $html);
    }

    /** A search result is not "recent": no caption, no date line. */
    public function testSearchResultsCarryNoRecentCaption(): void
    {
        $html = $this->render(['rows' => [
            ['mdsg_krepo_id' => 1, 'title' => 'A', 'is_private' => 0, 'is_mine' => 0],
        ]]);

        self::assertStringNotContainsString('Recently added', $html);
        self::assertStringNotContainsString('krepo-widget-when', $html);
    }

    /** 3.18.1: the widget's stylesheet comes from the module's folder (core 2.99.0). */
    public function testTheWidgetStylesheetFollowsTheModulesFolder(): void
    {
        $html = Templater::fill_template(Paths::module('KnowledgeRepo') . '/assets/templates/widget.twig', null, [
            'module_folder' => '/modules-added/KnowledgeRepo',
            'url' => '/k', 'write_url' => '/k/m~/write', 'results' => '',
            'search' => ['useclass' => KnowledgeRepo::class, 'usemethod' => 'ajax_widget_search'],
        ]);

        self::assertStringContainsString('href="/modules-added/KnowledgeRepo/assets/css/styles.css"', $html);
        self::assertStringNotContainsString('/modules/KnowledgeRepo/', $html);
        self::assertStringContainsString(
            "'module_folder' => \$this->modules_folder . '/' . \$this->module_name",
            SourceOf::method(KnowledgeRepo::class, 'widget')
        );
    }
}
