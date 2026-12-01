<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use estuaries\Templater;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * KnowledgeRepo's rows of core's AutoescapedTemplatesRenderTest, kept with
 * the module: the share dialog's two pickers are built in PHP (names already
 * escaped there, printed |raw), the title is typed by staff and must be
 * escaped; the guest invitation's note is escaped, then nl2br's <br>s kept.
 */
final class AutoescapeRenderTest extends TestCase
{
    private const T = __DIR__ . '/../assets/templates/';
    private const MARK = '<em id="kept">kept</em>';
    private const HOSTILE = '<script>bad()</script>';

    public static function rows(): array
    {
        return [
            'the share dialog, people' => ['share-dialog.twig', [
                'target' => 'article', 'can_add' => true, 'rows' => [], 'role_counts' => [],
                'people_picker' => self::MARK,
                'title'         => self::HOSTILE,
            ]],
            'the share dialog, roles' => ['share-dialog.twig', [
                'target' => 'folder', 'can_add' => true, 'role_counts' => [],
                'role_picker' => '<select id="rp"></select>',
                'rows'        => [['key' => 'user:12', 'kind' => 'user', 'name' => self::HOSTILE, 'email' => '', 'level' => 'viewer']],
            ], null, '<select id="rp"></select>'],
            'the share dialog, guests' => ['share-dialog.twig', [
                'target' => 'article', 'can_add' => true, 'can_invite' => true, 'rows' => [], 'role_counts' => [],
                'people_picker'  => self::MARK,
                'expiry_choices' => [['days' => 30, 'label' => '30 days']],
                'guests'         => [['id' => 5, 'email' => self::HOSTILE, 'expired' => false, 'inactive' => false, 'until' => 'expires Dec 4', 'opened' => 'never opened']],
                'pending'        => [['email' => self::HOSTILE, 'days' => 30, 'label' => '30 days']],
                'invite_email'   => self::HOSTILE,
            ]],
            'the guest invitation' => ['email-guest-invite.twig', [
                'from_name' => self::HOSTILE, 'what' => 'the article', 'title' => self::HOSTILE,
                'note'      => "one\ntwo " . self::HOSTILE, 'site_name' => 'MDSG', 'expires' => 'December 4, 2026',
                'url'       => 'https://site.test/shared/guest#t=abc',
            ], null, 'one<br />'],
        ];
    }

    #[DataProvider('rows')]
    public function testMarkupSurvivesAndTextIsEscaped(string $file, array $values, array|false|null $probe = null, string $kept = self::MARK): void
    {
        $full = self::T . $file;
        $this->assertSame('html', Templater::autoescape_for($full), "{$file} is not on AUTOESCAPE_PATHS");

        $html = $this->render($full, $values);
        $this->assertStringContainsString($kept, $html, "{$file} escaped a value it should print |raw");

        if ($probe === false) {
            return;
        }
        $probed = $probe === null ? $html : $this->render($full, $probe);
        $this->assertStringNotContainsString(self::HOSTILE, $probed);
        $this->assertStringContainsString('&lt;script&gt;', $probed);
    }

    private function render(string $file, array $values): string
    {
        return Templater::fill_template($file, null, $values + ['csrf_field' => '', 'csrf_token' => 't']);
    }
}
