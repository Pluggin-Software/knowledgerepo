<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use Tests\Support\Paths;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * The head's search box and the container its reply lands in.
 *
 * page.twig wraps EVERY route, so the box rendered everywhere — but only the
 * shelf rendered a #krepo_results to receive the answer. On an article the box
 * posted, the reply came back, and core's html_element_post() finished with
 * jQuery('#krepo_results').empty().append(html) against a selector matching
 * nothing. No error, no console warning, no network failure: the search simply
 * did nothing, and it stayed that way because nothing anywhere said so.
 *
 * These render the real templates, because the bug was in the markup rather
 * than in any method's return value.
 */
final class SearchBoxHasATargetTest extends TestCase
{

    /** Twig with autoescape off, the way estuaries\Templater configures it. */
    private function render(string $template, array $values): string
    {
        $twig = new Environment(
            new ArrayLoader([$template => file_get_contents((Paths::module('KnowledgeRepo') . '/assets/templates/') . $template)]),
            ['autoescape' => false]
        );

        return $twig->render($template, $values);
    }

    private function page(string $mode, string $content = ''): string
    {
        return $this->render('page.twig', [
            'content'  => $content,
            'links'    => ['index' => '/k', 'write' => '/k/write', 'categories' => '/k/cats'],
            'is_admin' => false,
            'search'   => [
                'box'       => $mode !== 'off',
                'panel'     => $mode === 'panel',
                'useclass'  => 'KnowledgeRepo',
                'usemethod' => $mode === 'panel' ? 'ajax_search_panel' : 'ajax_search',
                'cat'       => '',
            ],
        ]);
    }

    private function containers(string $html): int
    {
        return substr_count($html, 'id="krepo_results"');
    }

    private function boxes(string $html): int
    {
        return substr_count($html, 'krepo-search');
    }

    /**
     * The invariant the bug broke. A box with nowhere to put its answer is
     * worse than no box: it looks like a working feature.
     */
    public function testABoxIsNeverRenderedWithoutAContainerToReceiveTheReply(): void
    {
        $shelf = $this->page('shelf', $this->render('content-index.twig', [
            'links' => ['index' => '/k'], 'categories' => [], 'cat_id' => '', 'articles' => '',
        ]));

        foreach (['panel' => $this->page('panel'), 'shelf' => $shelf] as $mode => $html) {
            $this->assertGreaterThan(0, $this->boxes($html), "{$mode}: no search box");
            $this->assertSame(1, $this->containers($html), "{$mode}: box with no container");
        }
    }

    /** Two elements sharing an id is the obvious way to fix this wrongly. */
    public function testTheShelfDoesNotGetASecondContainerFromTheWrapper(): void
    {
        $shelf = $this->page('shelf', $this->render('content-index.twig', [
            'links' => ['index' => '/k'], 'categories' => [], 'cat_id' => '', 'articles' => '',
        ]));

        $this->assertSame(1, $this->containers($shelf));
    }

    /**
     * The write form and the delete confirmations. Live search replaces the
     * container's contents, so offering a box beside a half-written article
     * invites losing it.
     */
    public function testTheBoxIsAbsentEntirelyWhenSearchIsOff(): void
    {
        $html = $this->page('off', '<form>a half-written article</form>');

        $this->assertSame(0, $this->boxes($html));
        $this->assertSame(0, $this->containers($html));
        $this->assertStringContainsString('half-written', $html, 'the route content still renders');
    }

    /**
     * The panel's container must be emitted with NOTHING inside it —
     * .krepo-search-panel:empty is what keeps it from taking up space before
     * anyone has typed, and :empty stops matching on so much as a newline.
     */
    public function testThePanelContainerIsEmittedTrulyEmpty(): void
    {
        $this->assertStringContainsString(
            '<div class="krepo-results krepo-search-panel es_list_body" id="krepo_results"></div>',
            $this->page('panel')
        );
    }

    /**
     * An empty query means "show everything again" on the shelf and "clear" on
     * the panel, which is the whole reason there are two methods. Wiring the
     * panel to ajax_search would drop the repo between the header and the
     * article being read.
     */
    public function testEachSurfacePostsToTheMethodThatHandlesItsEmptyQuery(): void
    {
        $this->assertStringContainsString('data-usemethod="ajax_search_panel"', $this->page('panel'));
        $this->assertStringContainsString('data-usemethod="ajax_search"', $this->page('shelf'));
    }
}
