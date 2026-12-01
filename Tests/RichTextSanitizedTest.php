<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use Tests\Support\Paths;
use estuaries\Core;
use estuaries\Points;
use estuaries\Tags;
use estuaries_modules\KnowledgeRepo\KnowledgeRepo;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\FakeDB;
use Tests\Support\SwitchesModules;

/**
 * An article is written by any signed-in member of staff and read as HTML by
 * everyone, admins included (KnowledgeRepo 3.11.7). Its content is cleaned by
 * SafeHtml::rich() on the way in (save_article(), new and edit) and on the way
 * out (get_article() and get_revision(), which every reader goes through: the
 * page, the edit form, the Word and PDF downloads, a restore), so an article
 * saved before the cleaning was added is safe too.
 */
final class RichTextSanitizedTest extends TestCase
{
    use SwitchesModules;

    private const PAYLOAD = '<p><b>Bold</b> and <a href="/kb/1">a link</a></p>'
        . '<img src=x onerror=alert(1)>'
        . '<script>alert(2)</script>'
        . '<a href="javascript:alert(3)">click</a>'
        . '<ul><li>one</li></ul>'
        . '<img src="/assets/uploads/shot.png" alt="shot">';

    private FakeDB $db;

    protected function setUp(): void
    {
        $this->switchModules(['KnowledgeRepo' => true]);
    }

    protected function tearDown(): void
    {
        $this->forgetModuleSwitches();
        Points::reset();
    }

    private function repo(array $answers = []): KnowledgeRepo
    {
        $repo = (new ReflectionClass(KnowledgeRepo::class))->newInstanceWithoutConstructor();

        $this->db = new FakeDB();
        $this->db->answerByQuery($answers + [
            //has_column(): every column and table is there
            'information_schema' => ['c' => 1],
        ]);
        //core's tags are not under test here
        $this->db->tableExists('core_tags', false);
        $this->db->tableExists('core_tags_lu', false);

        //post_save_action() exits in the real Core
        $core = $this->createStub(Core::class);
        $core->config_root = sys_get_temp_dir() . '/krepo-no-secrets-' . getmypid();
        //stamp_published() (3.18.0) looks up declared actions from here, and
        //stamps through $core->db (Points::stamp() takes the Core, not the module)
        $core->app_root = (string) Paths::web();
        $core->db       = $this->db;

        $repo->core        = $core;
        $repo->db          = $this->db;
        $repo->is_admin    = false;
        $repo->links       = ['article' => '/k/article', 'index' => '/k', 'write' => '/k/write'];
        $repo->module_path = Paths::module('KnowledgeRepo');

        (new ReflectionProperty(KnowledgeRepo::class, 'me'))->setValue($repo, 7);
        (new ReflectionProperty(KnowledgeRepo::class, 'my_roles'))->setValue($repo, [3]);
        (new ReflectionProperty(KnowledgeRepo::class, 'tags'))->setValue(
            $repo,
            new Tags($this->db, [KnowledgeRepo::TAG_TABLE => ['label' => 'Knowledge Repo articles', 'owner' => 'KnowledgeRepo']])
        );

        return $repo;
    }

    private function call(KnowledgeRepo $repo, string $method, ...$args)
    {
        return (new ReflectionMethod(KnowledgeRepo::class, $method))->invoke($repo, ...$args);
    }

    private static function article(string $content): array
    {
        return [
            'mdsg_krepo_id' => 37, 'title' => 'How to', 'content' => $content, 'user_id' => 7,
            'is_private' => 0, 'deleted' => 0, 'date_added' => '2026-10-01 09:00:00', 'date_modified' => null,
            'secret_field' => null, 'user_first' => 'Ann', 'user_last' => 'Lee',
        ];
    }

    private function written(string $fragment): array
    {
        foreach (array_merge($this->db->callsTo('insert'), $this->db->callsTo('update')) as $call) {
            if (str_contains($call['query'], $fragment)) {
                return $call['params'];
            }
        }

        self::fail("nothing was written by {$fragment}");
    }

    private static function assertNoScript(string $html, string $where): void
    {
        self::assertStringNotContainsStringIgnoringCase('onerror', $html, $where);
        self::assertStringNotContainsStringIgnoringCase('<script', $html, $where);
        self::assertStringNotContainsStringIgnoringCase('alert(2)', $html, $where);
        self::assertStringNotContainsStringIgnoringCase('javascript:', $html, $where);
    }

    private static function assertFormattingKept(string $html, string $where): void
    {
        self::assertStringContainsString('<b>Bold</b>', $html, $where);
        self::assertStringContainsString('<a href="/kb/1">a link</a>', $html, $where);
        self::assertStringContainsString('<ul><li>one</li></ul>', $html, $where);
        self::assertStringContainsString('<img src="/assets/uploads/shot.png" alt="shot">', $html, $where);
    }

    public function testANewArticleIsCleanedBeforeItIsStored(): void
    {
        $repo = $this->repo();

        $repo->save_article([], ['title' => 'How to', 'content' => self::PAYLOAD]);

        $params = $this->written('INSERT INTO mdsg_krepo (');
        self::assertNoScript($params['content'], 'the stored article');
        self::assertFormattingKept($params['content'], 'the stored article');
        //the search text is derived from what is stored, not what was posted
        self::assertStringNotContainsString('alert(2)', $params['content_text']);
    }

    public function testAnEditedArticleIsCleanedBeforeItIsStored(): void
    {
        $repo = $this->repo(['FROM mdsg_krepo k' => self::article('<p>old</p>')]);

        $repo->save_article([], ['mdsg_krepo_id' => '37', 'title' => 'How to', 'content' => self::PAYLOAD]);

        $params = $this->written('UPDATE mdsg_krepo SET title = :title, content = :content');
        self::assertNoScript($params['content'], 'the stored edit');
        self::assertFormattingKept($params['content'], 'the stored edit');
        self::assertStringNotContainsString('alert(2)', $params['content_text']);
    }

    public function testAnOldUncleanedArticleIsCleanedForEveryReader(): void
    {
        $repo    = $this->repo(['FROM mdsg_krepo k' => self::article(self::PAYLOAD)]);
        $article = $this->call($repo, 'get_article', 37);

        //the page, the downloads and the delete warning all read this
        self::assertNoScript($article['content'], 'the article as read');
        self::assertFormattingKept($article['content'], 'the article as read');
    }

    public function testAnOldRevisionIsCleanedBeforeItIsShownOrRestored(): void
    {
        $repo     = $this->repo(['FROM mdsg_krepo_revisions r' => [
            'mdsg_krepo_revisions_id' => 5, 'mdsg_krepo_id' => 37, 'revision_no' => 2, 'title' => 'How to',
            'content' => self::PAYLOAD, 'secret_field' => null, 'user_id' => 7,
        ]]);
        $revision = $this->call($repo, 'get_revision', 37, 2);

        self::assertNoScript($revision['content'], 'the revision');
        self::assertFormattingKept($revision['content'], 'the revision');
    }

    public function testTheEditFormHandsSummernoteOnlyCleanedMarkup(): void
    {
        $repo    = $this->repo(['FROM mdsg_krepo k' => self::article(
            self::PAYLOAD . '<a title="</textarea><script>alert(4)</script>" href="/x">t</a>'
        )]);
        $article = $this->call($repo, 'get_article', 37);
        $html    = $this->call($repo, 'article_form', $article);

        self::assertSame(1, preg_match('#<textarea[^>]*name=\'content\'[^>]*>(.*?)</textarea>#s', $html, $match),
            'the field is whole: nothing ended it early');

        //every < is an entity, so no attribute can end the textarea early
        self::assertStringNotContainsString('<', $match[1]);

        //and what Summernote loads from it is the cleaned article
        $value = html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5);
        self::assertStringNotContainsStringIgnoringCase('onerror', $value);
        self::assertStringNotContainsString('alert(2)', $value);
        self::assertStringNotContainsStringIgnoringCase('javascript:', $value);
        self::assertStringContainsString('<b>Bold</b>', $value);
    }
}
