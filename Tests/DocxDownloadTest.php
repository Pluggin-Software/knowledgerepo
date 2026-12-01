<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use Tests\Support\Paths;
use estuaries\Core;
use estuaries_modules\KnowledgeRepo\KnowledgeRepo;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\FakeDB;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * Download as Word (3.8.0) and as PDF (3.9.0). Reader access is get_article()'s, the same check
 * as the article page; what is pinned here is what the file carries.
 */
final class DocxDownloadTest extends TestCase
{
    private function docx(array $article): string
    {
        $repo = (new ReflectionClass(KnowledgeRepo::class))->newInstanceWithoutConstructor();

        $core = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $core->full_base_web_url = 'https://site.test';
        //Export::site_hosts() reads core_sites for the hosts read from disk
        $core->db = new FakeDB();
        $repo->core = $core;
        (new ReflectionProperty(KnowledgeRepo::class, 'url_up_to_module'))->setValue($repo, '/k');

        $bytes = (new ReflectionMethod(KnowledgeRepo::class, 'article_export'))->invoke($repo, $article + [
            'mdsg_krepo_id' => 3, 'title' => 'How to', 'content' => '<p>Do the thing.</p>',
            'user_first' => 'Ann', 'user_last' => 'Lee', 'date_added' => '2026-01-02 09:00:00',
            'date_modified' => null, 'categories' => [['title' => 'IT']],
        ], 'docx');

        $file = tempnam(sys_get_temp_dir(), 'krepo_docx_');
        file_put_contents($file, $bytes);
        $zip = new \ZipArchive();
        $zip->open($file);
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        unlink($file);

        $dom = new \DOMDocument();
        $dom->loadXML($xml);

        return $dom->textContent;
    }

    public function testTheFileCarriesTheArticleAndWhereItLives(): void
    {
        $text = $this->docx([]);

        self::assertStringContainsString('How to', $text);
        self::assertStringContainsString('Do the thing.', $text);
        self::assertStringContainsString('Ann Lee', $text);
        self::assertStringContainsString('2 Jan 2026', $text);
        self::assertStringContainsString('https://site.test/k/article/3', $text);
    }

    /** A file is emailed onward unencrypted; the secret stays on the page. */
    public function testTheSecretFieldIsNeverInTheFile(): void
    {
        $text = $this->docx(['secret' => ['stored' => true, 'readable' => true, 'value' => 'hunter2-PASSWORD']]);

        self::assertStringNotContainsString('hunter2-PASSWORD', $text);
        self::assertStringContainsString('Secret Field, which is not included', $text);
    }

    public function testNoSecretMeansNoNote(): void
    {
        self::assertStringNotContainsString('Secret Field', $this->docx([]));
    }

    public function testTheArticlePageOffersTheDownload(): void
    {
        $tpl  = file_get_contents(Paths::module('KnowledgeRepo') . '/assets/templates/content-article.twig');
        $html = (new Environment(new ArrayLoader(['a' => $tpl]), ['autoescape' => false]))->render('a', [
            'links'   => ['index' => '/k', 'docx' => '/k/docx', 'pdf' => '/k/pdf', 'write' => '/k/write'],
            'article' => ['mdsg_krepo_id' => 3, 'title' => 'T', 'content' => '', 'secret' => []],
        ]);

        //html_attr escapes the slashes; the browser reads them back
        self::assertStringContainsString('href="/k/docx/3"', html_entity_decode($html));
        self::assertStringContainsString('href="/k/pdf/3"', html_entity_decode($html));
    }

    public function testThePdfIsBuiltFromTheSameArticle(): void
    {
        $repo = (new ReflectionClass(KnowledgeRepo::class))->newInstanceWithoutConstructor();
        $core = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $core->full_base_web_url = 'https://site.test';
        //Export::site_hosts() reads core_sites for the hosts read from disk
        $core->db = new FakeDB();
        $repo->core = $core;
        (new ReflectionProperty(KnowledgeRepo::class, 'url_up_to_module'))->setValue($repo, '/k');

        $pdf = (new ReflectionMethod(KnowledgeRepo::class, 'article_export'))->invoke($repo, [
            'mdsg_krepo_id' => 3, 'title' => 'How to', 'content' => '<p>Do it.</p>',
            'secret' => ['stored' => true, 'value' => 'hunter2'],
        ], 'pdf');

        self::assertStringStartsWith('%PDF-', $pdf);
    }
}
