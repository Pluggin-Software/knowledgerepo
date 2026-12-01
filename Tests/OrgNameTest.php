<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use estuaries\Core;
use estuaries\Csrf;
use estuaries\Settings;
use estuaries_modules\KnowledgeRepo\KnowledgeRepo;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\FakeDB;
use Tests\Support\Paths;

/**
 * "Your organization's name" (Kevin, 2026-12-01): a setting for the sharing
 * wording ("Everyone at X", "Sharing outside X…", the share dialog, the
 * guides) that used to read the site's own name outright — KnowledgeRepo
 * 3.18.2's site_name(), renamed org_name() now that there is a setting to
 * check first. On the Shared outside screen only: [Knowledge Repo] Admin or
 * a site admin, re-checked by submit_org_name() itself. The setting wins
 * when set and non-blank; otherwise the site's own name; otherwise "this
 * site" — never MDSG.
 *
 * Settings::$cache is a static, process-wide cache (see
 * web/modules/Meetings/Tests/Support/MeetingsHarness.php's own note on it):
 * every test here forgets it before acting and after, so neither an earlier
 * nor a later test in the same process sees the wrong answer.
 */
final class OrgNameTest extends TestCase
{
    private array $saved_session = [];

    protected function setUp(): void
    {
        $this->saved_session = $_SESSION ?? [];
        Settings::forget();
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->saved_session;
        Settings::forget();
    }

    /**
     * @param list<array{setting_key:string, setting_value:?string}> $settings_rows what
     *        Settings::get()'s own SELECT finds — empty means no row at all.
     */
    private function repo(int $me, array $roles, bool $admin, array $settings_rows = [], ?string $site_name = 'Example Intranet'): KnowledgeRepo
    {
        $repo = (new ReflectionClass(KnowledgeRepo::class))->newInstanceWithoutConstructor();

        $db = new FakeDB();
        $db->answerByQuery([
            'FROM core_settings' => $settings_rows,
        ]);

        $core = $this->createStub(Core::class);
        $core->db                = $db;
        $core->site               = ['core_sites_id' => 3, 'site_name' => $site_name];
        $core->session            = $me ? ['user' => ['user_id' => $me], 'user_roles' => $roles] : ['user_roles' => []];
        $core->full_base_web_url  = 'https://site.test';

        $repo->core        = $core;
        $repo->db          = $db;
        $repo->post        = [];
        $repo->get         = [];
        $repo->is_admin    = $admin;
        $repo->module_path = Paths::module('KnowledgeRepo');
        $repo->links       = [
            'index'         => '/apps/knowledge-repo',
            'sharedoutside' => '/apps/knowledge-repo/sharedoutside',
        ];
        (new ReflectionProperty(KnowledgeRepo::class, 'me'))->setValue($repo, $me);
        (new ReflectionProperty(KnowledgeRepo::class, 'my_roles'))->setValue($repo, $roles);

        return $repo;
    }

    private function orgName(KnowledgeRepo $repo): string
    {
        return (new ReflectionMethod(KnowledgeRepo::class, 'org_name'))->invoke($repo);
    }

    /** Settings writes made against core_settings under our own key, in order. */
    private function orgNameWrites(KnowledgeRepo $repo): array
    {
        /** @var FakeDB $db */
        $db = $repo->db;

        return array_values(array_filter(
            $db->callsTo('insert'),
            static fn(array $i): bool => str_contains($i['query'], 'core_settings')
                && ($i['params']['k'] ?? null) === KnowledgeRepo::ORG_NAME_SETTING
        ));
    }

    /* ----------------------------------------------------- resolution order */

    public function testTheSettingWinsOverTheSiteName(): void
    {
        $repo = $this->repo(28, [1], true, [
            ['setting_key' => KnowledgeRepo::ORG_NAME_SETTING, 'setting_value' => 'Example University'],
        ], 'Example Intranet');

        $this->assertSame('Example University', $this->orgName($repo));
    }

    public function testABlankSettingFallsBackToTheSiteName(): void
    {
        $repo = $this->repo(28, [1], true, [
            ['setting_key' => KnowledgeRepo::ORG_NAME_SETTING, 'setting_value' => '   '],
        ], 'Example Intranet');

        $this->assertSame('Example Intranet', $this->orgName($repo));
    }

    public function testNoSettingRowAtAllFallsBackToTheSiteName(): void
    {
        $repo = $this->repo(28, [1], true, [], 'Example Intranet');

        $this->assertSame('Example Intranet', $this->orgName($repo));
    }

    public function testBothTheSettingAndTheSiteNameBlankReadsThisSite(): void
    {
        $repo = $this->repo(28, [1], true, [], '');

        $this->assertSame('this site', $this->orgName($repo));
    }

    /* --------------------------------------------------------------- saving */

    public function testSaveIsRefusedForANonAdmin(): void
    {
        $repo = $this->repo(28, [3], false);

        $saved = $repo->submit_org_name([], ['org_name' => 'Example University']);

        $this->assertFalse($saved);
        $this->assertSame([], $this->orgNameWrites($repo), 'a non-admin writes nothing');
    }

    public function testSaveIsRefusedWhenSignedOut(): void
    {
        $repo = $this->repo(0, [], false);

        $saved = $repo->submit_org_name([], ['org_name' => 'Example University']);

        $this->assertFalse($saved);
        $this->assertSame([], $this->orgNameWrites($repo));
    }

    /** The cap is applied before the trim, so a cut that lands on a space leaves no trailing space behind. */
    public function testSaveTrimsAndCapsAtOneHundredTwentyCharacters(): void
    {
        $repo = $this->repo(28, [1], true);

        //character 120 (index 119) is a space: the cap keeps 119 A's + that
        //space, and the trim that follows drops the space
        $padded = str_repeat('A', 119) . ' ' . str_repeat('B', 50);

        $saved = $repo->submit_org_name([], ['org_name' => '   ' . $padded . '   ']);

        $this->assertTrue($saved);
        $writes = $this->orgNameWrites($repo);
        $this->assertCount(1, $writes);
        $this->assertSame(str_repeat('A', 119), $writes[0]['params']['v']);
    }

    public function testSavingBlankClearsTheSetting(): void
    {
        $repo = $this->repo(28, [1], true);

        $saved = $repo->submit_org_name([], ['org_name' => '   ']);

        $this->assertTrue($saved);
        $writes = $this->orgNameWrites($repo);
        $this->assertCount(1, $writes);
        $this->assertNull($writes[0]['params']['v'], 'a blank save hands control back to the site\'s own name');
    }

    /* ------------------------------------------------------------- the form */

    /** FormsCarryCsrfTokenTest already sweeps the template source; this renders it. */
    public function testTheSettingsFormCarriesACsrfTokenAndSavesByItsOwnMethod(): void
    {
        $repo = $this->repo(28, [1], true, [], 'Example Intranet');
        //shared_outside_table()'s own overview query: no live shares
        /** @var FakeDB $db */
        $db = $repo->db;
        $db->willReturn('select', ['c' => 0]);

        $out = $repo->rout_sharedoutside();

        $this->assertStringContainsString("name='" . Csrf::FIELD . "'", $out);
        $this->assertStringContainsString('name="usemethod" value="submit_org_name"', $out);
        $this->assertStringContainsString('name="org_name"', $out);
        $this->assertStringContainsString("Your organization's name", $out);
    }

    public function testASignedOutOrNonAdminRequestNeverSeesTheSettingsForm(): void
    {
        $signedOut = $this->repo(0, [], false);
        $nonAdmin  = $this->repo(28, [3], false);

        $this->assertStringNotContainsString('submit_org_name', $signedOut->rout_sharedoutside());
        $this->assertStringNotContainsString('submit_org_name', $nonAdmin->rout_sharedoutside());
    }
}
