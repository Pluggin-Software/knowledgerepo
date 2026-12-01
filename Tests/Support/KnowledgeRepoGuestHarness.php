<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests\Support;

use estuaries\Core;
use estuaries_modules\KnowledgeRepo\ExternalShares;
use estuaries_modules\KnowledgeRepo\KnowledgeRepo;
use ReflectionClass;
use ReflectionProperty;
use Tests\Support\FakeDB;
use Tests\Support\MemoryFlood;
use Tests\Support\Paths;

/**
 * A Knowledge Repo mounted on the public page (3.16.0, /shared, page 39) for
 * the outside door's tests: a FakeDB answering from the arrays below, the
 * real ExternalShares on it, a MemoryFlood, and the outside answers recorded
 * instead of sent (so nothing exits and nothing reaches the browser).
 *
 * The arrays are the database: change one between two requests and the next
 * request sees it, which is how "access closes on the next request" is told.
 * Times are offsets from now; no test names a date.
 */
trait KnowledgeRepoGuestHarness
{
    protected FakeDB $db;
    protected MemoryFlood $flood;

    /** @var list<array{status:int, headers:string[], body:string, location:?string, file:?string}> */
    protected array $sent = [];

    /** @var array<int, ?string> page id => roles */
    protected array $pages = [39 => null, 3 => '3'];

    /** @var array<int, array> mdsg_krepo rows */
    protected array $articles = [];

    /** @var array<int, array> mdsg_krepo_cats rows */
    protected array $folders = [];

    /** @var array<int, int[]> folder id => the article ids filed in it now */
    protected array $filed = [];

    /** @var array<int, array> mdsg_krepo_external rows */
    protected array $external = [];

    /** @var array<int, bool> user id => active and not deleted */
    protected array $accounts = [28 => true, 40 => true];

    /** @var int[] users holding Super User, Admin or [Knowledge Repo] Admin */
    protected array $admins = [];

    /** @var array<int, array{0:string,1:string}> */
    protected array $names = [28 => ['Kevin', 'Bruce'], 40 => ['Ada', 'Admin']];

    /** Where Secrets keeps its key for a test that seals a link's token (3.17.0); null is the temp folder. */
    protected ?string $config_root = null;

    private array $saved_session = [];
    private array $saved_server = [];

    protected function setUpGuestDoor(): void
    {
        $this->saved_session = $_SESSION ?? [];
        $this->saved_server  = $_SERVER;
        $_SESSION = [];
        $_SERVER['REMOTE_ADDR']     = '198.51.100.7';
        $_SERVER['HTTP_USER_AGENT'] = 'GuestDoorTest';
        $this->flood = new MemoryFlood();
        $this->flood->time = time();
    }

    protected function tearDownGuestDoor(): void
    {
        $_SESSION = $this->saved_session;
        $_SERVER  = $this->saved_server;
    }

    /** A live guest share, by default 30 days to go, made by Kevin (28). */
    protected function share(int $id, string $type, int $target, string $token, array $over = []): void
    {
        $this->external[$id] = $over + [
            'mdsg_krepo_external_id' => $id,
            'kind'         => 'guest',
            'target_type'  => $type,
            'target_id'    => $target,
            'email'        => 'guest@partner.org',
            'token_hash'   => ExternalShares::hash($token),
            'created_by'   => 28,
            'expires_at'   => date('Y-m-d H:i:s', time() + 30 * 86400),
            'revoked_at'   => null,
            'last_used_at' => null,
        ];
    }

    /**
     * A live open link (3.17.0), 30 days to go, made by Kevin (28; a test
     * puts him in $admins for it to work). The token is hashed; a test that
     * wants Copy public link seals it in $over['token_sealed'].
     */
    protected function link(int $id, string $type, int $target, string $token, array $over = []): void
    {
        $this->external[$id] = $over + [
            'mdsg_krepo_external_id' => $id,
            'kind'          => 'link',
            'target_type'   => $type,
            'target_id'     => $target,
            'email'         => null,
            'token_hash'    => ExternalShares::hash($token),
            'token_sealed'  => null,
            'password_hash' => null,
            'created_by'    => 28,
            'expires_at'    => date('Y-m-d H:i:s', time() + 30 * 86400),
            'revoked_at'    => null,
            'last_used_at'  => null,
        ];
    }

    protected function article(int $id, array $over = []): void
    {
        $this->articles[$id] = $over + [
            'mdsg_krepo_id'    => $id,
            'title'            => 'Printer notes',
            'content'          => '<p>Use the <strong>back</strong> tray.</p>',
            'imported_from'    => null,
            'import_unchecked' => 0,
            'user_id'          => 28,
            'is_private'       => 1,
            'deleted'          => 0,
            'secret_field'     => 'ZZ-SECRET-ZZ',
        ];
    }

    protected function folder(int $id, array $over = []): void
    {
        $this->folders[$id] = $over + ['mdsg_krepo_cats_id' => $id, 'title' => 'Board papers', 'user_id' => 28, 'is_private' => 1, 'deleted' => 0];
    }

    private function live(array $row): bool
    {
        return $row['revoked_at'] === null && $row['expires_at'] > date('Y-m-d H:i:s');
    }

    /**
     * The module on page $page_id (39, the public page, unless a test says
     * otherwise; 0 for no page, as PostRouter builds it), at $url (the segments after /shared), with $staff signed in
     * as well if given.
     */
    protected function door(array $url = [], int $page_id = 39, ?int $staff = null): KnowledgeRepo
    {
        $this->db = new FakeDB();
        $this->db->tablesDefault(true);
        $this->db->answerByQuery([
            'SELECT roles FROM core_pages WHERE core_pages_id = :id' => fn(array $v) => array_key_exists($v['id'], $this->pages) ? ['roles' => $this->pages[$v['id']]] : [],
            "AND (roles IS NULL OR TRIM(roles) = '')"               => [['page_url' => '/shared']],
            'information_schema'                                    => ['c' => 1],
            "WHERE token_hash = :hash AND kind = 'guest'"           => fn(array $v) => array_values(array_filter(
                $this->external,
                fn(array $r) => $r['kind'] === 'guest' && $r['token_hash'] === $v['hash'] && $this->live($r)
            )),
            //open links (3.17.0)
            "WHERE token_hash = :hash AND kind = 'link'"            => fn(array $v) => array_values(array_filter(
                $this->external,
                fn(array $r) => $r['kind'] === 'link' && $r['token_hash'] === $v['hash'] && $this->live($r)
            )),
            "WHERE mdsg_krepo_external_id = :id AND kind = 'link'"  => fn(array $v) => isset($this->external[$v['id']])
                && $this->external[$v['id']]['kind'] === 'link' && $this->live($this->external[$v['id']])
                ? $this->external[$v['id']] : [],
            "WHERE e.kind = 'link' AND e.target_type = :type"       => fn(array $v) => array_values(array_map(
                fn(array $r) => $r + ['views' => 0],
                array_reverse(array_filter($this->external, fn(array $r) => $r['kind'] === 'link'
                    && $r['target_type'] === $v['type'] && $r['target_id'] === $v['target'] && $this->live($r)))
            )),
            'SELECT title, deleted FROM mdsg_krepo_cats WHERE'      => fn(array $v) => $this->folders[$v['id']] ?? [],
            'SELECT deleted FROM mdsg_krepo WHERE mdsg_krepo_id = :article' => fn(array $v) => isset($this->articles[$v['article']]) ? ['deleted' => $this->articles[$v['article']]['deleted']] : [],
            'JOIN mdsg_krepo_cats c ON c.mdsg_krepo_cats_id = e.target_id' => fn(array $v) => array_values(array_map(
                fn(array $r) => $r + ['folder_title' => $this->folders[$r['target_id']]['title']],
                array_filter($this->external, fn(array $r) => $r['kind'] === 'guest' && $r['email'] === $v['email'] && $r['target_type'] === 'category'
                    && $this->live($r) && isset($this->folders[$r['target_id']]) && (int) $this->folders[$r['target_id']]['deleted'] === 0)
            )),
            "WHERE kind = 'guest' AND email = :email"               => fn(array $v) => array_values(array_filter(
                $this->external,
                fn(array $r) => $r['kind'] === 'guest' && $r['email'] === $v['email'] && $this->live($r)
            )),
            'WHERE lu.mdsg_krepo_cats_id = :folder AND lu.mdsg_krepo_id = :article' => fn(array $v) => [
                'c' => isset($this->folders[$v['folder']]) && (int) $this->folders[$v['folder']]['deleted'] === 0
                    && in_array($v['article'], $this->filed[$v['folder']] ?? [], true) ? 1 : 0,
            ],
            'FROM user_registry WHERE user_id = :id AND active = 1' => fn(array $v) => !empty($this->accounts[$v['id']]) ? ['user_id' => $v['id']] : [],
            'SELECT user_id, is_private, deleted FROM mdsg_krepo WHERE' => fn(array $v) => $this->articles[$v['id']] ?? [],
            'SELECT user_id, is_private, deleted FROM mdsg_krepo_cats WHERE' => fn(array $v) => $this->folders[$v['id']] ?? [],
            'FROM user_roles_lu WHERE user_id = :id'                => fn(array $v) => ['c' => in_array($v['id'], $this->admins, true) ? 1 : 0],
            'SELECT mdsg_krepo_id, title, content, imported_from FROM mdsg_krepo' => function (array $v): array {
                $a = $this->articles[$v['id']] ?? null;

                return $a && (int) $a['deleted'] === 0 && (int) $a['import_unchecked'] === 0 ? $a : [];
            },
            'SELECT k.mdsg_krepo_id, k.title'                       => fn(array $v) => array_values(array_filter(array_map(
                fn(int $id) => $this->articles[$id] ?? null,
                $this->filed[$v['folder']] ?? []
            ), fn($a) => $a && (int) $a['deleted'] === 0 && (int) $a['import_unchecked'] === 0)),
            'SELECT created_by FROM mdsg_krepo_external'            => fn(array $v) => $this->external[$v['id']] ?? [],
            'FROM users WHERE user_id = :id'                        => fn(array $v) => isset($this->names[$v['id']])
                ? ['user_first' => $this->names[$v['id']][0], 'user_last' => $this->names[$v['id']][1]] : [],
        ]);

        $core = $this->createStub(Core::class);
        $core->site     = ['core_sites_id' => 3, 'site_name' => 'Example Intranet'];
        $core->session  = $staff ? ['user' => ['user_id' => $staff], 'user_roles' => [3]] : ['user_roles' => []];
        $core->app_root = sys_get_temp_dir();
        $core->config_root = $this->config_root ?? sys_get_temp_dir();
        $core->full_base_web_url = 'https://site.test';

        $repo = (new ReflectionClass(KnowledgeRepo::class))->newInstanceWithoutConstructor();
        $repo->core             = $core;
        $repo->db               = $this->db;
        $repo->module_path      = Paths::module('KnowledgeRepo');
        //page 0: no page row at all, the way PostRouter builds the module
        $repo->module_page_vars = $page_id === 0
            ? []
            : ['core_pages_id' => $page_id, 'page_url' => $page_id === 39 ? '/shared' : '/apps/knowledge-repo'];
        $repo->module_config    = ['roles' => ['[Knowledge Repo] Admin' => 77]];
        $repo->url_array        = $url;
        $repo->links            = ['index' => '/apps/knowledge-repo', 'article' => '/apps/knowledge-repo/article', 'categories' => '/apps/knowledge-repo/categories'];
        $repo->get              = [];
        $repo->post             = [];
        (new ReflectionProperty(KnowledgeRepo::class, 'css_folder'))->setValue($repo, '/modules/KnowledgeRepo/assets/css');
        (new ReflectionProperty(KnowledgeRepo::class, 'js_folder'))->setValue($repo, '/modules/KnowledgeRepo/assets/js');
        (new ReflectionProperty(KnowledgeRepo::class, 'me'))->setValue($repo, (int) $staff);
        (new ReflectionProperty(KnowledgeRepo::class, 'my_roles'))->setValue($repo, $staff ? [3] : []);
        (new ReflectionProperty(KnowledgeRepo::class, 'external_shares'))->setValue($repo, new ExternalShares($this->db));
        (new ReflectionProperty(KnowledgeRepo::class, 'guest_flood'))->setValue($repo, $this->flood);
        (new ReflectionProperty(KnowledgeRepo::class, 'outside_sender'))->setValue($repo, function (array $response): void {
            $this->sent[] = $response;
        });
        (new ReflectionProperty(KnowledgeRepo::class, 'share_notifier'))->setValue($repo, function (): void {});
        (new ReflectionProperty(KnowledgeRepo::class, 'guest_inviter'))->setValue($repo, function (): bool {
            throw new \LogicException('nothing on the outside door sends an invitation');
        });

        return $repo;
    }

    /** The last outside answer. */
    protected function last(): array
    {
        $this->assertNotEmpty($this->sent, 'nothing was sent');

        return $this->sent[array_key_last($this->sent)];
    }

    /** Sign the guest in with $token, as the landing page's post does. */
    protected function sign_in(string $token): array
    {
        $this->door()->guest_signin([], ['token' => $token]);

        return $this->last();
    }

    /** @return list<array{method:string, query:string, params:array}> every write the FakeDB saw */
    protected function writes(): array
    {
        return array_values(array_filter(
            array_merge(...array_map(fn(string $m) => $this->db->callsTo($m), ['insert', 'update', 'delete', 'insert_form', 'update_form', 'install_script'])),
            static fn() => true
        ));
    }
}
