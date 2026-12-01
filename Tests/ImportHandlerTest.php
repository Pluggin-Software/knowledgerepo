<?php
declare(strict_types=1);

namespace estuaries_modules\KnowledgeRepo\Tests;

use Tests\Support\Paths;
use estuaries\Core;
use estuaries\Tags;
use estuaries_modules\KnowledgeRepo\Importer;
use estuaries_modules\KnowledgeRepo\KnowledgeRepo;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\FakeDB;

/**
 * Importing (3.14.0): one file in, one private article out, marked until its
 * author checks it, filed where it was dropped when that is allowed.
 */
final class ImportHandlerTest extends TestCase
{
    private FakeDB $db;

    /** @var list<array{string, string}> pictures the seam was asked to store */
    private array $stored = [];

    /** @var list<string> the name each stored file was given for core_files */
    private array $names = [];

    private function repo(bool $fileable = true): KnowledgeRepo
    {
        $repo = (new ReflectionClass(KnowledgeRepo::class))->newInstanceWithoutConstructor();

        $this->db = new FakeDB();
        $this->db->tablesDefault(true);
        $this->db->tableExists('core_tags', false);
        $this->db->willReturn('insert', 77);
        $this->db->answerByQuery([
            'information_schema'                       => ['c' => 1],
            //file_article()'s "may file here" check
            'WHERE c.mdsg_krepo_cats_id = :folder AND' => ['c' => $fileable ? 1 : 0],
            //the title already in that folder?
            'AND k.title = :title'                     => ['c' => 0],
            //non-empty only for folder 6, so a share note proves get_shares() was
            //called with it; a fix that stops passing a refused folder through
            //never asks, and the note stays quiet regardless of what sharing exists
            'FROM mdsg_krepo_shares'                   => fn(array $v) => ($v['id'] ?? null) === 6
                ? [['grantee_type' => 'role', 'grantee_id' => 1, 'can_edit' => 0, 'name' => 'Staff']]
                : [],
            //the trailing ' c' keeps this off get_article()'s unrelated
            //mdsg_krepo_cats_lu lookup (article_folder_paths()), which the
            //bare fragment used to swallow as a bogus category row
            'FROM mdsg_krepo_cats c'                   => ['mdsg_krepo_cats_id' => 5, 'is_private' => 0, 'user_id' => null, 'is_system' => 0, 'title' => 'Software'],
            'COUNT(*) AS c'                            => ['c' => 0],
        ]);

        $repo->core  = $this->createStub(Core::class);
        $repo->db    = $this->db;
        $repo->links = ['article' => '/k/article', 'index' => '/k'];
        (new ReflectionProperty(KnowledgeRepo::class, 'me'))->setValue($repo, 7);
        (new ReflectionProperty(KnowledgeRepo::class, 'my_roles'))->setValue($repo, [3]);
        (new ReflectionProperty(KnowledgeRepo::class, 'tags'))->setValue(
            $repo,
            new Tags($this->db, [KnowledgeRepo::TAG_TABLE => ['label' => 'Knowledge Repo articles', 'owner' => 'KnowledgeRepo']])
        );
        $this->stored = [];
        $this->names  = [];
        (new ReflectionProperty(KnowledgeRepo::class, 'import_image_store'))->setValue(
            $repo,
            function (string $bytes, string $ext, string $name = ''): ?string {
                $this->stored[] = [$bytes, $ext];
                $this->names[]  = $name;

                return '/assets/uploads/krepo/' . count($this->stored) . '.' . $ext;
            }
        );

        return $repo;
    }

    private function import(KnowledgeRepo $repo, string $bytes, string $name, int $folder = 5): array
    {
        return (new ReflectionMethod(KnowledgeRepo::class, 'import_bytes'))->invoke($repo, $bytes, $name, $folder);
    }

    private function articleInsert(): array
    {
        foreach ($this->db->callsTo('insert') as $call) {
            if (str_contains($call['query'], 'INSERT INTO mdsg_krepo (')) {
                return $call;
            }
        }
        self::fail('no article was inserted');
    }

    public function testAFileBecomesAPrivateMarkedArticleInTheFolder(): void
    {
        $out = $this->import($this->repo(), "Hello\n\nWorld", 'Printer_notes.txt');

        self::assertTrue($out['ok']);
        self::assertSame(77, $out['id']);
        self::assertSame('/k/article/77', $out['url']);

        $p = $this->articleInsert()['params'];
        self::assertSame('Printer notes', $p['title']);
        self::assertSame('<p>Hello</p><p>World</p>', $p['content']);
        self::assertSame(1, $p['is_private']);
        self::assertSame(7, $p['user_id']);
        self::assertSame('Printer_notes.txt', $p['imported_from']);
        self::assertSame(1, $p['import_unchecked']);

        $filed = array_filter($this->db->callsTo('insert'), fn($c) => str_contains($c['query'], 'mdsg_krepo_cats_lu') && ($c['params']['cat'] ?? null) === 5);
        self::assertNotEmpty($filed, 'filed in the folder it was dropped on');
    }

    public function testAFolderTheAuthorMayNotFileInIsLeftAlone(): void
    {
        $out = $this->import($this->repo(false), 'Hi', 'a.txt');

        self::assertTrue($out['ok']);
        $filed = array_filter($this->db->callsTo('insert'), fn($c) => str_contains($c['query'], 'mdsg_krepo_cats_lu') && ($c['params']['cat'] ?? null) === 5);
        self::assertEmpty($filed, 'only My Personal Articles, which every private article is in');
    }

    /**
     * A refused folder id is only a request (fix round 1): it must never reach
     * the title-uniqueness check or the share count, both of which would leak
     * something about a folder this user cannot file into, and the author sees
     * a note saying where the article actually landed instead.
     */
    public function testARefusedFolderIsNotUsedForTheTitleOrShareCheck(): void
    {
        $out = $this->import($this->repo(false), 'Hi', 'a.txt', 6);

        self::assertTrue($out['ok']);
        self::assertStringContainsString("kept in My Personal Articles: you can't file in that folder", $out['note']);
        self::assertStringNotContainsString('shared with', $out['note']);

        foreach ($this->db->callsTo('select') as $call) {
            if (str_contains($call['query'], 'AND k.title = :title')) {
                self::assertNotSame(6, $call['params']['folder'] ?? null, 'the title check must not be asked against the refused folder');
            }
        }
    }

    /**
     * The fallback personal folder is one shared system row holding every
     * user's private articles, so its own title check must be narrowed to this
     * user's rows or "(2)" would answer whether SOMEONE ELSE already has that
     * title there.
     */
    public function testThePersonalFolderTitleCheckIsRestrictedToThisUser(): void
    {
        $this->import($this->repo(false), 'Hi', 'a.txt', 6);

        $title_check = null;
        foreach ($this->db->callsTo('select') as $call) {
            if (str_contains($call['query'], 'AND k.title = :title')) {
                $title_check = $call;
            }
        }

        self::assertNotNull($title_check, 'no title check was made');
        self::assertStringContainsString('AND k.user_id = :me', $title_check['query']);
        self::assertSame(7, $title_check['params']['me'] ?? null);
    }

    public function testATitleAlreadyThereGetsANumber(): void
    {
        $repo = $this->repo();
        //"Notes" is taken; the second asking, "Notes (2)", is free
        $calls = 0;
        $this->db->answerByQuery(['AND k.title = :title' => function () use (&$calls) {
            return ['c' => $calls++ === 0 ? 1 : 0];
        }]);

        $this->import($repo, 'Hi', 'Notes.txt');

        self::assertSame('Notes (2)', $this->articleInsert()['params']['title']);
    }

    public function testPicturesAreStoredAndTheirAddressesPutIn(): void
    {
        $img = imagecreatetruecolor(2, 2);
        ob_start();
        imagepng($img);
        $png = base64_encode((string) ob_get_clean());
        $eml = "From: a@b.org\r\nSubject: Logo\r\nContent-Type: text/html\r\n\r\n<p>See <img src=\"data:image/png;base64,{$png}\"></p>\r\n";

        $this->import($this->repo(), $eml, 'logo.eml');

        self::assertCount(1, $this->stored);
        self::assertSame('png', $this->stored[0][1]);
        self::assertStringContainsString('src="/assets/uploads/krepo/1.png"', $this->articleInsert()['params']['content']);
        self::assertStringNotContainsString('krepo-import-img:', $this->articleInsert()['params']['content']);
    }

    public function testARefusedFileWritesNothing(): void
    {
        $out = $this->import($this->repo(), 'x', 'old.doc');

        self::assertSame(['ok' => false, 'error' => 'Old Word format. Open it in Word and save as .docx.'], $out);
        self::assertSame([], $this->db->callsTo('insert'));
    }

    public function testTheBodyIsSanitized(): void
    {
        $this->import($this->repo(), "From: a@b.org\r\nSubject: x\r\nContent-Type: text/html\r\n\r\n<p onclick=\"evil()\">Hi</p>\r\n", 'x.eml');

        self::assertStringNotContainsString('onclick', $this->articleInsert()['params']['content']);
    }

    public function testSignedOutIsRefusedAndWritesNothing(): void
    {
        $repo = $this->repo();
        (new ReflectionProperty(KnowledgeRepo::class, 'me'))->setValue($repo, 0);

        $out = json_decode($repo->ajax_import_file([], ['folder' => 5]), true);

        self::assertFalse($out['ok']);
        self::assertSame([], $this->db->callsTo('insert'));
    }

    public function testTheHandlerIsOnTheRequestSurface(): void
    {
        self::assertContains('ajax_import_file', KnowledgeRepo::REQUEST_METHODS);
    }

    /* ----------------------------------------------- checking an import --- */

    private function checked(KnowledgeRepo $repo, array $article, bool $in_shelf): void
    {
        $this->db->answerByQuery([
            'SELECT k.*, u.user_first'     => $article,
            'AND c.is_private = 0'         => ['c' => $in_shelf ? 1 : 0],
        ]);
        $core = $this->createStub(Core::class);
        $repo->core = $core;

        $repo->import_checked([], ['mdsg_krepo_id' => $article['mdsg_krepo_id']]);
    }

    private const IMPORTED = ['mdsg_krepo_id' => 77, 'title' => 'Notes', 'content' => '<p>x</p>', 'user_id' => 7,
                              'is_private' => 1, 'import_unchecked' => 1, 'imported_from' => 'Notes.txt', 'deleted' => 0];

    public function testLooksRightInAShelfFolderClearsTheMarkAndShares(): void
    {
        $this->checked($repo = $this->repo(), self::IMPORTED, true);

        $sql = implode("\n", array_column($this->db->callsTo('update'), 'query'));
        self::assertStringContainsString('import_unchecked = 0', $sql);
        self::assertStringContainsString('is_private = 0', $sql);
    }

    public function testLooksRightInAPrivateFolderOnlyClearsTheMark(): void
    {
        $this->checked($this->repo(), self::IMPORTED, false);

        $sql = implode("\n", array_column($this->db->callsTo('update'), 'query'));
        self::assertStringContainsString('import_unchecked = 0', $sql);
        self::assertStringNotContainsString('is_private = 0', $sql);
    }

    public function testSomeoneWhoMayNotManageItChangesNothing(): void
    {
        $this->checked($this->repo(), ['user_id' => 99] + self::IMPORTED, true);

        self::assertSame([], $this->db->callsTo('update'));
    }

    public function testASaveInTheEditorClearsTheMark(): void
    {
        $source = \Tests\Support\SourceOf::method(KnowledgeRepo::class, 'save_article');

        self::assertStringContainsString('import_unchecked = 0', $source);
    }

    public function testCheckingIsOnTheRequestSurface(): void
    {
        self::assertContains('import_checked', KnowledgeRepo::REQUEST_METHODS);
    }

    /** Where Looks right sends the author: back to the list of imports still to check, when asked and when any are left. */
    private function checkedThen(string $then, int $left): ?string
    {
        $repo = $this->repo();
        $this->db->answerByQuery([
            'SELECT k.*, u.user_first' => self::IMPORTED,
            'AND c.is_private = 0'     => ['c' => 0],
            'k.import_unchecked = 1'   => ['c' => $left],
        ]);
        $redirect = null;
        $core     = $this->createStub(Core::class);
        $core->method('post_save_action')->willReturnCallback(function ($ok, $error, $to) use (&$redirect): void {
            $redirect = $to;
        });
        $repo->core = $core;

        $repo->import_checked([], ['mdsg_krepo_id' => 77, 'then' => $then]);

        return $redirect;
    }

    public function testLooksRightCanReturnToTheImportReview(): void
    {
        self::assertSame('/k?cat=imported', $this->checkedThen('review', 2));
    }

    public function testWithNothingLeftToReviewItStaysOnTheArticle(): void
    {
        self::assertSame('/k/article/77', $this->checkedThen('review', 0));
    }

    public function testPlainLooksRightStaysOnTheArticle(): void
    {
        self::assertSame('/k/article/77', $this->checkedThen('', 2));
    }

    /** "Looks right, next": straight to the next unchecked import, the one imported after this, else the first. */
    public function testLooksRightNextOpensTheNextImport(): void
    {
        $repo = $this->repo();
        $this->db->answerByQuery([
            'SELECT k.*, u.user_first'                 => self::IMPORTED,
            'AND c.is_private = 0'                     => ['c' => 0],
            'k.import_unchecked = 1 AND k.mdsg_krepo_id <> :except' => ['c' => 2],
            'ORDER BY k.mdsg_krepo_id > :after DESC'   => ['mdsg_krepo_id' => 81],
        ]);
        $to   = null;
        $note = null;
        $core = $this->createStub(Core::class);
        $core->method('post_save_action')->willReturnCallback(function ($ok, $error, $where) use (&$to, &$note): void {
            $to   = $where;
            $note = $ok;
        });
        $repo->core = $core;

        $repo->import_checked([], ['mdsg_krepo_id' => 77, 'then' => 'next']);

        self::assertSame('/k/article/81', $to);
        self::assertStringContainsString('2 left to check', (string) $note);
    }

    public function testLooksRightNextAfterTheLastOneSaysAllAreChecked(): void
    {
        $repo = $this->repo();
        $this->db->answerByQuery([
            'SELECT k.*, u.user_first' => self::IMPORTED,
            'AND c.is_private = 0'     => ['c' => 0],
            'k.import_unchecked = 1'   => ['c' => 0],
        ]);
        $to   = null;
        $note = null;
        $core = $this->createStub(Core::class);
        $core->method('post_save_action')->willReturnCallback(function ($ok, $error, $where) use (&$to, &$note): void {
            $to   = $where;
            $note = $ok;
        });
        $repo->core = $core;

        $repo->import_checked([], ['mdsg_krepo_id' => 77, 'then' => 'next']);

        self::assertSame('/k/article/77', $to);
        self::assertStringContainsString('All imports checked', (string) $note);
    }

    /** Several at once from the list: each is checked only if this reader may manage it. */
    public function testTickedImportsAreCheckedTogether(): void
    {
        $repo = $this->repo();
        $this->db->answerByQuery([
            'SELECT k.*, u.user_first' => function (array $params) {
                return match ((int) ($params['id'] ?? 0)) {
                    77      => self::IMPORTED,
                    78      => ['mdsg_krepo_id' => 78] + self::IMPORTED,
                    99      => ['mdsg_krepo_id' => 99, 'user_id' => 12] + self::IMPORTED,  //somebody else's
                    default => [],
                };
            },
            'AND c.is_private = 0'   => ['c' => 0],
            'k.import_unchecked = 1' => ['c' => 1],
        ]);
        $to   = null;
        $note = null;
        $core = $this->createStub(Core::class);
        $core->method('post_save_action')->willReturnCallback(function ($ok, $error, $where) use (&$to, &$note): void {
            $to   = $where;
            $note = $ok;
        });
        $repo->core = $core;

        $repo->import_checked_many([], ['ids' => ['77', '78', '99', 'x']]);

        $ids = array_map(static fn(array $c): int => (int) ($c['params']['id'] ?? 0), $this->db->callsTo('update'));
        sort($ids);
        self::assertSame([77, 78], $ids, 'not somebody else\'s, and not a non-number');
        self::assertStringContainsString('2 checked', (string) $note);
        self::assertSame('/k?cat=imported', $to, 'back to the list while any are left');
    }

    public function testARowsOwnButtonChecksOnlyThatRow(): void
    {
        $repo = $this->repo();
        $this->db->answerByQuery([
            'SELECT k.*, u.user_first' => self::IMPORTED,
            'AND c.is_private = 0'     => ['c' => 0],
            'k.import_unchecked = 1'   => ['c' => 0],
        ]);
        $core = $this->createStub(Core::class);
        $repo->core = $core;

        $repo->import_checked_many([], ['ids' => ['77', '78'], 'only' => '77']);

        self::assertSame([77], array_map(static fn(array $c): int => (int) $c['params']['id'], $this->db->callsTo('update')));
    }

    public function testCheckingManyIsOnTheRequestSurface(): void
    {
        self::assertContains('import_checked_many', KnowledgeRepo::REQUEST_METHODS);
    }

    public function testTheToCheckListOffersTicksAndButtons(): void
    {
        $html = \estuaries\Templater::fill_template(Paths::module('KnowledgeRepo') . '/assets/templates/content-list.twig', null, [
            'links'     => ['article' => '/k/article', 'index' => '/k', 'docx' => '/d', 'pdf' => '/p'],
            'list'      => ['th' => ['title' => '', 'author' => '', 'updated' => ''], 'pager' => '', 'count' => ''],
            'rows'      => [['mdsg_krepo_id' => 5, 'title' => 'Notes', 'is_private' => 1, 'is_mine' => true, 'import_unchecked' => 1,
                             'author' => 'Me', 'touched' => null, 'tags' => []]],
            'frag'      => '', 'folder_hits' => '', 'imported' => true, 'classname' => KnowledgeRepo::class,
        ]);

        self::assertStringContainsString('id="krepo_imports"', $html);
        self::assertStringContainsString('value="import_checked_many"', $html);
        self::assertMatchesRegularExpression('~<input type="checkbox" name="ids\[\]" value="5" form="krepo_imports"~', $html);
        self::assertMatchesRegularExpression('~<button[^>]*name="only" value="5"[^>]*form="krepo_imports"~', $html);
        self::assertStringContainsString('Looks right for all ticked', $html);
    }

    public function testAPdfImportShowsItsOriginalBesideIt(): void
    {
        $render = static fn(bool $original): string => \estuaries\Templater::fill_template(
            Paths::module('KnowledgeRepo') . '/assets/templates/content-article.twig',
            null,
            [
                'links'     => ['index' => '/k', 'article' => '/k/article', 'write' => '/k/write', 'docx' => '/d', 'pdf' => '/p', 'delete' => '/x', 'original' => '/k/original'],
                'article'   => self::IMPORTED + ['secret' => ['stored' => false], 'tags' => [], 'categories' => []],
                'import'    => ['banner' => true, 'shares' => false, 'from' => 'Guide.pdf', 'others' => 0, 'original' => $original],
                'classname' => KnowledgeRepo::class,
            ]
        );

        //through the module's own route, which checks the reader (uploads are
        //served sandboxed, and Chrome will not show a PDF in a sandbox)
        self::assertStringContainsString('<iframe class="krepo-compare-pdf" src="/k/original/77"', html_entity_decode($render(true)));
        self::assertStringContainsString('krepo-compare', $render(true));
        self::assertStringNotContainsString('<iframe', $render(false));
    }

    /** Only an original this import stored under uploads is shown, read from the link the import itself wrote. */
    public function testTheOriginalIsFoundOnlyWhereTheImportPutIt(): void
    {
        $find = new ReflectionMethod(KnowledgeRepo::class, 'import_original');
        $repo = $this->repo();

        self::assertSame('/assets/uploads/krepo/ab12.pdf', $find->invoke($repo, ['imported_from' => 'G.pdf', 'content' => '<p><a href="/assets/uploads/krepo/ab12.pdf">Original: G.pdf</a></p><p>x</p>']));
        self::assertNull($find->invoke($repo, ['imported_from' => 'G.docx', 'content' => '<p><a href="/assets/uploads/krepo/ab12.pdf">Original: G.pdf</a></p>']), 'not a PDF import');
        self::assertNull($find->invoke($repo, ['imported_from' => 'G.pdf', 'content' => '<p><a href="https://evil.example/x.pdf">Original: G.pdf</a></p>']), 'not ours');
        self::assertNull($find->invoke($repo, ['imported_from' => 'G.pdf', 'content' => '<p>Text first</p><p><a href="/assets/uploads/krepo/ab12.pdf">Original: G.pdf</a></p>']), 'only at the top');
    }

    /** The original is served only from inside uploads, only for an article this reader can see. */
    public function testTheOriginalFileIsOnlyFromUploads(): void
    {
        $root = sys_get_temp_dir() . '/orig-' . bin2hex(random_bytes(4));
        mkdir($root . '/assets/uploads/krepo', 0775, true);
        file_put_contents($root . '/assets/uploads/krepo/ab12.pdf', '%PDF-1.4');
        file_put_contents($root . '/secret.pdf', '%PDF-1.4');

        $repo = $this->repo();
        $core = $this->createStub(Core::class);
        $core->app_root = $root;
        $repo->core = $core;
        $file = new ReflectionMethod(KnowledgeRepo::class, 'original_file');
        $article = static fn(string $href): array => ['imported_from' => 'Guide.pdf', 'content' => '<p><a href="' . $href . '">Original: Guide.pdf</a></p>'];

        try {
            self::assertSame(['path' => realpath($root . '/assets/uploads/krepo/ab12.pdf'), 'name' => 'Guide.pdf'], $file->invoke($repo, $article('/assets/uploads/krepo/ab12.pdf')));
            self::assertNull($file->invoke($repo, $article('/assets/uploads/krepo/missing.pdf')));
            self::assertNull($file->invoke($repo, $article('/assets/uploads/../secret.pdf')), 'never out of uploads');
            self::assertNull($file->invoke($repo, []), 'an article this reader cannot see');
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    public function testTheReviewButtonShowsOnlyWhenOthersAreLeft(): void
    {
        $render = static fn(int $others): string => \estuaries\Templater::fill_template(
            Paths::module('KnowledgeRepo') . '/assets/templates/content-article.twig',
            null,
            [
                'links'     => ['index' => '/k', 'article' => '/k/article', 'write' => '/k/write', 'docx' => '/d', 'pdf' => '/p', 'delete' => '/x'],
                'article'   => self::IMPORTED + ['secret' => ['stored' => false], 'tags' => [], 'categories' => []],
                'import'    => ['banner' => true, 'shares' => false, 'from' => 'Notes.txt', 'others' => $others],
                'classname' => KnowledgeRepo::class,
            ]
        );

        self::assertStringContainsString('Looks right and return to import review', $render(3));
        self::assertStringContainsString('name="then" value="review"', $render(3));
        self::assertStringNotContainsString('return to import review', $render(0));
    }

    public function testTheBadgeAndBannerRender(): void
    {
        $dir  = Paths::module('KnowledgeRepo') . '/assets/templates/';
        $list = \estuaries\Templater::fill_template($dir . 'content-list.twig', null, [
            'links' => ['article' => '/k/article', 'index' => '/k', 'docx' => '/d', 'pdf' => '/p'],
            'list'  => ['th' => ['title' => '', 'author' => '', 'updated' => ''], 'pager' => '', 'count' => ''],
            'rows'  => [['mdsg_krepo_id' => 1, 'title' => 'Notes', 'is_private' => 1, 'is_mine' => true, 'import_unchecked' => 1,
                         'author' => 'Me', 'touched' => null, 'tags' => []]],
            'frag'  => '', 'folder_hits' => '',
        ]);
        self::assertStringContainsString('krepo-imported', $list);

        $page = \estuaries\Templater::fill_template($dir . 'content-article.twig', null, [
            'links'   => ['index' => '/k', 'article' => '/k/article', 'write' => '/k/write', 'docx' => '/d', 'pdf' => '/p', 'delete' => '/x'],
            'article' => self::IMPORTED + ['secret' => ['stored' => false], 'tags' => [], 'categories' => []],
            'import'  => ['banner' => true, 'shares' => true, 'from' => 'Notes.txt'],
            'classname' => KnowledgeRepo::class,
        ]);
        self::assertStringContainsString('Imported from <strong>Notes.txt</strong>', $page);
        self::assertStringContainsString('Looks right, share it', $page);
        self::assertStringContainsString('value="import_checked"', $page);
    }

    /** The foot line belongs to a checked article; before that the banner speaks, to its managers only. */
    public function testTheImportedFromFootLineIsOnlyOnACheckedArticle(): void
    {
        $render = static fn(array $import): string => \estuaries\Templater::fill_template(
            Paths::module('KnowledgeRepo') . '/assets/templates/content-article.twig',
            null,
            [
                'links'     => ['index' => '/k', 'article' => '/k/article', 'write' => '/k/write', 'docx' => '/d', 'pdf' => '/p', 'delete' => '/x'],
                'article'   => self::IMPORTED + ['secret' => ['stored' => false], 'tags' => [], 'categories' => []],
                'import'    => $import,
                'classname' => KnowledgeRepo::class,
            ]
        );

        //unchecked, seen by someone who may not manage it: no banner, and no foot line either
        self::assertStringNotContainsString(
            'krepo-imported-from',
            $render(['banner' => false, 'shares' => false, 'from' => 'Notes.txt', 'checked' => false])
        );
        self::assertStringContainsString(
            '<p class="krepo-imported-from">Imported from Notes.txt</p>',
            $render(['banner' => false, 'shares' => false, 'from' => 'Notes.txt', 'checked' => true])
        );

        $source = \Tests\Support\SourceOf::method(KnowledgeRepo::class, 'rout_article');
        self::assertMatchesRegularExpression('~\'checked\'\s*=>\s*empty\(\$article\[\'import_unchecked\'\]\)~', $source);
    }

    public function testTheImportButtonCarriesTheRules(): void
    {
        $html = \estuaries\Templater::fill_template(Paths::module('KnowledgeRepo') . '/assets/templates/page.twig', null, [
            'links'  => ['index' => '/k', 'write' => '/k/write', 'categories' => '/k/c'],
            'search' => ['box' => false, 'panel' => false],
            'import' => ['max_bytes' => 1024, 'max_files' => 25, 'formats' => ['txt'], 'refusals' => ['doc' => 'Old']],
            'classname' => KnowledgeRepo::class,
            'content' => '',
        ]);

        self::assertStringContainsString('<button type="button" class="btn btn-secondary krepo-import-btn"', $html);
        self::assertMatchesRegularExpression('~<input type="file" class="krepo-import-input" multiple hidden~', $html);
        self::assertStringNotContainsString('<label class="btn btn-secondary krepo-import-btn"', $html, 'a label is not keyboard reachable');
        self::assertStringContainsString('data-max-bytes="1024"', $html);
        self::assertStringContainsString('accept=".txt"', $html);
        self::assertStringContainsString('data-refusals="{&quot;doc&quot;:&quot;Old&quot;}"', $html);
    }

    public function testTheToCheckListIsTheReadersOwnUncheckedImports(): void
    {
        $repo = $this->repo();
        $repo->module_path = Paths::module('KnowledgeRepo');
        //unscripted, the shelf's COUNT answers 0 and article_rows() never
        //issues the detail query at all — there would be nothing to assert on
        $this->db->answerByQuery(['COUNT(DISTINCT k.mdsg_krepo_id)' => ['c' => 1]]);
        (new ReflectionMethod(KnowledgeRepo::class, 'shelf'))->invoke($repo, [], 'imported');

        $list = '';
        foreach ($this->db->callsTo('select') as $c) {
            if (str_contains($c['query'], 'GROUP BY k.mdsg_krepo_id')) {
                $list = $c['query'];
            }
        }
        self::assertStringContainsString('k.import_unchecked = 1', $list);
        self::assertStringContainsString('k.user_id = :imp_me', $list);
    }

    /* ---- web pages: pictures on the web (3.14.0) ------------------------ */

    /** @param list<string> $asked */
    private function fetching(KnowledgeRepo $repo, array &$asked, int $bytes = 0): void
    {
        (new ReflectionProperty(KnowledgeRepo::class, 'import_fetch'))->setValue(
            $repo,
            function (string $url, int $max) use (&$asked, $bytes): ?string {
                $asked[] = [$url, $max];
                $img = imagecreatetruecolor(2, 2);
                ob_start();
                imagepng($img);
                $png = (string) ob_get_clean();

                //$bytes: the exact size the answer should be (0 = just the picture)
                return $bytes > 0 ? $png . str_repeat("\0", $bytes - strlen($png)) : $png;
            }
        );
    }

    public function testAWebPictureInAPageIsFetchedAndStored(): void
    {
        $repo  = $this->repo();
        $asked = [];
        $this->fetching($repo, $asked);

        $out = $this->import($repo, '<p>Chart <img src="https://example.org/chart.png"></p>', 'report.html');

        self::assertTrue($out['ok']);
        self::assertSame('https://example.org/chart.png', $asked[0][0]);
        self::assertCount(1, $this->stored);
        self::assertStringContainsString('src="/assets/uploads/krepo/1.png"', $this->articleInsert()['params']['content']);
    }

    /** One page may not make the server fetch without end: a count and a byte budget. */
    public function testFetchingStopsAtTheBudget(): void
    {
        $repo  = $this->repo();
        $asked = [];
        $this->fetching($repo, $asked);

        $imgs = '';
        for ($i = 0; $i < 30; $i++) {
            $imgs .= '<img src="https://example.org/' . $i . '.png">';
        }
        $out = $this->import($repo, '<p>x' . $imgs . '</p>', 'many.html');

        self::assertCount(25, $asked, 'at most 25 fetches a file');
        self::assertStringContainsString('5 pictures skipped', $out['note']);
        foreach ($asked as [, $max]) {
            self::assertLessThanOrEqual(5 * 1024 * 1024, $max);
        }
    }

    public function testTheBytesLeftAreWhatTheNextFetchMayRead(): void
    {
        $repo  = $this->repo();
        $asked = [];
        //every answer is exactly 8 MB: two use 16 of the 20 MB, the third may
        //read only the 4 MB left, and after it nothing is left to ask for
        $this->fetching($repo, $asked, 8 * 1024 * 1024);

        $imgs = '';
        for ($i = 0; $i < 6; $i++) {
            $imgs .= '<img src="https://example.org/' . $i . '.png">';
        }
        $this->import($repo, '<p>x' . $imgs . '</p>', 'big.html');

        self::assertCount(3, $asked);
        self::assertSame(4 * 1024 * 1024, $asked[2][1]);
    }

    /** A web page's body goes through SafeHtml::rich() like every import: the strip list is not the sanitizer. */
    public function testAHostilePageIsSanitizedBeforeItIsSaved(): void
    {
        $page = '<p onclick="steal()">Hi <a href="javascript:steal()">x</a>'
            . '<span style="background:url(javascript:steal())">y</span></p>'
            . '<form action="https://evil.example/"><input name="q"></form>'
            . '<math><mi xlink:href="javascript:steal()">z</mi></math>'
            . '<img src="x" onerror="steal()"><embed src="evil.swf"><base href="https://evil.example/">';

        $this->import($this->repo(), $page, 'hostile.html');
        $saved = $this->articleInsert()['params']['content'];

        foreach (['onclick', 'onerror', 'javascript:', '<form', '<input', '<embed', '<base', '<math', 'evil.example', 'steal'] as $bad) {
            self::assertStringNotContainsStringIgnoringCase($bad, $saved, $bad);
        }
        self::assertStringContainsString('Hi', $saved);
    }

    /** The stored picture is shown at the width it had in the document. */
    public function testAStoredPictureKeepsItsWidth(): void
    {
        $img = imagecreatetruecolor(2, 2);
        ob_start();
        imagepng($img);
        $png = base64_encode((string) ob_get_clean());

        $this->import($this->repo(), '<p>x<img style="width: 240px" src="data:image/png;base64,' . $png . '"></p>', 'sized.html');

        self::assertMatchesRegularExpression('~<img src="/assets/uploads/krepo/1\.png" alt="" style="width:\s*240px;?"\s*/?>~', $this->articleInsert()['params']['content']);
    }

    /** A picture placed twice at two widths: each placement is shown at its own. */
    public function testEachPlacementOfAPictureKeepsItsWidth(): void
    {
        $pdf = new \estuaries_modules\KnowledgeRepo\Tests\Support\RawPdf();
        $img = $pdf->image(2, 2, '/DeviceRGB', 8, str_repeat("\x10\x54\x60", 4));
        $pdf->page(
            "BT /F1 12 Tf 72 740 Td (One.) Tj ET\nq 300 0 0 100 72 600 cm /Im0 Do Q\nBT /F1 12 Tf 72 560 Td (Two.) Tj ET\nq 150 0 0 50 72 450 cm /Im0 Do Q\n",
            ['Im0' => $img]
        );
        $this->import($this->repo(), $pdf->build(), 'twice.pdf');

        $content = $this->articleInsert()['params']['content'];
        self::assertMatchesRegularExpression('~<img src="/assets/uploads/krepo/1\.png" alt="" style="width:\s*400px;?"\s*/?>.*<img src="/assets/uploads/krepo/1\.png" alt="" style="width:\s*200px;?"\s*/?>~s', $content);
    }

    private static function a_pdf(string $html): string
    {
        $dompdf = new \Dompdf\Dompdf();
        $dompdf->loadHtml($html);
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /** A PDF's own layout is often the point of it: the file is kept and linked above its text. */
    public function testAPdfIsKeptAndLinkedAboveItsText(): void
    {
        $pdf = self::a_pdf('<h1>Guide</h1><p>Step one.</p>');
        $out = $this->import($this->repo(), $pdf, 'IT guide.pdf');

        self::assertTrue($out['ok']);
        self::assertSame([[$pdf, 'pdf']], $this->stored, 'the original, byte for byte');
        $content = $this->articleInsert()['params']['content'];
        self::assertStringStartsWith('<p><a href="/assets/uploads/krepo/1.pdf">Original: IT guide.pdf</a></p>', $content);
        self::assertStringContainsString('<h2>Guide</h2><p>Step one.</p>', $content);
    }

    public function testTheOriginalKeepsItsNameInTheRecord(): void
    {
        $this->import($this->repo(), self::a_pdf('<p>Text.</p>'), 'IT guide.pdf');

        self::assertSame(['IT guide.pdf'], $this->names);
    }

    /** Imported files are stored under random names: an original nobody was sent cannot be found by guessing. */
    public function testImportsAreStoredUnderRandomNames(): void
    {
        $source = \Tests\Support\SourceOf::method(KnowledgeRepo::class, 'store_import_image');

        self::assertMatchesRegularExpression('~->store\(\$bytes, \$name, self::IMPORT_FOLDER, random: true\)~', $source);
    }

    public function testAScanSaysItsOriginalIsLinkedOnlyWhenItIs(): void
    {
        $scan = self::a_pdf('<img src="data:image/png;base64,' . base64_encode(self::tiny_png()) . '">');

        $this->import($this->repo(), $scan, 'scan.pdf');
        self::assertStringContainsString('it may be a scan. The original is linked above.', $this->articleInsert()['params']['content']);

        $repo = $this->repo();
        //pictures store, the original (a .pdf) does not
        (new ReflectionProperty(KnowledgeRepo::class, 'import_image_store'))->setValue(
            $repo,
            static fn(string $bytes, string $ext): ?string => $ext === 'pdf' ? null : '/assets/uploads/krepo/x.' . $ext
        );
        $this->import($repo, $scan, 'scan.pdf');
        $content = $this->articleInsert()['params']['content'];
        self::assertStringContainsString('it may be a scan.', $content);
        self::assertStringNotContainsString('linked above', $content);
    }

    private static function tiny_png(): string
    {
        $img = imagecreatetruecolor(20, 20);
        imagefill($img, 0, 0, imagecolorallocate($img, 16, 84, 96));
        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    /** An import that dies of memory or time still answers, in JSON, from shutdown. */
    public function testAFatalImportStillAnswers(): void
    {
        $answer = KnowledgeRepo::import_fatal_answer(['type' => E_ERROR, 'message' => 'Allowed memory size of 536870912 bytes exhausted']);
        self::assertSame(['ok' => false, 'error' => Importer::TOO_COMPLEX_TO_IMPORT], json_decode((string) $answer, true));

        self::assertNotNull(KnowledgeRepo::import_fatal_answer(['type' => E_ERROR, 'message' => 'Maximum execution time of 30 seconds exceeded']));
        self::assertNull(KnowledgeRepo::import_fatal_answer(null), 'no error, nothing to say');
        self::assertNull(KnowledgeRepo::import_fatal_answer(['type' => E_WARNING, 'message' => 'Allowed memory size']));
        self::assertNull(KnowledgeRepo::import_fatal_answer(['type' => E_ERROR, 'message' => 'Call to undefined function']), 'a bug is not dressed up as a big file');

        $source = \Tests\Support\SourceOf::method(KnowledgeRepo::class, 'ajax_import_file');
        self::assertStringContainsString('register_shutdown_function', $source);
        self::assertMatchesRegularExpression('~finally\s*\{\s*\$importing = false;~', $source);
    }

    /**
     * The backstop answers on every SAPI, debug host or not: errors are not
     * shown while the import runs (and are again after), the room set aside
     * is freed before anything else, every buffer is dropped, and the status
     * line itself is put back to 200 (the CLI server keeps a fatal's 500 line
     * past http_response_code()). Proved by hand under php-cgi and the CLI
     * server; held here.
     */
    public function testTheFatalAnswerIsBuiltToBeHeard(): void
    {
        $source = \Tests\Support\SourceOf::method(KnowledgeRepo::class, 'ajax_import_file');

        self::assertMatchesRegularExpression('~@ini_set\(\'display_errors\', \'0\'\);.*register_shutdown_function~s', $source, 'not shown while it runs');
        self::assertMatchesRegularExpression('~finally\s*\{[^}]*ini_set\(\'display_errors\', \$shown~s', $source, 'shown again after');
        self::assertMatchesRegularExpression('~\$reserve\s*=\s*str_repeat\(~', $source, 'room set aside');
        self::assertMatchesRegularExpression('~register_shutdown_function\(static function \(\) use \([^)]*\): void \{\s*\$reserve = null;~', $source, 'freed first');
        self::assertMatchesRegularExpression('~while \(ob_get_level\(\) > 0\)~', $source);
        self::assertMatchesRegularExpression("~header\([^;]*' 200 OK', true, 200\)~", $source, 'the status line itself');
    }

    public function testAnOriginalThatCannotBeKeptIsSaid(): void
    {
        $repo = $this->repo();
        (new ReflectionProperty(KnowledgeRepo::class, 'import_image_store'))->setValue($repo, static fn(): ?string => null);

        $out = $this->import($repo, self::a_pdf('<p>Text.</p>'), 'a.pdf');

        self::assertTrue($out['ok']);
        self::assertStringContainsString("the original file couldn't be kept", $out['note']);
        self::assertStringNotContainsString('Original:', $this->articleInsert()['params']['content']);
    }

    public function testALonePagesMissingPicturesAreExplained(): void
    {
        $out = $this->import($this->repo(), '<p>Text <img src="images/a.png"></p>', 'page.html');

        self::assertSame("1 picture wasn't in the file: import the .zip instead", $out['note']);
    }
}
