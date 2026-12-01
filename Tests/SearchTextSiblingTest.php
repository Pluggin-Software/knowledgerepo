<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use estuaries\Search;
use PHPUnit\Framework\TestCase;

/**
 * mdsg_krepo.content holds editor HTML, so search reads content_text, which
 * core declares in Search::HTML_COLUMNS. A fresh install gets its tables from
 * the install SQL alone, so the sibling must be there too. Moved from the
 * framework's SearchRuleTest when KnowledgeRepo left the release.
 */
final class SearchTextSiblingTest extends TestCase
{
    public function testTheContentsTextSiblingIsInTheInstallSql(): void
    {
        self::assertSame(['content' => 'content_text'], Search::HTML_COLUMNS['mdsg_krepo'] ?? null);

        $sql = (string) file_get_contents(dirname(__DIR__) . '/assets/install/mdsg_krepo.sql');

        self::assertMatchesRegularExpression('/\bcontent_text\b/i', $sql);
    }
}
