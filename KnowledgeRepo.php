<?php

declare(strict_types=0);
/**
 * Created by:
 * User: kbruce
 * Date: 8/24/20
 * Time: 4:36 PM
 *
 * Rewritten 2026-08 — see the note on visibility below, which is the only part
 * of this module with any real subtlety in it.
 */

namespace estuaries_modules\KnowledgeRepo;

use estuaries\Authentication;
use estuaries\Core;
use estuaries\CoreNotifications;
use estuaries\CoreUploads;
use estuaries\Export;
use estuaries\Flood;
use estuaries\Forms;
use estuaries\Guest;
use estuaries\ListView;
use estuaries\Mailer;
use estuaries\Modules;
use estuaries\Points;
use estuaries\SafeHtml;
use estuaries\Search;
use estuaries\Secrets;
use estuaries\Settings;
use estuaries\Tags;
use estuaries\ModulesInterface;
use estuaries\Templater;
use estuaries\User;
use estuaries\Utilities;

/**
 * The Knowledge Repo: short written-up answers to things people ask more than
 * once — how to get a license, why an app says you have no access, where the
 * photo archive lives.
 *
 * VISIBILITY, which everything else here follows from:
 *
 *   public  (is_private = 0) — readable by anyone with an account
 *   private (is_private = 1) — readable by its author, and by whoever the
 *                              author has SHARED it with (3.5.0)
 *
 * A private article is shared two ways, each by user or by role:
 *
 *   directly           — a row in mdsg_krepo_shares naming the article
 *   through a category — filed under a PRIVATE category, which acts as a
 *                        shared folder: its owner and everyone it is shared
 *                        with read every private article in it
 *
 * Private still means private to everybody else. An admin does not see a
 * private article unless it has been shared with them, and cannot tell that
 * one exists: every query in this class goes through visibility_sql(), so a
 * private article is absent rather than hidden. That is a deliberate choice —
 * a half-visible "you may not read this" row invites exactly the guessing the
 * flag exists to prevent.
 *
 * Changing an article, separately — can_edit() and can_manage():
 *
 *   the author          — everything: content, privacy, filing, sharing, deletion
 *   an admin            — the same, on a PUBLIC article only
 *   a share with edit   — title, body and secret field of a private article;
 *                         never its privacy, filing, sharing or deletion
 *
 * Categories: shelf ones are managed by [Knowledge Repo] Admin; a private one
 * belongs to whoever made it, and any signed-in user may make one.
 */
class KnowledgeRepo extends Modules implements ModulesInterface
{

    /*
     * The methods a request may name (KnowledgeRepo 3.11.2); PostRouter
     * refuses anything else before the constructor runs. Read from what the
     * pages post — the templates' hidden usemethod fields and data-usemethod,
     * the search and widget search boxes, the revisions pager, the bookmark
     * toggle, and the dashboard widget — and pinned by
     * tests/Unit/KnowledgeRepo/RequestSurfaceTest.php.
     *
     * The handlers already checked ownership (can_manage(), the category rule,
     * visibility_sql() on every read). What none of them checked was whether
     * anybody was signed in, and the constructor's
     * authenticator_roles_redirect() only sets a 401 header on an ajax post and
     * lets the method run — so for a visitor with no session the reader was
     * user 0, and visibility_sql() shows user 0 every article that is not
     * private: an anonymous search listed all thirteen. Anyone could also send
     * any member of staff a "shared with you" notification carrying text of
     * their choosing, and write bookmarks for user 0. Every handler listed here
     * now requires a signed-in user first.
     */
    public const REQUEST_METHODS = [
        'widget',
        'ajax_guide',
        'ajax_search',
        'ajax_search_panel',
        'ajax_widget_search',
        'ajax_revisions',
        'ajax_toggle_bookmark',
        'share_article',
        // Email link (3.15.0): the dialog that posts to share_article
        'ajax_email_link_dialog',
        // the Share dialog (3.15.0)
        'ajax_share_dialog',
        'submit_share',
        'save_article',
        'delete_article',
        'undelete_article',
        'restore_revision',
        'save_category',
        'delete_category',
        // folders (3.12.0)
        'ajax_set_view',
        'ajax_move_folder',
        'ajax_file_article',
        'ajax_folder_rows',
        'ajax_new_folder',
        // importing files (3.14.0)
        'ajax_import_file',
        'import_checked',
        'import_checked_many',
        // the outside door (3.16.0): the landing page posts the invitation's
        // token here. The one handler a visitor with no account may call; it
        // opens with its flood check instead of the sign-in gate.
        'guest_signin',
        // open links (3.17.0): the link landing posts the token here, and a
        // password-protected link's form posts its password. Like
        // guest_signin, each opens with its flood check, not the sign-in gate.
        'link_open',
        'link_password',
        // the Shared outside overview (3.17.0, Task 3): [Knowledge Repo]
        // Admin or a site admin only, re-checked by each handler
        'ajax_sharedoutside_table',
        'submit_revoke_external',
        // "Your organization's name" (3.18.3), the same screen
        'submit_org_name',
    ];

    /**
     * The public page (3.16.0, /shared) owns the addresses beneath it
     * (core_pages.owns_subpaths, SubpathClaims), so /shared/guest and
     * /shared/article/12 reach this module with no m~. view() answers them
     * itself on that page, through outside_door(), and nothing else.
     */
    public const OWNS_SUBPATHS = true;

    /** What a signed-out request gets from a staff route. */
    private const SIGNED_OUT_PAGE = '<p>Sign in to use the Knowledge Repo.</p>';

    /** The points action this module stamps (core 2.98.5); config.php declares it. */
    public const ACTION_PUBLISHED = 'knowledgerepo.article_published';

    /** Signed in, with a user behind the session: never the anonymous reader, user 0. */
    /** The reader every visibility decision is made against, and signed in. */
    private function signed_in(): bool
    {
        return $this->me > 0 && Authentication::is_allowed($this->my_roles, [3]);
    }

    /** No for a form post: a message, and false, as the handlers' own refusals do. */
    private function refuse_signed_out(): bool
    {
        $this->core->set_message_error('Sign in to use the Knowledge Repo.');

        return false;
    }
    use Forms;

    /**
     * The module-owned category that private articles are filed under.
     *
     * One shared row serves everyone: the counts and the filter behind it are
     * limited to what the viewer may see, so each person finds their own
     * private articles in it and nobody else's.
     */
    private const PERSONAL_CATEGORY = 'My Personal Articles';

    /**
     * The reader's bookmarks, shown in the sidebar as though it were a category.
     *
     * It is NOT a row in mdsg_krepo_cats, and could not be. The personal
     * category works as one shared row because a private article is already
     * visible only to its author, so the visibility filter does the per-user
     * work for free. A bookmark sits on a PUBLIC article, so filing it through
     * mdsg_krepo_cats_lu would show everybody everybody else's bookmarks. It
     * has its own table and this sentinel stands in for it in ?cat=.
     */
    private const BOOKMARKS_CAT = 'bookmarks';

    /**
     * Other people's private articles this reader has been given, directly or
     * through a private category (3.5.0). Like BOOKMARKS_CAT a sentinel, not a
     * row: it is a different set for every reader.
     */
    private const SHARED_CAT = 'shared';

    /**
     * Words never worth a text fragment on a result link — see text_fragment().
     *
     * Deliberately short. This is not a fulltext stopword list and does not need
     * to agree with MySQL's: it only decides what gets HIGHLIGHTED, so the cost
     * of missing a word is that the browser scrolls somewhere slightly less
     * useful, and the cost of an over-long list is a query that highlights
     * nothing.
     */
    private const HIGHLIGHT_SKIP = [
        'a', 'an', 'and', 'are', 'as', 'at', 'be', 'but', 'by', 'do', 'for',
        'from', 'how', 'i', 'if', 'in', 'is', 'it', 'my', 'of', 'on', 'or',
        'the', 'to', 'was', 'what', 'when', 'where', 'which', 'who', 'why',
        'with', 'you',
    ];

    /**
     * What the head's search box does on a given route — see page().
     *
     * The box lives in page.twig, which wraps EVERY route, so the results
     * container has to be accounted for on every route too. It was not: only
     * the shelf rendered one, so on an article the box posted, the reply came
     * back, and jQuery('#krepo_results') matched nothing and threw it away
     * without a sound. Hence three named states rather than an assumption.
     */

    /** The route renders its own #krepo_results (the shelf). */
    private const SEARCH_SHELF = 'shelf';

    /** page.twig renders the container, above whatever the route rendered. */
    private const SEARCH_PANEL = 'panel';

    /** No box at all: a form or a confirmation is no place to start a search. */
    private const SEARCH_OFF = 'off';

    /** Articles per page in the shelf's list. */
    private const SHELF_PER_PAGE = 25;

    /** How many the shelf's "recently added or edited" view lists. */
    private const SHELF_RECENT = 10;

    /** How many the dashboard widget's initial view lists. */
    private const WIDGET_RECENT = 5;

    /** How many matching folders the widget's search lists before linking to the rest. */
    private const WIDGET_FOLDER_HITS = 3;

    /**
     * When an article was last written or revised. date_added is NULL on
     * articles written before 2.0 and date_modified on any never revised, and
     * GREATEST() is NULL if either argument is — hence the COALESCE to
     * whichever exists. A NULL sorts last under DESC.
     */
    private const TOUCHED_SQL = 'COALESCE(GREATEST(k.date_added, k.date_modified), k.date_modified, k.date_added)';

    /** True when a revision, not the writing, is the later of the two dates. */
    private const IS_EDITED_SQL = '(k.date_modified IS NOT NULL AND (k.date_added IS NULL OR k.date_modified > k.date_added))';

    /**
     * The shelf's sortable columns. ORDER BY cannot be bound, so a request
     * names a KEY and the column comes from here; ListView sends an unknown
     * key back to the default before it reaches this.
     */
    private const SHELF_SORTS = [
        'title'   => 'k.title',
        'author'  => "TRIM(CONCAT_WS(' ', u.user_first, u.user_last))",
        'updated' => self::TOUCHED_SQL,
    ];

    /**
     * The Shared outside overview's sortable columns (3.17.0, Task 3). Same
     * whitelist rule as SHELF_SORTS: a request names a key, never a column.
     */
    private const SHARED_OUTSIDE_SORTS = [
        'what'    => 'COALESCE(a.title, c.title)',
        'kind'    => 'e.kind',
        'creator' => "TRIM(CONCAT_WS(' ', u.user_first, u.user_last))",
        'expires' => 'e.expires_at',
        'opened'  => 'e.last_used_at',
    ];

    /** Rows per page on the Shared outside overview. */
    private const SHARED_OUTSIDE_PER_PAGE = 25;

    /** True for a [Knowledge Repo] Admin or a site admin. */
    public bool $is_admin = false;

    /** The signed-in user, or 0. Every visibility decision is made against it. */
    private int $me = 0;

    /**
     * The signed-in user's role ids, for role shares. Set with $is_admin in
     * set_roles(), from the same array.
     *
     * @var int[]
     */
    private array $my_roles = [];

    private User $userObj;

    /**
     * Core's shared tags (estuaries\Tags, core 2.62.0), on this table — which
     * config.php declares taggable. Built on first use; see tags().
     */
    public const TAG_TABLE = 'mdsg_krepo';

    private ?Tags $tags = null;

    protected string $base_url;

    public function __construct(
        Core $core,
        $get = [],
        $post = [],
        &$session = [],
        $module_name = __CLASS__,
        $attachment_id = null,
        $alternate_url_up_to_module = null,
        $module_page_vars = null
    ) {

        parent::__construct($core, $get, $post, $session, $module_name, $attachment_id, $alternate_url_up_to_module, $module_page_vars);

        //resolve the links against the page this module is mounted on, then
        //rebuild them off the corrected base. module_links() on its own leaves
        //the links doubled — see the note in Tasks::__construct().
        $this->module_links(__CLASS__);
        $this->loader();

        //reading is for people with an account, so this is the floor
        Authentication::authenticator_roles_redirect([3]);

        $this->base_url = $this->url_up_to_module;
        $this->url_array = $this->core->module_url_array;

        $this->me = (int) ($this->core->session['user']['user_id'] ?? 0);
        $this->userObj = new User($core, $get, $post, $this->core->session);

        $this->set_roles($this->core->session['user_roles'] ?? []);
    }

    /**
     * @param array $user_roles
     */
    public function set_roles(array $user_roles): void
    {

        $rolestocheck = $this->module_config['roles'] ?? [];

        $this->my_roles = array_values(array_unique(array_filter(array_map('intval', $user_roles))));

        $this->is_admin = Authentication::is_allowed(
            $user_roles,
            array_filter([1, 2, $rolestocheck['[Knowledge Repo] Admin'] ?? null])
        );
    }

    /* =========================================================================
     * VISIBILITY
     * ====================================================================== */

    /**
     * The WHERE fragment limiting a query to what this user may see, with its
     * bound parameters.
     *
     * Everything that reads articles uses this. Adding a query that does not is
     * how a private article leaks.
     *
     * A private article is visible to its author, to anyone it is shared with
     * directly, and to the owner and audience of any private category it is
     * filed under. See the class comment.
     *
     * @return array [sql fragment, params]
     */
    private function visibility_sql(string $alias = 'k'): array
    {

        //Before 3.5.0 has run there is no shares table, and naming one is an
        //error on every page the widget sits on, not an empty result. Private
        //means author-only until the migration lands, which is what it meant.
        if (!$this->has_sharing()) {
            return [
                "{$alias}.deleted = 0 AND ({$alias}.is_private = 0 OR {$alias}.user_id = :me)",
                ['me' => $this->me],
            ];
        }

        [$by_article, $pa] = $this->grantee_sql('vsa', 'vis_a');
        [$in_shared, $pc]  = $this->ids_in_sql('vcat.mdsg_krepo_cats_id', $this->shared_folder_ids(), 'vis_c');

        return [
            "{$alias}.deleted = 0 AND (
                {$alias}.is_private = 0
                OR {$alias}.user_id = :me
                OR EXISTS (SELECT 1 FROM mdsg_krepo_shares vsa
                            WHERE vsa.target_type = 'article'
                              AND vsa.target_id = {$alias}.mdsg_krepo_id
                              AND {$by_article})
                OR EXISTS (SELECT 1 FROM mdsg_krepo_cats_lu vlu
                             JOIN mdsg_krepo_cats vcat ON vcat.mdsg_krepo_cats_id = vlu.mdsg_krepo_cats_id
                            WHERE vlu.mdsg_krepo_id = {$alias}.mdsg_krepo_id
                              AND vcat.deleted = 0 AND vcat.is_private = 1
                              AND (vcat.user_id = :vis_folder_owner OR {$in_shared}))
            )",
            ['me' => $this->me, 'vis_folder_owner' => $this->me] + $pa + $pc,
        ];
    }

    /**
     * "This share row names me": me as a user, or any role I hold.
     *
     * Every placeholder is prefixed so two of these can sit in one statement.
     * With no roles the role half is left out rather than written as IN (),
     * which is a syntax error.
     *
     * @return array{0: string, 1: array} [sql fragment, params]
     */
    private function grantee_sql(string $alias, string $prefix): array
    {

        $params = [$prefix . '_me' => $this->me];
        $sql    = "(({$alias}.grantee_type = 'user' AND {$alias}.grantee_id = :{$prefix}_me)";

        if ($this->my_roles) {
            $holders = [];

            foreach ($this->my_roles as $i => $role) {
                $holders[] = ":{$prefix}_r{$i}";
                $params["{$prefix}_r{$i}"] = $role;
            }

            $sql .= " OR ({$alias}.grantee_type = 'role' AND {$alias}.grantee_id IN (" . implode(', ', $holders) . '))';
        }

        return [$sql . ')', $params];
    }

    /**
     * The categories this user may see: every shelf category, and the private
     * ones they own or that are shared with them.
     *
     * @return array{0: string, 1: array} [sql fragment, params]
     */
    private function category_visible_sql(string $alias = 'c', string $prefix = 'cv'): array
    {

        if (!$this->has_sharing()) {
            return ['1 = 1', []];
        }

        [$in_shared, $params] = $this->ids_in_sql("{$alias}.mdsg_krepo_cats_id", $this->shared_folder_ids(), $prefix);

        return [
            "({$alias}.is_private = 0
              OR {$alias}.user_id = :{$prefix}_owner
              OR {$in_shared})",
            [$prefix . '_owner' => $this->me] + $params,
        ];
    }

    /**
     * The categories this user may file an article under: every shelf category
     * but the system ones, and the private ones they own or hold EDIT on.
     *
     * Read-only on a private category is not enough. Filing a private article
     * there shares it with everyone the category is shared with, and that is
     * the category owner's audience to extend, not a reader's.
     *
     * @return array{0: string, 1: array} [sql fragment, params]
     */
    private function category_fileable_sql(string $alias = 'c', string $prefix = 'cf'): array
    {

        if (!$this->has_sharing()) {
            return ["COALESCE({$alias}.is_system, 0) = 0", []];
        }

        [$in_shared, $params] = $this->ids_in_sql("{$alias}.mdsg_krepo_cats_id", $this->shared_folder_ids(true), $prefix);

        return [
            "COALESCE({$alias}.is_system, 0) = 0 AND (
                {$alias}.is_private = 0
                OR {$alias}.user_id = :{$prefix}_owner
                OR {$in_shared})",
            [$prefix . '_owner' => $this->me] + $params,
        ];
    }

    /**
     * May this user decide about this article: privacy, filing, sharing,
     * authorship, deletion?
     *
     * Their own, always. Someone else's only if it is public and they are an
     * admin. A share never grants this, edit or not: the author said who may
     * read it, and nobody they said it to can widen that.
     */
    private function can_manage(array $article): bool
    {

        if (empty($article['mdsg_krepo_id'])) {
            return false;
        }

        if ((int) $article['user_id'] === $this->me) {
            return true;
        }

        return $this->is_admin && (int) $article['is_private'] === 0;
    }

    /**
     * May this user change this article's words?
     *
     * Everyone who can manage it, plus — on a PRIVATE article — anyone holding
     * an edit share on it, or on a private category it is filed under, or who
     * owns such a category. A share on a public article means nothing (it is
     * deleted when the article goes public), so it grants nothing here either.
     */
    private function can_edit(array $article): bool
    {

        if ($this->can_manage($article)) {
            return true;
        }

        if (empty($article['mdsg_krepo_id'])
            || (int) $article['is_private'] !== 1
            || !$this->has_sharing()
        ) {
            return false;
        }

        [$by_article, $pa] = $this->grantee_sql('esa', 'ed_a');
        [$in_shared, $pc]  = $this->ids_in_sql('ecat.mdsg_krepo_cats_id', $this->shared_folder_ids(true), 'ed_c');

        $row = $this->db->select(
            "SELECT
                EXISTS (SELECT 1 FROM mdsg_krepo_shares esa
                         WHERE esa.target_type = 'article' AND esa.target_id = :ed_id
                           AND esa.can_edit = 1 AND {$by_article})
             OR EXISTS (SELECT 1 FROM mdsg_krepo_cats_lu elu
                          JOIN mdsg_krepo_cats ecat ON ecat.mdsg_krepo_cats_id = elu.mdsg_krepo_cats_id
                         WHERE elu.mdsg_krepo_id = :ed_id2
                           AND ecat.deleted = 0 AND ecat.is_private = 1
                           AND (ecat.user_id = :ed_owner OR {$in_shared}))
             AS granted",
            ['ed_id' => (int) $article['mdsg_krepo_id'], 'ed_id2' => (int) $article['mdsg_krepo_id'], 'ed_owner' => $this->me]
            + $pa + $pc,
            1
        );

        return !empty($row['granted']);
    }

    /** @var array<string, list<int>> shared_folder_ids(), per request: 'read' and 'edit' */
    private array $shared_folders = [];

    /**
     * The private folders shared with this reader, each with everything inside
     * it (3.12.0): sharing a folder shares its whole branch, so a folder made
     * inside a shared one later is covered with no share of its own. $edit
     * keeps only edit shares. Worked out once per request, from the share rows
     * and the private folders' tree, and checked as a plain IN (...) wherever a
     * folder share counts (visibility, filing, editing).
     *
     * @return list<int>
     */
    private function shared_folder_ids(bool $edit = false): array
    {
        $key = $edit ? 'edit' : 'read';
        if (isset($this->shared_folders[$key])) {
            return $this->shared_folders[$key];
        }
        if (!$this->has_sharing() || $this->me <= 0) {
            return $this->shared_folders[$key] = [];
        }

        [$who, $params] = $this->grantee_sql('sf', 'sf');
        $direct = array_map('intval', array_column($this->db->select(
            "SELECT DISTINCT sf.target_id FROM mdsg_krepo_shares sf
              WHERE sf.target_type = 'category' AND {$who}" . ($edit ? ' AND sf.can_edit = 1' : ''),
            $params
        ) ?: [], 'target_id'));

        return $this->shared_folders[$key] = $direct === [] ? [] : $this->private_folder_tree()->branches($direct);
    }

    private ?FolderTree $private_tree = null;

    /** Every live private folder, for working out shared branches. Internal: never listed to anyone. */
    private function private_folder_tree(): FolderTree
    {
        return $this->private_tree ??= new FolderTree($this->db->select(
            'SELECT mdsg_krepo_cats_id, ' . ($this->has_folders() ? 'parent_id' : 'NULL AS parent_id') . ",
                    title, is_private, user_id, sort_order, is_system
               FROM mdsg_krepo_cats WHERE deleted = 0 AND is_private = 1"
        ) ?: []);
    }

    /**
     * "column IN (:p0, :p1, ...)" for a list of ids, or a clause that is never
     * true for none (IN () is a syntax error). Named placeholders, as DB binds.
     *
     * @return array{0: string, 1: array}
     */
    private function ids_in_sql(string $column, array $ids, string $prefix): array
    {
        if ($ids === []) {
            return ['0 = 1', []];
        }

        $holders = [];
        $params  = [];
        foreach (array_values($ids) as $i => $id) {
            $holders[]              = ":{$prefix}_f{$i}";
            $params["{$prefix}_f{$i}"] = (int) $id;
        }

        return ["{$column} IN (" . implode(', ', $holders) . ')', $params];
    }

    /** Is the 3.12.0 schema here: folders nest (mdsg_krepo_cats.parent_id)? */
    private function has_folders(): bool
    {
        return $this->has_column('parent_id', 'mdsg_krepo_cats');
    }

    /**
     * Is the 3.5.0 schema here: the shares table and the category columns?
     *
     * Asked rather than assumed for the reason has_search_text() is: code and
     * schema reach a server separately, and a missing table in a query is an
     * error on the dashboard, not an empty result.
     */
    private function has_sharing(): bool
    {
        return $this->has_column('is_private', 'mdsg_krepo_cats')
            && $this->has_column('target_type', 'mdsg_krepo_shares');
    }

    /* =========================================================================
     * ROUTES
     * ====================================================================== */

    public function process($get = [], $post = []): bool|string
    {

        return $this->view(null, $get, $post);
    }

    /**
     * The shelf: search, categories, and the list of articles.
     */
    public function rout_index($get = [], $post = []): string
    {
        //reading needs an account; the page's roles were the only gate (3.16.0)
        if (!$this->signed_in()) {
            return self::SIGNED_OUT_PAGE;
        }

        $cat = (string) ($this->get['cat'] ?? '');
        $tag = $this->tag_filter($this->get);

        $categories = $this->category_list($cat);

        $temp = [
            'links'      => $this->links,
            'is_admin'   => $this->is_admin,
            //the specials (bookmarks, shared, removed), then the folder tree
            'categories' => array_values(array_filter($categories, static fn(array $c): bool => !ctype_digit((string) $c['mdsg_krepo_cats_id']))),
            'folders'    => $this->sidebar_folders((int) $cat),
            //"New folder" at the top level: a private one for anyone, shelf for an admin
            'can_add_private' => $this->has_folders() && $this->has_sharing(),
            'can_add_shelf'   => $this->has_folders() && $this->is_admin,
            'cat_id'     => $cat,
            'tag_list'   => $this->tag_list($tag['slug'] ?? ''),
            'classname'  => __CLASS__,
            'articles'   => $this->shelf($this->get, $cat),
        ];

        return $this->page(
            Templater::fill_template($this->module_path . '/assets/templates/content-index.twig', null, $temp),
            self::SEARCH_SHELF
        );
    }

    /**
     * One article as a Word document: /docx/{id}. See article_export().
     */
    public function rout_docx($get = [], $post = []): string
    {
        //reading needs an account; the page's roles were the only gate (3.16.0)
        if (!$this->signed_in()) {
            return self::SIGNED_OUT_PAGE;
        }

        return $this->send_export('docx');
    }

    /**
     * A PDF import's kept original, shown inline: /original/{id} (3.14.0).
     *
     * The article's own reader check (get_article()), so a private import's
     * original is no more public than the article. Uploads are served with a
     * sandboxing security policy, in which Chrome will not run its PDF viewer,
     * so the review page's side-by-side original comes through here instead.
     */
    public function rout_original($get = [], $post = []): string
    {
        //on the public page it is an outside guest's download, and only that
        //(3.16.0): the staff reader below is never asked there
        if ($this->on_public_page()) {
            return $this->outside_original();
        }

        if (!$this->signed_in()) {
            return self::SIGNED_OUT_PAGE;
        }

        $id   = (int) ($this->url_array[1] ?? 0);
        $file = $this->original_file($this->get_article($id));

        if ($file === null) {
            $this->core->set_message_error('That original could not be found.');
            header('Location: ' . $this->links['index']);

            return '';
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . str_replace(['"', '\\', "\r", "\n"], '', $file['name']) . '"');
        header('Content-Length: ' . filesize($file['path']));
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'self'");
        header('Cache-Control: private, no-store');
        readfile($file['path']);
        exit;
    }

    /**
     * Where a readable article's kept original PDF is on disk, and its name:
     * only the file the import linked at the top, only inside uploads.
     *
     * @return array{path: string, name: string}|null
     */
    private function original_file(array $article): ?array
    {
        $url = $article ? $this->import_original($article) : null;
        if ($url === null) {
            return null;
        }

        $root    = realpath($this->core->app_root . '/assets/uploads');
        $path    = realpath($this->core->app_root . $url);
        if ($root === false || $path === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) || !is_file($path)) {
            return null;
        }

        return ['path' => $path, 'name' => basename((string) ($article['imported_from'] ?? 'original.pdf'))];
    }

    /**
     * One article as a PDF: /pdf/{id}. See article_export().
     */
    public function rout_pdf($get = [], $post = []): string
    {
        //reading needs an account; the page's roles were the only gate (3.16.0)
        if (!$this->signed_in()) {
            return self::SIGNED_OUT_PAGE;
        }

        return $this->send_export('pdf');
    }

    /**
     * The article in the URL, downloaded in $format.
     *
     * The same reader check as the article page — get_article() applies the
     * visibility rule — and the same answer when it fails, so a private
     * article does not announce itself through its download link either.
     */
    private function send_export(string $format): string
    {

        $id      = (int) ($this->url_array[1] ?? 0);
        $article = $this->get_article($id);

        if (!$article) {
            $this->core->set_message_error('That article could not be found.');
            header('Location: ' . $this->links['index']);

            return '';
        }

        Export::send(
            $this->article_export($article, $format),
            Export::filename((string) $article['title'], $format),
            $format === 'pdf' ? Export::PDF_MIME : Export::DOCX_MIME
        );
    }

    /**
     * The file's bytes for an article get_article() has already cleared, as
     * 'docx' or 'pdf' — the same title, details and body either way.
     *
     * The Secret Field is left out. On the page it is in front of someone the
     * article was shared with; in a file it is wherever that file is emailed
     * next, unencrypted. The document says one exists, so nobody takes its
     * absence for an article without one.
     */
    private function article_export(array $article, string $format): string
    {

        $id = (int) $article['mdsg_krepo_id'];

        $author = trim(($article['user_first'] ?? '') . ' ' . ($article['user_last'] ?? ''));
        $date   = fn($when) => !empty($when) ? date('j M Y', strtotime((string) $when)) : '';

        $meta = [
            'Author'     => $author,
            'Added'      => $date($article['date_added'] ?? null),
            'Revised'    => $date($article['date_modified'] ?? null),
            'Categories' => implode(', ', array_column($article['categories'] ?? [], 'title')),
            'Online at'  => $this->absolute_url('/article/' . $id),
        ];

        $options = [
            'base_url' => (string) ($this->core->full_base_web_url ?? ''),
            //Pictures go into the file: this site's own read from disk, under
            //any domain the article linked them by, and other sites' fetched
            //under Export::fetch_image()'s rules. Without these, anything but
            //a site path became "[image]".
            'local_hosts'  => Export::site_hosts($this->core),
            'fetch_remote' => true,
            'creator'  => $author,
            'footnote' => !empty($article['secret']['stored'])
                ? 'This article has a Secret Field, which is not included in downloads. Open it online to see it.'
                : '',
        ];

        $title   = (string) $article['title'];
        $content = (string) ($article['content'] ?? '');

        return $format === 'pdf'
            ? Export::to_pdf($title, $content, $meta, $options)
            : Export::to_docx($title, $content, $meta, $options);
    }

    /**
     * One article, if this user is allowed it.
     */
    public function rout_article($get = [], $post = []): string
    {
        //reading needs an account; the page's roles were the only gate (3.16.0)
        if (!$this->signed_in()) {
            return self::SIGNED_OUT_PAGE;
        }

        $id = (int) ($this->url_array[1] ?? 0);
        $article = $this->get_article($id);

        if (!$article) {
            //absent rather than forbidden: a private article does not announce
            //itself to someone who may not read it
            $this->core->set_message_error('That article could not be found.');
            header('Location: ' . $this->links['index']);

            return '';
        }

        $manager  = $this->can_manage($article);
        $can_edit = $this->can_edit($article);

        //History is for editors: ?revision=N shows that version in place of
        //the current one, and the panel lists them all. A reader who asks for
        //a revision gets the current article, not a refusal that says one exists.
        $history  = $can_edit && $this->has_revisions();
        $revision = [];
        $wanted   = $history ? (int) ($this->get['revision'] ?? 0) : 0;

        if ($wanted && $wanted !== $this->current_revision_no($id)) {
            $revision = $this->get_revision($id, $wanted);

            if ($revision) {
                //the words of then; everything else (privacy, filing, tags,
                //sharing) is not versioned and stays as it is now
                $article['title']   = $revision['title'];
                $article['content'] = $revision['content'];
                $stored = $revision['secret_field'] ?? null;
                $article['secret']  = self::open_secret($stored, $stored ? Secrets::keyring($this->core->config_root) : null);

                $revision['who'] = trim(($revision['user_first'] ?? '') . ' ' . ($revision['user_last'] ?? '')) ?: 'Unknown';
            } else {
                $this->core->set_message_error('That revision could not be found, so this is the current version.');
            }
        }

        //only the plain Copy link button (not a manager's Share) can carry it
        $open_link = !($manager && $this->has_sharing()) && !$revision ? $this->article_open_link($article) : null;

        $temp = [
            'links'     => $this->links,
            'article'   => $article,
            'can_edit'  => $can_edit,
            'history'   => $history,
            'revision'  => $revision,
            'current_revision' => $history ? $this->current_revision_no($id) : 0,
            'revisions_html'   => $history ? $this->revisions_html($id, [], (int) ($revision['revision_no'] ?? 0)) : '',
            //removing is the author's, even for somebody who may edit
            'can_remove' => $manager,
            //Who can read it, for the author. Not shown to the people it is
            //shared with: the audience is the author's to know.
            'shares'    => $manager && (int) $article['is_private'] === 1
                ? $this->get_shares('article', $id)
                : [],
            'folders'   => $manager
                ? array_values(array_filter($article['categories'], fn($c) => (int) $c['is_private'] === 1))
                : [],
            //outside guests who can read it now, directly or through its folder (3.16.0): counted, for its manager
            'guest_count' => $manager && (int) $article['is_private'] === 1 ? $this->outside_guest_count($id) : 0,
            'org_name' => $this->org_name(),
            'is_mine'   => (int) $article['user_id'] === $this->me,
            'classname' => __CLASS__,
            'bookmark'  => $this->bookmark_button($id),
            //the Share dialog (3.15.0): whoever manages it, as ajax_share_dialog() asks
            'can_share' => $manager && $this->has_sharing(),
            //a plain link to copy, for whoever can read this but not share it
            //(3.15.0): the manager's copy link lives inside the dialog instead
            //3.17.0: while it (or a private folder it is in) has a live open
            //link, the button copies THAT, labelled so staff know it works outside
            'article_url' => $open_link ?? $this->absolute_url('/article/' . $id),
            'copy_label'  => $open_link !== null ? 'Copy public link' : 'Copy link',
            //Email link (3.15.0): a reader who is not a manager, on a public
            //article only — emailing somebody who cannot read a private one
            //would leak its title; its owner shares it instead
            'can_email_link' => !$manager && (int) $article['is_private'] === 0,
            //an import not yet checked (3.14.0), for whoever may decide about it
            'import'    => [
                'banner'  => $manager && !$revision && !empty($article['import_unchecked']),
                'shares'  => $manager && !empty($article['import_unchecked']) && $this->import_shares_on_check($id),
                'from'    => (string) ($article['imported_from'] ?? ''),
                'checked' => empty($article['import_unchecked']),
                //others still to check: then "Looks right and return to import review" is offered
                'others'  => $manager && !$revision && !empty($article['import_unchecked']) ? $this->unchecked_imports($id) : 0,
                //a PDF import's kept original, shown beside it while it is checked
                'original' => $manager && !$revision && !empty($article['import_unchecked']) && $this->import_original($article) !== null,
            ],
        ];

        return $this->page(Templater::fill_template($this->module_path . '/assets/templates/content-article.twig', null, $temp));
    }

    /**
     * The add / edit form. /write for a new one, /write/{id} for an existing.
     */
    public function rout_write($get = [], $post = []): string
    {
        //reading needs an account; the page's roles were the only gate (3.16.0)
        if (!$this->signed_in()) {
            return self::SIGNED_OUT_PAGE;
        }

        $id = (int) ($this->url_array[1] ?? 0);
        $article = [];

        if ($id) {
            $article = $this->get_article($id);

            if (!$article || !$this->can_edit($article)) {
                $this->core->set_message_error('That article is not yours to edit.');
                header('Location: ' . $this->links['index']);

                return '';
            }
        }

        return $this->page($this->article_form($article), self::SEARCH_OFF);
    }

    /**
     * "Are you sure?" before removing an article.
     *
     * Deletion used to happen on the click, with nothing asked and nothing said
     * afterwards — core's html_element_post has no confirm of its own, so the
     * data-confirm the button carried was quietly ignored. This is the same
     * shape SimpleCRUD uses for its own delete warning: a page that states what
     * is about to happen and makes you say so again.
     */
    public function rout_delete($get = [], $post = []): string
    {
        //reading needs an account; the page's roles were the only gate (3.16.0)
        if (!$this->signed_in()) {
            return self::SIGNED_OUT_PAGE;
        }

        $id = (int) ($this->url_array[1] ?? 0);
        $article = $this->get_article($id);

        if (!$article || !$this->can_manage($article)) {
            $this->core->set_message_error('That article is not yours to remove.');
            header('Location: ' . $this->links['index']);

            return '';
        }

        $temp = [
            'links'     => $this->links,
            'classname' => __CLASS__,
            'article'   => $article,
        ];

        return $this->page(
            Templater::fill_template($this->module_path . '/assets/templates/content-delete-article.twig', null, $temp),
            self::SEARCH_OFF
        );
    }

    /**
     * "Are you sure?" before removing a category.
     */
    public function rout_deletecategory($get = [], $post = []): string
    {
        //reading needs an account; the page's roles were the only gate (3.16.0)
        if (!$this->signed_in()) {
            return self::SIGNED_OUT_PAGE;
        }

        $cat = $this->get_category((int) ($this->url_array[1] ?? 0));

        if (!$cat || !$this->can_manage_category($cat)) {
            $this->core->set_message_error('That folder cannot be removed.');
            header('Location: ' . $this->links['categories']);

            return '';
        }

        //what moves up a level when it goes (3.12.0)
        $subfolders = $this->has_folders() ? (int) ($this->db->select(
            'SELECT COUNT(*) AS c FROM mdsg_krepo_cats WHERE parent_id = :id AND deleted = 0',
            ['id' => (int) $cat['mdsg_krepo_cats_id']],
            1
        )['c'] ?? 0) : 0;
        $parent = (int) ($cat['parent_id'] ?? 0) ? $this->get_category((int) $cat['parent_id']) : [];

        $temp = [
            'links'       => $this->links,
            'classname'   => __CLASS__,
            'cat'         => $cat,
            'subfolders'  => $subfolders,
            'parent'      => $parent,
        ];

        return $this->page(
            Templater::fill_template($this->module_path . '/assets/templates/content-delete-category.twig', null, $temp),
            self::SEARCH_OFF
        );
    }

    /**
     * Categories: the reader's private ones, the private ones shared with
     * them, and — for an admin — the shelf.
     *
     * Open to everyone since 3.5.0. The shelf section and its add form stay
     * admin-only, here and in save_category().
     */
    public function rout_categories($get = [], $post = []): string
    {
        //reading needs an account; the page's roles were the only gate (3.16.0)
        if (!$this->signed_in()) {
            return self::SIGNED_OUT_PAGE;
        }

        $sharing = $this->has_sharing();
        $mine    = [];
        $given   = [];

        if ($sharing) {

            //a count of every article filed, for the owner: it is their folder,
            //and they are in its audience, so every private article in it is
            //one they can read anyway
            //as a tree (3.12.0), each with its depth
            $mine_rows = $this->db->select(
                "SELECT c.mdsg_krepo_cats_id, c.title, c.sort_order, c.is_system, c.is_private, c.user_id,
                        " . ($this->has_folders() ? 'c.parent_id' : 'NULL AS parent_id') . ",
                        (SELECT COUNT(*) FROM mdsg_krepo_cats_lu lu
                           JOIN mdsg_krepo k ON k.mdsg_krepo_id = lu.mdsg_krepo_id AND k.deleted = 0
                          WHERE lu.mdsg_krepo_cats_id = c.mdsg_krepo_cats_id) AS article_count
                   FROM mdsg_krepo_cats c
                  WHERE c.deleted = 0 AND c.is_private = 1 AND c.user_id = :me",
                ['me' => $this->me]
            ) ?: [];

            foreach ((new FolderTree($mine_rows))->flat() as $cat) {
                $cat['shares'] = $this->get_shares('category', (int) $cat['mdsg_krepo_cats_id']);
                $mine[] = $cat;
            }

            [$who, $params] = $this->grantee_sql('gs', 'gv');

            $given = $this->db->select(
                "SELECT c.mdsg_krepo_cats_id, c.title,
                        TRIM(CONCAT_WS(' ', u.user_first, u.user_last)) AS owner,
                        MAX(gs.can_edit) AS can_edit
                   FROM mdsg_krepo_cats c
                   JOIN mdsg_krepo_shares gs ON gs.target_type = 'category' AND gs.target_id = c.mdsg_krepo_cats_id
                   LEFT JOIN users u ON u.user_id = c.user_id
                  WHERE c.deleted = 0 AND c.is_private = 1 AND c.user_id <> :gv_owner AND {$who}
                  GROUP BY c.mdsg_krepo_cats_id, c.title, owner
                  ORDER BY c.title",
                ['gv_owner' => $this->me] + $params
            ) ?: [];
        }

        $temp = [
            'links'      => $this->links,
            'classname'  => __CLASS__,
            'is_admin'   => $this->is_admin,
            'sharing'    => $sharing,
            'mine'       => $mine,
            'given'      => $given,
            //The shelf, for an admin. The count is every article filed under
            //the category, including private ones this admin cannot read — it
            //is a number, not a list, so it reveals nothing about them.
            'categories' => $this->is_admin
                ? (new FolderTree($this->db->select(
                    "SELECT c.*, " . ($this->has_folders() ? '' : 'NULL AS parent_id, ') . "(SELECT COUNT(*) FROM mdsg_krepo_cats_lu lu WHERE lu.mdsg_krepo_cats_id = c.mdsg_krepo_cats_id) AS article_count
                       FROM mdsg_krepo_cats c
                      WHERE c.deleted = 0" . ($sharing ? ' AND c.is_private = 0' : '')
                ) ?: []))->flat()
                : [],
            //where a new shelf folder may go (3.12.0)
            'shelf_places' => $this->is_admin && $this->has_folders()
                ? $this->folder_places(['mdsg_krepo_cats_id' => 0, 'is_private' => 0, 'user_id' => null])
                : [],
            'parent'       => (int) ($this->get['parent'] ?? 0),
            'org_name'     => $this->org_name(),
        ];

        return $this->page(Templater::fill_template($this->module_path . '/assets/templates/content-categories.twig', null, $temp));
    }

    /**
     * Make or change a private category: /editcategory for a new one,
     * /editcategory/{id} for one of your own.
     */
    public function rout_editcategory($get = [], $post = []): string
    {
        //reading needs an account; the page's roles were the only gate (3.16.0)
        if (!$this->signed_in()) {
            return self::SIGNED_OUT_PAGE;
        }

        if (!$this->has_sharing()) {
            $this->core->set_message_error('Private folders are not available until the Knowledge Repo has been updated.');
            header('Location: ' . $this->links['categories']);

            return '';
        }

        $id  = (int) ($this->url_array[1] ?? 0);
        //"New folder here" carries the folder it was asked from (3.12.0)
        $cat = ['mdsg_krepo_cats_id' => 0, 'title' => '', 'user_id' => $this->me, 'is_private' => 1,
                'parent_id' => (int) ($this->get['parent'] ?? 0)];

        if ($id) {
            $cat = $this->get_category($id);

            //the owner's alone; a shelf category is renamed nowhere and shared
            //with nobody, being everybody's already
            if (!$cat || (int) $cat['is_private'] !== 1 || !$this->can_manage_category($cat)) {
                $this->core->set_message_error('That folder is not yours to change.');
                header('Location: ' . $this->links['categories']);

                return '';
            }
        }

        $temp = [
            'links'     => $this->links,
            'classname' => __CLASS__,
            'heading'   => $id ? 'Edit private folder' : 'New private folder',
            'id'        => $this->hidden('mdsg_krepo_cats_id', (string) ($cat['mdsg_krepo_cats_id'] ?: ''), 'mdsg_krepo_cats_id'),
            'title'     => $this->text('Name', 'title', htmlspecialchars((string) $cat['title']), 'cat_title', 1),
            //where it lives (3.12.0): the top level or one of the owner's own private folders
            'places'    => $this->has_folders() ? $this->folder_places($cat) : [],
            'parent_id' => (int) ($cat['parent_id'] ?? 0),
        ];

        return $this->page(
            Templater::fill_template($this->module_path . '/assets/templates/form-category.twig', null, $temp),
            self::SEARCH_OFF
        );
    }

    /* =========================================================================
     * AJAX
     * ====================================================================== */

    /**
     * The user guide, for the modal behind the header's Guide button.
     *
     * The same guide_html() the welcome email sends, so the two cannot drift
     * apart. The admin section is included for whoever the module treats as an
     * admin — [Knowledge Repo] Admin or a site admin — since that is who it
     * describes. Reading needs only an account, which the constructor has
     * already required.
     */
    public function ajax_guide($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return $this->login_prompt();
        }

        return '<div class="krepo-guide">'
            . '<h2 style="margin-top:0;"><i class="fa fa-book"></i> Knowledge Repo guide</h2>'
            . $this->guide_html($this->is_admin ? ['[Knowledge Repo] Admin'] : [])
            . '</div>';
    }

    /**
     * The shelf's fragment, for the live search box and for every sort header
     * and pager button in it. The box (core .es_livesearch) posts what was
     * typed as 'value'; the buttons carry it back as 'q'. ListView reads both.
     */
    public function ajax_search($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return $this->login_prompt();
        }

        //a string, so searching inside My Bookmarks stays inside it
        return $this->shelf($post, (string) ($post['cat'] ?? ''));
    }

    /**
     * Live search for the dashboard widget.
     *
     * Separate from ajax_search() for one reason: an empty query. On the module's
     * own page an empty box means "show the shelf", and article_rows('') returning
     * everything is exactly right. In a dashboard column it is not — it would drop
     * the whole repo into a widget the moment someone cleared the field, or
     * backspaced through what they had typed. Here an empty query puts back the
     * widget's initial view — the few most recently written or revised articles
     * — so clearing the box returns the widget to where it started.
     */
    public function ajax_widget_search($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return $this->login_prompt();
        }

        $q = trim((string) ($post['value'] ?? ''));

        //terms, not just a non-blank string: a lone quote mid-typing has
        //nothing searchable in it, and search_sql() would filter on nothing and
        //drop the whole repo into a dashboard column
        if (!$this->has_search_terms($q)) {
            return $this->widget_initial();
        }

        return $this->widget_rows($q);
    }

    /**
     * Live search from a route with no shelf behind it — the article view and
     * the category screen, where page.twig provides the results container.
     *
     * Differs from ajax_search() in exactly one thing, and for the same reason
     * ajax_widget_search() does: the empty query. Clearing the box on the shelf
     * means "show everything again" and article_rows('') is right. Here there is
     * nothing to go back to, so everything would land between the header and the
     * article someone is in the middle of reading. Clearing clears.
     *
     * It returns a bare '' to do that, which works because html_element_post()
     * calls .empty() before it appends — an empty reply blanks the container
     * rather than leaving the last results sitting there.
     */
    public function ajax_search_panel($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return $this->login_prompt();
        }

        if (!$this->has_search_terms(ListView::query($post))) {
            return '';
        }

        //its own method on the sort headers and pager too, so paging through
        //results here keeps the empty-query rule above
        return $this->article_rows($post, (string) ($post['cat'] ?? ''), 'ajax_search_panel');
    }

    /* =========================================================================
     * READS
     * ====================================================================== */

    /**
     * One article by id, or [] when it does not exist or is not this user's to
     * see. The two cases are deliberately indistinguishable to the caller.
     */
    private function get_article(int $id): array
    {

        if (!$id) {
            return [];
        }

        [$visible, $params] = $this->visibility_sql();
        $params['id'] = $id;

        $article = $this->db->select(
            "SELECT k.*, u.user_first, u.user_last
               FROM mdsg_krepo k
               LEFT JOIN users u ON u.user_id = k.user_id
              WHERE k.mdsg_krepo_id = :id AND {$visible}",
            $params,
            1
        );

        if (!isset($article['mdsg_krepo_id'])) {
            return [];
        }

        //Cleaned on the way out as well as in, so an article saved before
        //save_article() cleaned is safe too. Every reader comes through here:
        //the page, the edit form, the downloads and the delete warning.
        $article['content'] = SafeHtml::rich((string) ($article['content'] ?? ''));

        //decrypted only here, after the visibility check above has passed; the
        //ciphertext is dropped so nothing downstream can print it by mistake
        $stored = $article['secret_field'] ?? null;
        unset($article['secret_field']);
        $article['secret'] = self::open_secret($stored, $stored ? Secrets::keyring($this->core->config_root) : null);

        //only the categories this reader can see: a private category's name
        //is its owner's business, even on an article filed under it
        [$cat_visible, $cat_params] = $this->category_visible_sql('c');

        $article['categories'] = $this->db->select(
            "SELECT c.mdsg_krepo_cats_id, c.title, " . ($this->has_sharing() ? 'c.is_private' : '0') . " AS is_private
               FROM mdsg_krepo_cats c
               JOIN mdsg_krepo_cats_lu lu ON lu.mdsg_krepo_cats_id = c.mdsg_krepo_cats_id
              WHERE lu.mdsg_krepo_id = :id AND c.deleted = 0 AND {$cat_visible}
              ORDER BY c.title",
            ['id' => $id] + $cat_params
        ) ?: [];

        //each as its full path (3.12.0), and how many folders it is in that
        //this reader cannot see: counted, never named
        $article['folder_paths'] = $this->article_folder_paths($id);
        $all_folders = (int) ($this->db->select(
            "SELECT COUNT(*) AS c FROM mdsg_krepo_cats_lu lu
               JOIN mdsg_krepo_cats c ON c.mdsg_krepo_cats_id = lu.mdsg_krepo_cats_id
              WHERE lu.mdsg_krepo_id = :id AND c.deleted = 0",
            ['id' => $id],
            1
        )['c'] ?? 0);
        $article['hidden_folders'] = max(0, $all_folders - count($article['categories']));

        //after the visibility check, like everything else here
        $article['tags'] = $this->tags_available() ? $this->tags()->on(self::TAG_TABLE, $id) : [];

        return $article;
    }

    /**
     * The shelf's fragment: the recently added or edited view and the full
     * list beneath it, or — once something is typed — the search results
     * alone. Clearing the box puts the recent view back, as on the widget.
     *
     * The recent view is shown only on "All articles". A category is a filter,
     * and a list headed "recent" that ignored it would look wrong.
     */
    private function shelf(array $src, string $cat): string
    {

        $searching = $this->has_search_terms(ListView::query($src));

        $recent = '';

        //a tag is a filter too, the same as a category
        if (!$searching && $cat === '' && !$this->tag_filter($src)) {
            $recent = $this->recent_html(self::SHELF_RECENT);
        }

        return $recent . $this->article_rows($src, $cat, 'ajax_search', $recent !== '' ? 'All articles' : '');
    }

    /**
     * The sidebar's folders, depth-first: shelf folders, then private ones.
     * Each knows its depth, whether it has folders inside, and whether it
     * starts open — a folder on the way to the one being read opens, so the
     * reader can see where they are; the rest start closed.
     */
    private function sidebar_folders(int $selected): array
    {
        $tree = $this->visible_folders();
        $open = array_map(static fn(array $r): int => (int) $r['mdsg_krepo_cats_id'], $tree->path($selected));

        $out = [];
        foreach ([false, true] as $private) {
            foreach ($tree->flat(static fn(array $r): bool => (int) !empty($r['is_private']) === (int) $private) as $row) {
                $id = (int) $row['mdsg_krepo_cats_id'];
                $parent_open = true;
                foreach (array_slice($tree->path($id), 0, -1) as $ancestor) {
                    $parent_open = $parent_open && in_array((int) $ancestor['mdsg_krepo_cats_id'], $open, true);
                }
                $row['has_kids']  = $tree->children($id) !== [];
                $row['is_open']   = in_array($id, $open, true) && $row['has_kids'];
                $row['shown']     = (int) $row['depth'] === 0 || $parent_open;
                $row['parent']    = count($tree->path($id)) > 1 ? (int) $tree->path($id)[count($tree->path($id)) - 2]['mdsg_krepo_cats_id'] : 0;
                $row['can_manage'] = $this->can_manage_category($row);
                $out[] = $row;
            }
        }

        //the sidebar heads the private ones with their own label
        foreach ($out as $i => $row) {
            if (!empty($row['is_private'])) {
                $out[$i]['first_private'] = true;
                break;
            }
        }

        return $out;
    }

    /** The shelf's list, declared once for its page load and every live update. */
    private function shelf_list(string $usemethod): ListView
    {
        return new ListView(
            __CLASS__,
            $usemethod,
            'krepo_results',
            ['title' => 'Title', 'author' => 'Author', 'updated' => 'Updated'],
            'title',
            'asc',
            self::SHELF_PER_PAGE,
            'articles'
        );
    }

    /**
     * The article list as HTML — the same rows whether the page rendered them
     * or live search did, so the two cannot drift apart. Searched, sorted and
     * paged by the lists rule: a COUNT with the same WHERE, then one page.
     *
     * @param array  $src       the request: value or q, sort, dir, page
     * @param string $usemethod where the headers and pager post back to
     */
    private function article_rows(array $src, string $cat, string $usemethod, string $heading = ''): string
    {

        $list = $this->shelf_list($usemethod);
        $q    = ListView::query($src);

        //a real folder (not a sidebar special), on a site with folders
        $folder = (int) $cat && $this->has_folders() ? $this->visible_folders()->get((int) $cat) : null;
        $searching_folder = $folder !== null && $this->has_search_terms($q);

        [$visible, $params] = $this->visibility_sql();

        $joins = '';
        $ands  = '';

        //Removed articles are outside visibility_sql(), which is live ones
        //only, so this is the one list that swaps the rule rather than
        //narrowing it — to the ones this reader could bring back.
        $removed = $cat === self::REMOVED_CAT;

        if ($removed) {
            [$visible, $params] = $this->removed_sql('k');
        }

        if ($cat === self::BOOKMARKS_CAT) {
            //the reader's own marks, from their own table
            $joins .= " JOIN mdsg_krepo_bookmarks bm ON bm.mdsg_krepo_id = k.mdsg_krepo_id AND bm.user_id = :bmuser ";
            $params['bmuser'] = $this->me;
        } elseif ($cat === self::SHARED_CAT) {
            //visible, private, and somebody else's: visibility_sql() has
            //already decided it was shared with this reader
            $ands .= " AND k.is_private = 1 AND k.user_id <> :shared_me ";
            $params['shared_me'] = $this->me;
        } elseif ($cat === self::IMPORTED_CAT && $this->has_import()) {
            $ands .= " AND k.user_id = :imp_me AND k.import_unchecked = 1 ";
            $params['imp_me'] = $this->me;
        } elseif ((int) $cat && $searching_folder) {
            //searching inside a folder looks through it and everything below
            //(3.12.0); browsing it shows only what is filed directly in it
            [$in_branch, $branch_params] = $this->ids_in_sql('lu.mdsg_krepo_cats_id', $this->visible_folders()->branch((int) $cat) ?: [(int) $cat], 'br');
            $joins .= " JOIN mdsg_krepo_cats_lu lu ON lu.mdsg_krepo_id = k.mdsg_krepo_id AND {$in_branch} ";
            $params += $branch_params;
        } elseif ((int) $cat) {
            $joins .= " JOIN mdsg_krepo_cats_lu lu ON lu.mdsg_krepo_id = k.mdsg_krepo_id AND lu.mdsg_krepo_cats_id = :cat ";
            $params['cat'] = (int) $cat;

            //"My Personal Articles" is one row serving everybody. Before
            //sharing, visibility alone kept each reader to their own; now an
            //article shared with you would turn up in YOUR personal shelf,
            //which it is not. Shared ones are under "Shared with me".
            if ($this->is_system_category((int) $cat)) {
                $ands .= " AND k.user_id = :personal_me ";
                $params['personal_me'] = $this->me;
            }
        }

        //Filtering by tag is a JOIN inside this query, so it is inside
        //visibility_sql() as well: a tag on a private article finds nothing
        //for a reader who may not see it, and counts it nowhere either.
        $tag = $this->tag_filter($src);

        if ($tag) {
            [$tag_join, $tag_params] = $this->tags()->join_sql(self::TAG_TABLE, 'k.mdsg_krepo_id', 'tg');
            $joins .= $tag_join;
            $ands  .= " AND tg.slug = :tg_slug ";
            $params = $params + $tag_params + ['tg_slug' => $tag['slug']];
        }

        [$search_sql, $search_params] = $this->search_sql($q);

        $ands  .= $search_sql;
        $params = $params + $search_params;

        $from = "FROM mdsg_krepo k
                 LEFT JOIN users u ON u.user_id = k.user_id
                 {$joins}
                WHERE {$visible} {$ands}";

        //counted with the same WHERE, so the pager is clamped after filtering
        $total = (int) ($this->db->select(
            "SELECT COUNT(DISTINCT k.mdsg_krepo_id) AS c {$from}",
            $params,
            1
        )['c'] ?? 0);

        $state = $list->state($src, $total);
        $dir   = $state['dir'] === 'desc' ? 'DESC' : 'ASC';
        $order = self::SHELF_SORTS[$state['sort']] ?? self::SHELF_SORTS['title'];

        $rows = $total === 0 ? [] : ($this->db->select(
            "SELECT k.mdsg_krepo_id, k.title, k.is_private, k.user_id, k.date_added, k.date_modified,
                    u.user_first, u.user_last,
                    " . self::TOUCHED_SQL . " AS touched, " . self::IS_EDITED_SQL . " AS is_edited
                    " . ($folder !== null && $this->has_search_text() ? ', LEFT(k.content_text, 240) AS excerpt' : '') . "
                    " . $this->import_select() . "
               {$from}
              GROUP BY k.mdsg_krepo_id
              ORDER BY {$order} {$dir}, k.mdsg_krepo_id {$dir}
              LIMIT {$state['limit']} OFFSET {$state['offset']}",
            $params
        ) ?: []);

        //Folders whose names match, listed apart from the articles (3.13.0):
        //on page 1 only, and only where the list is a place — all articles or
        //a folder. Bookmarks, Shared with me, Removed and a tag are lists of
        //articles, with no folders in them to find.
        $folder_hits = '';
        if ((int) $state['page'] === 1 && !$tag && ($cat === '' || $folder !== null) && $this->has_search_terms($q) && $this->has_folders()) {
            $folder_hits = $this->folder_hits_html($q, $folder !== null ? (int) $cat : 0);
        }

        $temp = [
            'links'     => $this->links,
            'rows'      => [],
            'list'      => $list->controls($state, ['cat' => $cat, 'tag' => $tag['slug'] ?? '']),
            'folder_hits' => $folder_hits,
            'heading'   => $tag ? 'Tagged “' . $tag['name'] . '”' : ($removed ? 'Removed articles' : ($folder_hits !== '' ? 'Articles' : $heading)),
            'removed'   => $removed,
            //"Imported, to check": ticks and Looks right buttons on the rows
            'imported'  => $cat === self::IMPORTED_CAT && $this->has_import(),
            'classname' => __CLASS__,
            'tag'       => $tag,
            'searched'  => $q !== '',
            //appended to every result link, so the article opens at the match
            'frag'      => $this->text_fragment($q),
        ];

        //one query for the page's tags, not one per row
        $row_tags = $rows && $this->tags_available()
            ? $this->tags()->on_rows(self::TAG_TABLE, array_column($rows, 'mdsg_krepo_id'))
            : [];

        foreach ($rows as $row) {
            $row['tags']    = $row_tags[(int) $row['mdsg_krepo_id']] ?? [];
            $row['author']  = trim(($row['user_first'] ?? '') . ' ' . ($row['user_last'] ?? '')) ?: 'Unknown';
            $row['is_mine'] = ((int) ($row['user_id'] ?? 0) === $this->me);
            $row['when']    = $this->when_line($row);
            //"Move to…" (3.12.4): the same rule as a drag, may this reader file it
            $row['can_file'] = $this->can_manage($row);
            $temp['rows'][] = $row;
        }

        if ($folder === null) {
            return Templater::fill_template($this->module_path . '/assets/templates/content-list.twig', null, $temp);
        }

        //Inside a folder: its path, its subfolders (first page only, and not
        //while searching), and the reader's view. A search or a tag shows List,
        //whatever the view: results are a list, with match fragments.
        $tree = $this->visible_folders();
        $view = ($searching_folder || $tag) ? 'list' : $this->preferred_view();
        $temp += [
            'folder'      => $folder,
            'path'        => $tree->path((int) $cat),
            'view'        => $view,
            'views'       => self::VIEWS,
            'subfolders'  => ($searching_folder || (int) $state['page'] > 1) ? [] : $this->subfolder_cards($tree, (int) $cat, $view === 'stacks'),
            'can_manage'  => $this->can_manage_category($folder),
            //Share (3.15.0): a private folder's owner; a shelf folder has no grants
            'can_share'   => $this->has_sharing() && (int) ($folder['is_private'] ?? 0) === 1 && $this->can_manage_category($folder),
            //a reader of a private folder with a live open link may copy it (3.17.0)
            'folder_link' => (int) ($folder['is_private'] ?? 0) === 1 && !$this->can_manage_category($folder)
                ? (($link = $this->working_link('category', (int) $cat)) ? $this->open_link_address($link) : null)
                : null,
            //"Move to…", the non-drag way to move this folder
            'move_places' => $this->can_manage_category($folder) && !$searching_folder ? $this->folder_places($folder) : [],
            'parent_id'   => (int) ($folder['parent_id'] ?? 0),
            //"New folder" right here: a private folder's owner, or an admin on the shelf
            'new_folder'  => $this->may_add_folder_in($folder),
            'columns'     => $view === 'columns' ? $this->folder_columns($tree, (int) $cat) : [],
            'preview'     => $view === 'columns' ? $this->column_preview((int) ($src['preview'] ?? 0), $temp['rows']) : null,
            //the folders an article here can be moved to, once for every row's "Move to…"
            'file_places' => array_filter($temp['rows'], static fn(array $r): bool => !empty($r['can_file']))
                ? $this->file_places((int) $cat) : [],
            'cat_id'      => (int) $cat,
            //the Columns view's imported badge: a. not row., so it needs this directly
            'me'          => $this->me,
        ];

        return Templater::fill_template($this->module_path . '/assets/templates/content-folder.twig', null, $temp);
    }

    /** How many matching folders a search lists before it says how many more. */
    private const FOLDER_HITS = 12;

    /**
     * The folders a search found, as HTML: a "Folders" section that sits above
     * the articles, never mixed in with them (3.13.0).
     *
     * A folder matches on its NAME, by Search::matches(), so the words mean
     * what they mean in the article search: every word somewhere in the name,
     * a quoted phrase exactly. Not on its path, or searching "software" would
     * list every folder inside Software. Only folders this reader can see
     * (visible_folders()); inside a folder ($in), only the ones below it, as
     * the article search there looks through its branch.
     *
     * '' when nothing matched, so the list renders as it did before.
     */
    private function folder_hits_html(string $q, int $in): string
    {
        $hits = $this->folder_hits($q, $in);

        if ($hits === []) {
            return '';
        }

        return Templater::fill_template($this->module_path . '/assets/templates/content-folder-hits.twig', null, [
            'links' => $this->links,
            'hits'  => array_slice($hits, 0, self::FOLDER_HITS),
            'more'  => max(0, count($hits) - self::FOLDER_HITS),
        ]);
    }

    /**
     * The folders whose names match $q, in path order, each with 'where' (its
     * path above it) and 'item_count'. One finder for the shelf and the
     * widget, so the two cannot answer the same search differently.
     *
     * @return list<array>
     */
    private function folder_hits(string $q, int $in = 0): array
    {
        if (!$this->has_search_terms($q) || !$this->has_folders()) {
            return [];
        }

        $tree = $this->visible_folders();
        $pool = $in
            ? array_map([$tree, 'get'], array_values(array_diff($tree->branch($in), [$in])))
            : $tree->all();

        $hits = [];
        foreach ($pool as $row) {
            if ($row === null || !Search::matches($q, [(string) ($row['title'] ?? '')])) {
                continue;
            }

            $id   = (int) $row[FolderTree::ID];
            $path = $tree->path($id);
            array_pop($path);

            $row['where']      = implode(' › ', array_column($path, 'title'));
            $row['item_count'] = (int) ($row['article_count'] ?? 0) + count($tree->children($id));
            $hits[] = $row;
        }

        //the shelf before private folders, then by where they are and their name
        usort($hits, static fn(array $a, array $b): int =>
            ((int) !empty($a['is_private']) <=> (int) !empty($b['is_private']))
            ?: strnatcasecmp(ltrim($a['where'] . ' › ' . $a['title'], ' ›'), ltrim($b['where'] . ' › ' . $b['title'], ' ›')));

        return $hits;
    }

    /**
     * Columns view: one column per level from the top down to the open folder,
     * as Finder draws it — each level's folders AND articles (3.12.1; the
     * first version showed folders only, so a parent's articles vanished),
     * with the folder on the path marked. Each column names the folder whose
     * contents it is, so the whole column is a drop target for it; the top
     * level is no folder (articles live in folders), so it names none.
     */
    private function folder_columns(FolderTree $tree, int $open): array
    {
        $path = $tree->path($open);
        $kind = (int) !empty($path[0]['is_private']);
        $cols = [];
        $parent = null;

        foreach ($path as $step) {
            $kids = array_filter($tree->children($parent), static fn(array $r): bool => (int) !empty($r['is_private']) === $kind);
            $cols[] = [
                'folder'   => (int) $parent,
                'folders'  => array_values($kids),
                'articles' => $parent ? $this->folder_articles((int) $parent, 200) : [],
                'on'       => (int) $step['mdsg_krepo_cats_id'],
            ];
            $parent = (int) $step['mdsg_krepo_cats_id'];
        }

        return $cols;
    }

    /**
     * The folders an article is in that this reader can see, each as its path
     * from the top: [[ {id, title}, ... ], ...], shortest first.
     */
    private function article_folder_paths(int $id): array
    {
        $tree  = $this->visible_folders();
        $paths = [];
        foreach ($this->db->select(
            'SELECT mdsg_krepo_cats_id FROM mdsg_krepo_cats_lu WHERE mdsg_krepo_id = :id',
            ['id' => $id]
        ) ?: [] as $lu) {
            $path = $tree->path((int) $lu['mdsg_krepo_cats_id']);
            if ($path !== []) {
                $paths[] = array_map(static fn(array $r): array => [
                    'id' => (int) $r['mdsg_krepo_cats_id'], 'title' => (string) $r['title'], 'is_private' => (int) !empty($r['is_private']),
                ], $path);
            }
        }
        usort($paths, static fn(array $a, array $b): int =>
            strnatcasecmp(implode(' / ', array_column($a, 'title')), implode(' / ', array_column($b, 'title'))));

        return $paths;
    }

    /**
     * The folders this reader may file an article in, as an indented tree
     * (shelf, then private), leaving out $except — the folder it is in now.
     * For "Move to…" (3.12.4); the same set the article form offers.
     *
     * @return list<array{id:int, title:string, depth:int, is_private:int}>
     */
    private function file_places(int $except): array
    {
        [$fileable, $params] = $this->category_fileable_sql('c');
        $tree = new FolderTree($this->db->select(
            "SELECT c.mdsg_krepo_cats_id, c.title, c.sort_order, c.is_system, c.user_id, c.parent_id,
                    " . ($this->has_sharing() ? 'c.is_private' : '0') . " AS is_private
               FROM mdsg_krepo_cats c
              WHERE c.deleted = 0 AND {$fileable}",
            $params
        ) ?: []);

        $out = [];
        foreach ([0, 1] as $private) {
            foreach ($tree->flat(static fn(array $r): bool => (int) $r['is_private'] === $private) as $row) {
                if ((int) $row['mdsg_krepo_cats_id'] !== $except) {
                    $out[] = ['id' => (int) $row['mdsg_krepo_cats_id'], 'title' => (string) $row['title'],
                              'depth' => (int) $row['depth'], 'is_private' => $private];
                }
            }
        }

        return $out;
    }

    /** The article picked in Columns, if it is on this page: its details for the preview column. */
    private function column_preview(int $id, array $rows): ?array
    {
        foreach ($rows as $row) {
            if ((int) $row['mdsg_krepo_id'] === $id) {
                $row['folders'] = $this->article_folder_paths($id);

                return $row;
            }
        }

        return null;
    }

    /**
     * The recently added or edited view on the shelf: the same rows as the
     * widget's, more of them, with the author. Nothing at all when the reader
     * can see no articles — the list below says so already.
     */
    private function recent_html(int $limit): string
    {

        $rows = $this->recent_rows($limit);

        if (!$rows) {
            return '';
        }

        foreach ($rows as &$row) {
            $row['author'] = trim(($row['user_first'] ?? '') . ' ' . ($row['user_last'] ?? '')) ?: 'Unknown';
        }
        unset($row);

        return Templater::fill_template(
            $this->module_path . '/assets/templates/content-recent.twig',
            null,
            ['links' => $this->links, 'rows' => $rows]
        );
    }

    /**
     * "Added 3 March 2024, revised 2 August 2026", or as much of it as is known.
     *
     * 24 of the articles carried '0000-00-00' before this rewrite and now carry
     * null, so "when" is genuinely unknown for most of the older ones and says
     * so rather than inventing a date.
     */
    private function when_line(array $row): string
    {

        $bits = [];

        if (!empty($row['date_added'])) {
            $bits[] = 'Added ' . date('j M Y', strtotime($row['date_added']));
        }

        if (!empty($row['date_modified'])) {
            $bits[] = 'revised ' . date('j M Y', strtotime($row['date_modified']));
        }

        return $bits ? implode(', ', $bits) : '';
    }

    /**
     * The visible words of an article, for the search index.
     *
     * Kept as a named method because it says what it is FOR here — the content
     * column is HTML written in Summernote, and the FULLTEXT index used to sit
     * on it directly, so every attribute name, class, inline style and URL was
     * searchable prose. Six of the thirteen articles matched a search for
     * "style", six for "href", five for "font". A search for "test" returned an
     * article whose only "test" was a data-testid in markup pasted from an
     * email.
     *
     * The extraction itself is core's: this was the first table to need it and
     * it is no longer the only one, so the traps in it are recorded once.
     *
     * @see \estuaries\Search::to_text()
     */
    public static function content_to_text(string $html): string
    {
        return Search::to_text($html);
    }

    /* =========================================================================
     * THE SECRET FIELD (3.4.0)
     *
     * Plain text on the form and on the article, ciphertext in the database.
     * Encrypted with core's Secrets (XSalsa20-Poly1305, key in
     * /config/secrets.key) for the reason Secrets gives: the local database is
     * a restored copy of production, so plaintext in a column is plaintext in
     * every dump and on every laptop. The key does not travel with the dump.
     *
     * It protects the database at rest, not the page. Anyone who may read the
     * article reads the secret, so a secret in a PUBLIC article is readable by
     * everyone with an account.
     * ====================================================================== */

    /**
     * Encrypt a secret for storage. Empty (after trimming) stores NULL, not an
     * encrypted empty string, so "no secret" stays visible in the table.
     */
    public static function seal_secret(string $plain, string $key): ?string
    {
        $plain = trim($plain);

        return $plain === '' ? null : Secrets::encrypt_with($plain, $key);
    }

    /**
     * Decrypt a stored secret for display.
     *
     * 'readable' is false only when something IS stored and will not open,
     * which almost always means the database came from another server and
     * this server's key is a different one. That case must not read as "no
     * secret": the form would then show an empty box, and saving it would
     * erase a value nobody here could see.
     *
     * $key is one key, or this server's keyring (key id => key), which also
     * opens values sealed with a key kept in config/secrets.d/.
     *
     * @param string|array<string,string>|null $key
     * @return array{value: string, stored: bool, readable: bool}
     */
    public static function open_secret(?string $stored, string|array|null $key): array
    {
        $stored = (string) $stored;

        if ($stored === '') {
            return ['value' => '', 'stored' => false, 'readable' => true];
        }

        $plain = match (true) {
            $key === null    => null,
            is_array($key)   => Secrets::open_with($stored, $key),
            default          => Secrets::decrypt_with($stored, $key),
        };

        return $plain === null
            ? ['value' => '', 'stored' => true, 'readable' => false]
            : ['value' => $plain, 'stored' => true, 'readable' => true];
    }

    /**
     * What a save should write to secret_field: [true, value-or-null] to
     * write, or [false, null] to leave the column alone.
     *
     * Left alone when: the column does not exist yet (3.4.0 not run); the box
     * came back empty over a secret this server cannot decrypt (see
     * open_secret()); or the secret is unchanged, because re-encrypting draws a
     * fresh nonce, the bytes differ, and ON UPDATE would stamp date_modified on
     * an article nobody changed.
     *
     * @return array{0: bool, 1: ?string}
     */
    private function secret_to_write(string $posted, array $existing): array
    {
        if (!$this->has_column('secret_field')) {
            return [false, null];
        }

        $posted = trim($posted);
        $was    = $existing['secret'] ?? ['value' => '', 'stored' => false, 'readable' => true];

        if ($posted === '') {
            return ($was['stored'] && $was['readable']) ? [true, null] : [false, null];
        }

        if ($was['readable'] && $posted === $was['value']) {
            return [false, null];
        }

        $key = $this->secret_key();

        if ($key === null) {
            $this->core->set_message_error(
                'The Secret Field was NOT saved: this server\'s encryption key could not be read or created. '
                . 'Everything else on the article was.'
            );

            return [false, null];
        }

        return [true, self::seal_secret($posted, $key)];
    }

    /** This server's encryption key, or null. Created on first use. */
    private function secret_key(): ?string
    {
        return Secrets::key($this->core->config_root);
    }

    /**
     * The typed query as bare words, and as words plus quoted phrases.
     *
     * Both are core's now. They stay as named methods here because the text
     * fragment on each result link is built from the SAME parse as the SQL —
     * that is the whole reason the words searched for are the words the browser
     * highlights, and a second parser would break it silently.
     *
     * @see \estuaries\Search::terms()
     *
     * @return string[]
     */
    private function search_words(string $q): array
    {
        //fulltext_words(), not words(): these are the words that go to
        //AGAINST(), and the text fragment on each result link is built from the
        //same list so the words searched for are the words highlighted.
        return Search::fulltext_words($q);
    }

    /** @return array{words: string[], phrases: string[]} */
    private function search_terms(string $q): array
    {
        return Search::terms($q);
    }

    /** True when there is something to search for — see ajax_search_panel(). */
    private function has_search_terms(string $q): bool
    {
        return Search::has_terms($q);
    }

    /**
     * The loose words as BOOLEAN MODE syntax, wildcarded.
     *
     * Only the text fragment builder still asks for this on its own; the SQL
     * gets it from Search::fulltext_where().
     */
    private function boolean_terms(string $q): string
    {
        return implode(' ', array_map(fn($w) => $w . '*', Search::words($q)));
    }

    /**
     * The WHERE fragment that applies a query, with its bound parameters.
     *
     * One builder for the shelf and the widget, so the two cannot answer the
     * same search differently.
     *
     * Loose words go to fulltext, wildcarded, which is what makes a half-typed
     * word find anything at all. Quoted phrases are ANDed on top and matched
     * with LIKE rather than a fulltext phrase search, because InnoDB drops
     * stopwords inside a phrase: AGAINST('"welcome to windows"') also matches
     * "Welcome from Windows", and "to" is in its default stopword list. A
     * quoted phrase is a promise of exactness, and LIKE is the only thing here
     * that keeps it.
     *
     * A query with nothing searchable in it — a lone quote, say, mid-typing —
     * returns no fragment at all, which shows everything. That matches what an
     * empty box does; callers with no shelf behind them ask has_search_terms()
     * first.
     *
     * @return array{0: string, 1: array} [sql, params]
     */
    /**
     * Has 3.3.2 landed on THIS database?
     *
     * Memoised: the shelf and the widget both ask, and the answer cannot change
     * mid-request. One cheap information_schema row, and only when somebody has
     * actually typed something.
     */
    private function has_search_text(): bool
    {
        return $this->has_column('content_text');
    }

    /** @var array<string,bool> "table.column" asked about => is it there */
    private array $has_column = [];

    /**
     * Does this column exist yet? For the ones a migration added (content_text
     * in 3.3.2, secret_field in 3.4.0, the 3.5.0 sharing schema), so code that
     * arrives ahead of its migration degrades rather than naming a missing
     * column. A missing TABLE answers false too.
     */
    private function has_column(string $column, string $table = 'mdsg_krepo'): bool
    {
        $key = $table . '.' . $column;

        if (isset($this->has_column[$key])) {
            return $this->has_column[$key];
        }

        $row = $this->db->select(
            "SELECT COUNT(*) AS c FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = :tbl
                AND column_name = :col",
            ['tbl' => $table, 'col' => $column],
            1
        );

        return $this->has_column[$key] = (int) ($row['c'] ?? 0) > 0;
    }

    private function search_sql(string $q, string $alias = 'k'): array
    {
        /*
         * A DATABASE THAT HAS NOT HAD 3.3.2 YET STILL GETS A SEARCH.
         *
         * Code and schema arrive separately. Migrations run from
         * set_module_config() on instantiation, but ONLY if updates.php is on
         * the server — Modules.php wraps the whole step in file_exists() and
         * says nothing when it is absent. An SFTP deploy carrying
         * KnowledgeRepo.php and leaving updates.php behind therefore produces a
         * module whose search names a column nobody has created.
         *
         * And MySQL does not degrade when MATCH has no index or a named column
         * is missing — it ERRORS. So the whole search fell over, including the
         * dashboard widget, which put a red database error on the front page of
         * the site for every user rather than on a screen an admin had opened.
         *
         * Falling back to a title LIKE is a NARROWER search, not a broken one:
         * it finds fewer things and says nothing false about the ones it finds.
         * It heals itself the moment the migration runs.
         */
        if (!$this->has_search_text()) {

            [$clause, $params] = Search::where($q, ["{$alias}.title"]);

            return [$clause === '' ? '' : ' AND ' . $clause, $params];
        }

        //content_text, never content: the HTML column must not be matched
        //against again. That is the defect this whole shape exists to fix.
        [$clause, $params] = Search::fulltext_where(
            $q,
            ["{$alias}.title", "{$alias}.content_text"],
            //the half-typed word someone is still in the middle of — a search
            //that only answers on whole words is not a live search
            ["{$alias}.title"]
        );

        //Callers splice this straight after an existing condition, so it keeps
        //its leading AND rather than making two call sites remember one.
        return [$clause === '' ? '' : ' AND ' . $clause, $params];
    }

    /**
     * The scroll-to-text fragment appended to a result's link, so opening an
     * article lands on what was searched for instead of at the top of it.
     *
     * One directive per word rather than one for the whole phrase: the search
     * matches title OR content and ranks by relevance, so the words an article
     * matched on are often nowhere near each other and a phrase directive would
     * find nothing. Separate directives highlight each word where it actually
     * sits. Returns '' for an empty query, which makes the shelf's links plain.
     *
     * It degrades to nothing rather than to something wrong. A fragment that
     * matches no text leaves the page at the top, which is where it would have
     * been anyway — so the half-typed word live search deliberately supports
     * ("licen") simply does not highlight, because the browser requires a whole
     * word at both ends of a match while the SQL wildcards the tail.
     */
    private function text_fragment(string $q): string
    {

        $terms = $this->search_terms($q);

        //A quoted phrase is ONE directive. Text fragments match a run of words
        //across the whole phrase, which is exactly what was asked for, and it
        //puts the highlight on the thing someone went to the trouble of
        //quoting. Phrases come first so the cap below never drops one in favour
        //of a loose word.
        $directives = array_map(
            fn(string $phrase): string => $this->fragment_directive($phrase),
            $terms['phrases']
        );

        //punctuation the SQL side can leave alone, because fulltext ignores it
        //anyway. Here it is part of the string being looked for, so "really?"
        //would only match text that also carries the question mark. A word left
        //with no letters or digits at all is dropped rather than trimmed
        //further: a lone "&" is not something anyone is looking for.
        //fulltext_words(), so the loose words highlighted are the loose words
        //SEARCHED — AGAINST() strips + - > < ( ) ~ * " @, so "well-known" goes
        //to the index as "well" and "known" and the highlight has to agree.
        //A single directive for "well-known" would fail to highlight an article
        //that says "well known", which the search legitimately matched.
        $words = array_filter(array_map(
            fn($w) => trim($w, ".,;:!?\'\u{2019}\"()[]{}"),
            Search::fulltext_words(implode(' ', $terms['words']))
        ), fn($w) => preg_match('/[\p{L}\p{N}]/u', $w) === 1);

        //scrolling to the first "the" in an article is worse than not scrolling
        //at all. Length is the wrong test for that — it drops "S3" and "VM",
        //which are usually the most distinctive word in the query, while
        //keeping "the" — so name the words instead. If that leaves nothing the
        //query was ALL stopwords, and highlighting them beats highlighting
        //nothing, so use what was typed. A query that also carries a phrase
        //needs no such fallback: the phrase is already the better highlight.
        $useful = array_filter($words, fn($w) => !in_array(mb_strtolower($w), self::HIGHLIGHT_SKIP, true));
        $words  = $useful ?: ($directives ? [] : $words);

        foreach ($words as $word) {
            $directives[] = $this->fragment_directive($word);
        }

        //a browser highlights each one, and past a handful the URL is longer
        //than the search that built it for no more usefulness
        $directives = array_slice($directives, 0, 4);

        if (!$directives) {
            return '';
        }

        return '#:~:' . implode('&', $directives);
    }

    /**
     * One text= directive for a word or a phrase.
     *
     * '-' separates the parts of a directive and '~' opens the fragment itself,
     * and rawurlencode() leaves both alone. search_words() strips them as
     * fulltext operators, so nothing reaches here carrying one from that path —
     * but a QUOTED phrase is passed through whole and can, which is what makes
     * this more than belt and braces now.
     */
    private function fragment_directive(string $text): string
    {

        return 'text=' . str_replace(['-', '~'], ['%2D', '%7E'], rawurlencode($text));
    }

    /**
     * Categories, with how many articles this user can actually see in each —
     * counting the ones they cannot see would leak their existence.
     *
     * The personal category is dropped for anyone who has no private articles,
     * rather than showing everyone a shelf reading zero.
     */
    private function category_list(string $selected = ''): array
    {

        [$visible, $params] = $this->visibility_sql();

        $out = [];

        //bookmarks first, and only for a reader who has some
        $bookmarks = (int) ($this->db->select(
            "SELECT COUNT(*) AS c
               FROM mdsg_krepo_bookmarks bm
               JOIN mdsg_krepo k ON k.mdsg_krepo_id = bm.mdsg_krepo_id
              WHERE bm.user_id = :bmuser AND {$visible}",
            $params + ['bmuser' => $this->me],
            1
        )['c'] ?? 0);

        if ($bookmarks > 0) {
            $out[] = [
                'mdsg_krepo_cats_id' => self::BOOKMARKS_CAT,
                'title'              => 'My Bookmarks',
                'is_system'          => 1,
                'article_count'      => $bookmarks,
                'selected'           => ($selected === self::BOOKMARKS_CAT),
            ];
        }

        //other people's private articles shared with this reader, second
        if ($this->has_sharing()) {
            $shared = (int) ($this->db->select(
                "SELECT COUNT(*) AS c FROM mdsg_krepo k
                  WHERE {$visible} AND k.is_private = 1 AND k.user_id <> :shared_me",
                $params + ['shared_me' => $this->me],
                1
            )['c'] ?? 0);

            if ($shared > 0) {
                $out[] = [
                    'mdsg_krepo_cats_id' => self::SHARED_CAT,
                    'title'              => 'Shared with me',
                    'is_system'          => 1,
                    'article_count'      => $shared,
                    'selected'           => ($selected === self::SHARED_CAT),
                ];
            }
        }

        //the reader's own imports not checked yet (3.14.0), only when there are some
        if ($this->has_import()) {
            $unchecked = (int) ($this->db->select(
                "SELECT COUNT(*) AS c FROM mdsg_krepo k
                  WHERE k.deleted = 0 AND k.user_id = :imp_me AND k.import_unchecked = 1",
                ['imp_me' => $this->me],
                1
            )['c'] ?? 0);

            if ($unchecked > 0) {
                $out[] = [
                    'mdsg_krepo_cats_id' => self::IMPORTED_CAT,
                    'title'              => 'Imported, to check',
                    'is_system'          => 1,
                    'is_imported'        => 1,
                    'article_count'      => $unchecked,
                    'selected'           => ($selected === self::IMPORTED_CAT),
                ];
            }
        }

        //removed articles this reader could bring back, last of the specials:
        //it is a place to recover from, not somewhere to read
        [$removed, $rm_params] = $this->removed_sql('k');
        $removed_count = (int) ($this->db->select(
            "SELECT COUNT(*) AS c FROM mdsg_krepo k WHERE {$removed}",
            $rm_params,
            1
        )['c'] ?? 0);

        if ($removed_count > 0) {
            $out[] = [
                'mdsg_krepo_cats_id' => self::REMOVED_CAT,
                'title'              => 'Removed',
                'is_system'          => 1,
                'is_removed'         => 1,
                'article_count'      => $removed_count,
                'selected'           => ($selected === self::REMOVED_CAT),
            ];
        }

        [$cat_visible, $cat_params] = $this->category_visible_sql('c');
        $sharing = $this->has_sharing();

        //A system category (the personal one) counts only the reader's own
        //articles — see the matching filter in article_rows(). Private
        //categories come last, and are listed even when empty: they are
        //somebody's folder, not a filter that happens to match nothing.
        $cats = $this->db->select(
            "SELECT c.mdsg_krepo_cats_id, c.title, c.is_system, c.sort_order,
                    " . ($this->has_folders() ? 'c.parent_id' : 'NULL AS parent_id') . ",
                    " . ($sharing ? 'c.is_private, c.user_id' : '0 AS is_private, NULL AS user_id') . ",
                    (SELECT COUNT(*)
                       FROM mdsg_krepo_cats_lu lu
                       JOIN mdsg_krepo k ON k.mdsg_krepo_id = lu.mdsg_krepo_id
                      WHERE lu.mdsg_krepo_cats_id = c.mdsg_krepo_cats_id AND {$visible}
                        AND (COALESCE(c.is_system, 0) = 0 OR k.user_id = :personal_me)
                    ) AS article_count
               FROM mdsg_krepo_cats c
              WHERE c.deleted = 0 AND {$cat_visible}
              ORDER BY " . ($sharing ? 'c.is_private, ' : '') . "c.sort_order, c.title",
            $params + $cat_params + ['personal_me' => $this->me]
        ) ?: [];

        $folders = [];

        foreach ($cats as $cat) {

            if (!empty($cat['is_system']) && (int) $cat['article_count'] === 0) {
                continue;
            }

            $cat['is_mine'] = (int) ($cat['user_id'] ?? 0) === $this->me;

            $cat['selected'] = ((string) $cat['mdsg_krepo_cats_id'] === $selected);
            $out[]     = $cat;
            $folders[] = $cat;
        }

        //every folder this reader can see, for the tree (visible_folders())
        $this->folder_rows = $folders;

        return $out;
    }

    /* =========================================================================
     * FOLDERS (3.12.0)
     *
     * Categories nest through parent_id, file-system style: a tree in the
     * sidebar, a path above the list, Finder-like views. Browsing a folder
     * shows what is filed DIRECTLY in it; searching inside one looks through
     * it and everything below. Shelf and private folders are two trees, and
     * sharing a private folder shares its whole branch (shared_folder_ids()).
     * FolderTree holds the tree and the rules; this is the module's side.
     * ====================================================================== */

    /** The views a folder can be shown in; the first is the default. */
    public const VIEWS = ['list', 'icons', 'columns', 'stacks'];

    /** @var ?list<array> the visible folder rows, kept by category_list() */
    private ?array $folder_rows = null;

    private ?FolderTree $visible_tree = null;

    /** The folders this reader can see, with their direct article counts, as a tree. */
    private function visible_folders(): FolderTree
    {
        if ($this->visible_tree !== null) {
            return $this->visible_tree;
        }
        if ($this->folder_rows === null) {
            $this->category_list();
        }

        return $this->visible_tree = new FolderTree($this->folder_rows ?? []);
    }

    /**
     * Every live folder of one kind, unfiltered by visibility: the tree a MOVE
     * is checked against. A shelf folder's tree is the whole shelf; a private
     * one's is its owner's private folders, since it can only go among those.
     */
    private function kind_tree(bool $private, int $owner): FolderTree
    {
        return new FolderTree($this->db->select(
            "SELECT mdsg_krepo_cats_id, parent_id, title, is_private, user_id, sort_order, is_system
               FROM mdsg_krepo_cats
              WHERE deleted = 0 AND " . ($private ? 'is_private = 1 AND user_id = :owner' : 'is_private = 0'),
            $private ? ['owner' => $owner] : []
        ) ?: []);
    }

    /**
     * Where a folder may be put: the top level, then every folder of its own
     * kind it may go inside, depth-first with depth (for an indented picker).
     * $folder may be a new one (id 0).
     *
     * @return list<array{id:int, title:string, depth:int}>
     */
    private function folder_places(array $folder): array
    {
        $private = (int) ($folder['is_private'] ?? 0) === 1;
        $tree    = $this->kind_tree($private, (int) ($folder['user_id'] ?? $this->me));
        $places  = [['id' => 0, 'title' => 'Top level', 'depth' => 0]];

        foreach ($tree->flat() as $row) {
            if ($tree->placement_problem($folder, $row) === null) {
                $places[] = ['id' => (int) $row['mdsg_krepo_cats_id'], 'title' => (string) $row['title'], 'depth' => (int) $row['depth'] + 1];
            }
        }

        return $places;
    }

    /**
     * Why $folder may not go inside the folder $parent_id (0 = the top level),
     * or null. The parent must be a live folder of the same kind.
     */
    private function placement_problem(array $folder, int $parent_id): ?string
    {
        if ($parent_id === 0) {
            return null;
        }
        $private = (int) ($folder['is_private'] ?? 0) === 1;
        $tree    = $this->kind_tree($private, (int) ($folder['user_id'] ?? $this->me));
        $parent  = $tree->get($parent_id);

        if ($parent === null) {
            return $private ? 'A private folder can only go inside your own private folders.'
                            : 'A community folder can only go inside another community folder.';
        }

        return $tree->placement_problem($folder, $parent);
    }

    /** The reader's chosen view of a folder; the first of VIEWS when none. */
    private function preferred_view(): string
    {
        if ($this->me <= 0 || !$this->db->table_exists('mdsg_krepo_prefs')) {
            return self::VIEWS[0];
        }
        $view = (string) ($this->db->select(
            'SELECT view FROM mdsg_krepo_prefs WHERE user_id = :me',
            ['me' => $this->me],
            1
        )['view'] ?? '');

        return in_array($view, self::VIEWS, true) ? $view : self::VIEWS[0];
    }

    /** Remember a view for this reader. */
    public function ajax_set_view($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return $this->json(['ok' => false, 'error' => 'Sign in to use the Knowledge Repo.']);
        }
        $view = (string) ($post['view'] ?? '');
        if (!in_array($view, self::VIEWS, true) || !$this->db->table_exists('mdsg_krepo_prefs')) {
            return $this->json(['ok' => false, 'error' => 'Not a view.']);
        }

        $this->db->insert(
            'INSERT INTO mdsg_krepo_prefs (user_id, view) VALUES (:me, :view)
             ON DUPLICATE KEY UPDATE view = :view2',
            ['me' => $this->me, 'view' => $view, 'view2' => $view]
        );

        return $this->json(['ok' => true]);
    }

    /**
     * Put a folder inside another (or at the top level), from a drag or from
     * "Move to…". The folder's manager only: a shelf folder's is an admin, a
     * private one's is its owner (can_manage_category()), and the rules are
     * FolderTree's.
     */
    public function ajax_move_folder($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return $this->json(['ok' => false, 'error' => 'Sign in to use the Knowledge Repo.']);
        }
        if (!$this->has_folders()) {
            return $this->json(['ok' => false, 'error' => 'Folders arrive with the next update.']);
        }

        $folder = $this->get_category((int) ($post['folder'] ?? 0));
        if (!$folder || !$this->can_manage_category($folder)) {
            return $this->json(['ok' => false, 'error' => 'That folder is not yours to move.']);
        }

        $parent  = (int) ($post['parent'] ?? 0);
        $problem = $this->placement_problem($folder, $parent);
        if ($problem !== null) {
            return $this->json(['ok' => false, 'error' => $problem]);
        }

        $this->db->update(
            'UPDATE mdsg_krepo_cats SET parent_id = :parent WHERE mdsg_krepo_cats_id = :id',
            ['parent' => $parent ?: null, 'id' => (int) $folder['mdsg_krepo_cats_id']]
        );

        return $this->json(['ok' => true]);
    }

    /**
     * A dropped article (3.12.1), Finder-style: dragged from inside a folder
     * onto another it MOVES — it leaves the folder it came from and is filed
     * in the new one, keeping any other folders it is in. Holding Option/Alt
     * copies instead (the script then sends no 'from'), and a drag from
     * anywhere that is not a folder (All articles, a search, Bookmarks) can
     * only add. The same two checks as the article form: may this reader
     * decide its filing (can_manage()), and may they file into — or out of —
     * that folder (category_fileable_sql()).
     */
    public function ajax_file_article($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return $this->json(['ok' => false, 'error' => 'Sign in to use the Knowledge Repo.']);
        }

        $article = $this->get_article((int) ($post['article'] ?? 0));
        if (!$article || !$this->can_manage($article)) {
            return $this->json(['ok' => false, 'error' => 'Only the author can file this article.']);
        }

        return $this->json($this->file_article((int) $article['mdsg_krepo_id'], (int) ($post['folder'] ?? 0), (int) ($post['from'] ?? 0)));
    }

    /**
     * File an article in $to and, when $from is a folder it may leave, take it
     * out of $from: a move. The caller has already decided this reader may
     * manage the article.
     *
     * @return array{ok: bool, moved?: bool, error?: string, note?: string}
     */
    private function file_article(int $article, int $to, int $from = 0): array
    {
        if (!$this->may_file_in($to)) {
            return ['ok' => false, 'error' => 'You cannot file articles in that folder.'];
        }
        if ($from === $to) {
            return ['ok' => true, 'moved' => false];
        }

        $this->db->insert(
            'INSERT IGNORE INTO mdsg_krepo_cats_lu (mdsg_krepo_id, mdsg_krepo_cats_id) VALUES (:id, :cat)',
            ['id' => $article, 'cat' => $to]
        );

        if ($from <= 0) {
            return ['ok' => true, 'moved' => false];
        }
        if (!$this->may_file_in($from)) {
            return ['ok' => true, 'moved' => false,
                    'note' => 'Added to the new folder. It stays where it was too: you cannot take articles out of that one.'];
        }

        $this->db->delete(
            'DELETE FROM mdsg_krepo_cats_lu WHERE mdsg_krepo_id = :id AND mdsg_krepo_cats_id = :cat',
            ['id' => $article, 'cat' => $from]
        );

        return ['ok' => true, 'moved' => true];
    }

    /** Whether the signed-in author may file an article into this folder. */
    private function may_file_in(int $folder): bool
    {
        [$fileable, $params] = $this->category_fileable_sql('c');

        return $folder > 0 && (int) ($this->db->select(
            "SELECT COUNT(*) AS c FROM mdsg_krepo_cats c WHERE c.mdsg_krepo_cats_id = :folder AND c.deleted = 0 AND {$fileable}",
            ['folder' => $folder] + $params,
            1
        )['c'] ?? 0) > 0;
    }

    /** May this reader make a folder inside $parent (a folder row)? Its owner if private, an admin if shelf. */
    private function may_add_folder_in(array $parent): bool
    {
        if (!$this->has_folders() || !empty($parent['is_system'])) {
            return false;
        }

        return (int) !empty($parent['is_private'])
            ? (int) ($parent['user_id'] ?? 0) === $this->me
            : $this->is_admin;
    }

    /**
     * "New folder", where the reader is (3.12.1): inside the folder they are in
     * ($post['parent']), or at the top level (parent 0), where kind=shelf is
     * an admin's choice and everyone else's is a private folder of their own.
     * Answers the new folder's address, so the page can open it.
     */
    public function ajax_new_folder($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return $this->json(['ok' => false, 'error' => 'Sign in to use the Knowledge Repo.']);
        }
        if (!$this->has_folders()) {
            return $this->json(['ok' => false, 'error' => 'Folders arrive with the next update.']);
        }

        $title = trim((string) ($post['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 200) {
            return $this->json(['ok' => false, 'error' => 'Give the folder a name (up to 200 characters).']);
        }

        $parent_id = (int) ($post['parent'] ?? 0);
        if ($parent_id) {
            $parent = $this->get_category($parent_id);
            if (!$parent || !$this->may_add_folder_in($parent)) {
                return $this->json(['ok' => false, 'error' => 'You cannot make folders inside that one.']);
            }
            $private = (int) !empty($parent['is_private']) === 1;
        } else {
            $private = !($this->is_admin && ($post['kind'] ?? '') === 'shelf');
            if ($private && !$this->has_sharing()) {
                return $this->json(['ok' => false, 'error' => 'Private folders arrive with the next update.']);
            }
        }

        $folder  = ['mdsg_krepo_cats_id' => 0, 'is_private' => (int) $private, 'user_id' => $private ? $this->me : null];
        $problem = $this->placement_problem($folder, $parent_id);
        if ($problem !== null) {
            return $this->json(['ok' => false, 'error' => $problem]);
        }

        $id = (int) ($private
            ? $this->db->insert(
                'INSERT INTO mdsg_krepo_cats (title, user_id, is_private, parent_id) VALUES (:title, :me, 1, :parent)',
                ['title' => $title, 'me' => $this->me, 'parent' => $parent_id ?: null],
                1
            )
            : $this->db->insert(
                'INSERT INTO mdsg_krepo_cats (title, parent_id) VALUES (:title, :parent)',
                ['title' => $title, 'parent' => $parent_id ?: null],
                1
            ));

        return $this->json($id > 0
            ? ['ok' => true, 'url' => $this->links['index'] . '?cat=' . $id]
            : ['ok' => false, 'error' => 'The folder could not be made.']);
    }

    /** A folder's own rows, for opening it in place in List (▶). */
    public function ajax_folder_rows($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return '';
        }

        $id   = (int) ($post['folder'] ?? 0);
        $tree = $this->visible_folders();
        if (!$tree->has($id)) {
            return '';
        }

        return Templater::fill_template($this->module_path . '/assets/templates/content-folder-rows.twig', null, [
            'links'      => $this->links,
            'depth'      => max(1, (int) ($post['depth'] ?? 1)),
            'subfolders' => $this->subfolder_cards($tree, $id),
            'rows'       => $this->folder_articles($id, 50),
        ]);
    }

    /** The articles filed directly in a folder, newest first: for in-place opening and stacks. */
    private function folder_articles(int $folder, int $limit, bool $excerpt = false): array
    {
        [$visible, $params] = $this->visibility_sql();
        $personal = $this->is_system_category($folder);

        $rows = $this->db->select(
            "SELECT k.mdsg_krepo_id, k.title, k.is_private, k.user_id, k.date_added, k.date_modified,
                    u.user_first, u.user_last, " . self::TOUCHED_SQL . " AS touched
                    " . ($excerpt && $this->has_search_text() ? ', LEFT(k.content_text, 240) AS excerpt' : '') . "
                    " . $this->import_select() . "
               FROM mdsg_krepo k
               JOIN mdsg_krepo_cats_lu lu ON lu.mdsg_krepo_id = k.mdsg_krepo_id AND lu.mdsg_krepo_cats_id = :folder
               LEFT JOIN users u ON u.user_id = k.user_id
              WHERE {$visible}" . ($personal ? ' AND k.user_id = :personal_me' : '') . "
              ORDER BY k.title, k.mdsg_krepo_id
              LIMIT " . (int) $limit,
            ['folder' => $folder] + $params + ($personal ? ['personal_me' => $this->me] : [])
        ) ?: [];

        foreach ($rows as &$row) {
            $row['author'] = trim(($row['user_first'] ?? '') . ' ' . ($row['user_last'] ?? '')) ?: 'Unknown';
        }
        unset($row);

        return $rows;
    }

    /**
     * A folder's subfolders as the views show them: count of what is inside
     * (folders + articles) and, for stacks, the first three article titles.
     */
    private function subfolder_cards(FolderTree $tree, int $parent, bool $peek = false): array
    {
        $out = [];
        foreach ($tree->children($parent ?: null) as $kid) {
            $id = (int) $kid['mdsg_krepo_cats_id'];
            $kid['subfolder_count'] = count($tree->children($id));
            $kid['item_count']      = (int) ($kid['article_count'] ?? 0) + $kid['subfolder_count'];
            $kid['subfolder_names'] = array_column($tree->children($id), 'title');
            $kid['peek']            = $peek ? array_column($this->folder_articles($id, 3), 'title') : [];
            $out[] = $kid;
        }

        return $out;
    }

    private function json(array $answer): string
    {
        return (string) json_encode($answer, JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /* =========================================================================
     * REVISIONS (3.11.0)
     *
     * mdsg_krepo holds the current version; mdsg_krepo_revisions holds every
     * version, append-only, and mdsg_krepo.current_revision says which one
     * the article shows. A save that changes the title, the text or the
     * Secret Field appends one and points at it. Restoring adds NOTHING: it
     * copies an old one back and moves the pointer, so every version after it
     * stays in the list and restoring one of those is the roll forward. Only
     * an edit makes a new revision.
     *
     * Editors only: anyone who may change the words (can_edit()) may see what
     * they used to be and put them back. Readers see the current version, so
     * text taken out of an article for a reason stays out of their sight.
     * ====================================================================== */

    /** The sidebar's removed articles, for their author or a shelf admin. */
    private const REMOVED_CAT = 'removed';

    /** The reader's own imports not checked yet (3.14.0). */
    private const IMPORTED_CAT = 'imported';

    private const REVISIONS_PER_PAGE = 25;

    /** Is the 3.11.0 schema here? Until it is, history is neither shown nor written. */
    private function has_revisions(): bool
    {
        return $this->has_column('revision_no', 'mdsg_krepo_revisions')
            && $this->has_column('current_revision');
    }

    /**
     * Point the article at a revision. date_modified is pinned: the pointer is
     * bookkeeping, and the save or restore that moved it has already stamped
     * the date if the words changed.
     */
    private function point_at_revision(int $id, int $revision_no): void
    {
        $this->db->update(
            "UPDATE mdsg_krepo SET current_revision = :no, date_modified = date_modified WHERE mdsg_krepo_id = :id",
            ['no' => $revision_no, 'id' => $id]
        );
    }

    /**
     * Give an article its first revision if it has none, copied from how it
     * stands. The migration does this for every article; this covers one
     * written between the deploy and Run Updates, so its pre-edit text is not
     * lost to the first save.
     */
    private function seed_revision(int $id): void
    {
        $secret = $this->has_column('secret_field') ? 'k.secret_field' : 'NULL';

        $this->db->insert(
            "INSERT INTO mdsg_krepo_revisions
                    (mdsg_krepo_id, revision_no, title, content, secret_field, user_id, date_saved, is_baseline)
             SELECT k.mdsg_krepo_id, 1, k.title, k.content, {$secret}, k.user_id,
                    COALESCE(k.date_modified, k.date_added, NOW()), 1
               FROM mdsg_krepo k
              WHERE k.mdsg_krepo_id = :id
                AND NOT EXISTS (SELECT 1 FROM mdsg_krepo_revisions r WHERE r.mdsg_krepo_id = k.mdsg_krepo_id)",
            ['id' => $id]
        );

        $this->db->update(
            "UPDATE mdsg_krepo SET current_revision = 1, date_modified = date_modified
              WHERE mdsg_krepo_id = :id AND current_revision IS NULL",
            ['id' => $id]
        );
    }

    /**
     * Append the article as it now stands and point at it. Read back from
     * mdsg_krepo rather than built from the form, so the revision is exactly
     * what was saved — the secret as its ciphertext, whatever
     * secret_to_write() decided.
     *
     * Called for an EDIT only (and a new article's first save). A restore
     * moves the pointer and adds nothing. An edit made while an older revision
     * is current says so in based_on, so the list can show what it grew from.
     *
     * The number is the next one for this article, worked out in the same
     * statement; the unique key turns a simultaneous save into a failed insert
     * rather than two revisions with one number, so it is tried once more.
     */
    private function record_revision(int $id): void
    {
        if (!$id || !$this->has_revisions()) {
            return;
        }

        $newest  = $this->newest_revision_no($id);
        $current = $this->current_revision_no($id);
        $secret  = $this->has_column('secret_field') ? 'k.secret_field' : 'NULL';

        $sql = "INSERT INTO mdsg_krepo_revisions
                       (mdsg_krepo_id, revision_no, title, content, secret_field, user_id, based_on)
                SELECT k.mdsg_krepo_id,
                       (SELECT COALESCE(MAX(r.revision_no), 0) + 1 FROM mdsg_krepo_revisions r WHERE r.mdsg_krepo_id = :rid),
                       k.title, k.content, {$secret}, :user, :based_on
                  FROM mdsg_krepo k
                 WHERE k.mdsg_krepo_id = :id";
        $params = [
            'rid'      => $id,
            'user'     => $this->me,
            'based_on' => $current && $current !== $newest ? $current : null,
            'id'       => $id,
        ];

        if (!$this->db->insert($sql, $params)) {
            $this->db->insert($sql, $params);
        }

        $this->point_at_revision($id, $this->newest_revision_no($id));
    }

    /** The highest revision number this article has, or 0. */
    private function newest_revision_no(int $id): int
    {
        return (int) ($this->db->select(
            "SELECT MAX(revision_no) AS n FROM mdsg_krepo_revisions WHERE mdsg_krepo_id = :id",
            ['id' => $id],
            1
        )['n'] ?? 0);
    }

    /**
     * The revision the article shows: its pointer, or its newest revision for
     * an article whose pointer was never set. 0 with no history at all.
     */
    private function current_revision_no(int $id): int
    {
        $row = $this->db->select(
            "SELECT k.current_revision,
                    (SELECT MAX(r.revision_no) FROM mdsg_krepo_revisions r WHERE r.mdsg_krepo_id = k.mdsg_krepo_id) AS newest
               FROM mdsg_krepo k WHERE k.mdsg_krepo_id = :id",
            ['id' => $id],
            1
        );

        return (int) ($row['current_revision'] ?? 0) ?: (int) ($row['newest'] ?? 0);
    }

    /** One revision, with who saved it, or []. */
    private function get_revision(int $id, int $revision_no): array
    {
        $row = $this->db->select(
            "SELECT r.*, u.user_first, u.user_last
               FROM mdsg_krepo_revisions r
               LEFT JOIN users u ON u.user_id = r.user_id
              WHERE r.mdsg_krepo_id = :id AND r.revision_no = :no",
            ['id' => $id, 'no' => $revision_no],
            1
        );

        if (!isset($row['mdsg_krepo_revisions_id'])) {
            return [];
        }

        //an old revision is shown in place of the article and can be restored
        //over it, so it is cleaned exactly as get_article() cleans the article
        $row['content'] = SafeHtml::rich((string) ($row['content'] ?? ''));

        return $row;
    }

    /** The revision panel's list, declared once for the page load and its pager. */
    private function revision_list(): ListView
    {
        return new ListView(
            __CLASS__,
            'ajax_revisions',
            'krepo_revisions',
            ['saved' => 'Saved'],
            'saved',
            'desc',
            self::REVISIONS_PER_PAGE,
            'revisions'
        );
    }

    /**
     * The revision list as HTML, newest first, paged — a busy article collects
     * hundreds. $viewing is the revision on screen, so the list can mark it.
     */
    private function revisions_html(int $id, array $src, int $viewing = 0): string
    {
        $list    = $this->revision_list();
        $current = $this->current_revision_no($id);
        $state   = $list->state($src, $current > 0 ? (int) ($this->db->select(
            "SELECT COUNT(*) AS c FROM mdsg_krepo_revisions WHERE mdsg_krepo_id = :id",
            ['id' => $id],
            1
        )['c'] ?? 0) : 0);

        $rows = $state['total'] === 0 ? [] : ($this->db->select(
            "SELECT r.revision_no, r.date_saved, r.based_on, r.is_baseline, r.title,
                    u.user_first, u.user_last
               FROM mdsg_krepo_revisions r
               LEFT JOIN users u ON u.user_id = r.user_id
              WHERE r.mdsg_krepo_id = :id
              ORDER BY r.revision_no DESC
              LIMIT {$state['limit']} OFFSET {$state['offset']}",
            ['id' => $id]
        ) ?: []);

        foreach ($rows as &$row) {
            $row['who']        = trim(($row['user_first'] ?? '') . ' ' . ($row['user_last'] ?? '')) ?: 'Unknown';
            $row['is_current'] = (int) $row['revision_no'] === $current;
            //no ?revision= on the current one: it IS the article
            $row['href']       = $this->links['article'] . '/' . $id
                               . ($row['is_current'] ? '' : '?revision=' . (int) $row['revision_no']);
            $row['is_viewing'] = $viewing
                ? (int) $row['revision_no'] === $viewing
                : $row['is_current'];
        }
        unset($row);

        return Templater::fill_template($this->module_path . '/assets/templates/content-revisions.twig', null, [
            'rows'  => $rows,
            //the pager posts the article and the revision on screen back
            'list'  => $list->controls($state, ['id' => (string) $id, 'viewing' => (string) $viewing]),
            'total' => $state['total'],
        ]);
    }

    /**
     * The revision list's pager. Reached through PostRouter by name, so it asks
     * the same question the article page does before it shows the list.
     */
    public function ajax_revisions($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return $this->login_prompt();
        }

        $id      = (int) ($post['id'] ?? 0);
        $article = $this->get_article($id);

        if (!$article || !$this->can_edit($article) || !$this->has_revisions()) {
            return '';
        }

        return $this->revisions_html($id, (array) $post, (int) ($post['viewing'] ?? 0));
    }

    /**
     * Make another revision the current one.
     *
     * Its title, text and Secret Field are copied back into the article and the
     * article's pointer moves to it. No revision is added — the restored text
     * already IS a revision — and none is removed, so every one after it stays
     * in the list and restoring one of those is the roll forward. The next
     * EDIT is what makes a new revision.
     *
     * Privacy, sharing, filing, tags and author are not part of a revision, so
     * a restore never changes who can read the article.
     */
    public function restore_revision($get = [], $post = []): bool
    {
        if (!$this->signed_in()) {
            return $this->refuse_signed_out();
        }

        $id      = (int) ($post['mdsg_krepo_id'] ?? 0);
        $no      = (int) ($post['revision_no'] ?? 0);
        $article = $this->get_article($id);

        if (!$article || !$this->can_edit($article) || !$this->has_revisions()) {
            $this->core->set_message_error('That article is not yours to change.');
            header('Location: ' . $this->links['index']);

            return false;
        }

        $revision = $this->get_revision($id, $no);
        $back     = $this->links['article'] . '/' . $id;

        if (!$revision) {
            $this->core->post_save_action(null, 'That revision could not be found.', $back);

            return false;
        }

        if ($no === $this->current_revision_no($id)) {
            $this->core->post_save_action('That is already the current version.', null, $back);

            return true;
        }

        $set    = 'title = :title, content = :content, current_revision = :no';
        $params = ['title' => $revision['title'], 'content' => $revision['content'], 'no' => $no, 'id' => $id];

        if ($this->has_search_text()) {
            $set .= ', content_text = :content_text';
            $params['content_text'] = self::content_to_text((string) $revision['content']);
        }

        if ($this->has_column('secret_field')) {
            $set .= ', secret_field = :secret_field';
            $params['secret_field'] = $revision['secret_field'];
        }

        if (!$this->db->update("UPDATE mdsg_krepo SET {$set} WHERE mdsg_krepo_id = :id", $params)) {
            $this->core->post_save_action(null, 'The revision could not be restored.', $back);

            return false;
        }

        $this->core->post_save_action(
            'Revision ' . $no . ' is the current version again. Every other version is still in the list.',
            null,
            $back
        );

        return true;
    }

    /**
     * Bring a removed article back onto the shelf, with its history, tags,
     * filing and sharing as they were. Same permission as removing it.
     */
    public function undelete_article($id): bool
    {
        if (!$this->signed_in()) {
            return $this->refuse_signed_out();
        }

        $id  = (int) $id;
        $row = $this->db->select(
            "SELECT mdsg_krepo_id, title, user_id, is_private FROM mdsg_krepo WHERE mdsg_krepo_id = :id AND deleted = 1",
            ['id' => $id],
            1
        );

        if (!isset($row['mdsg_krepo_id']) || !$this->can_manage($row)) {
            $this->core->post_save_action(null, 'That article is not yours to bring back.', $this->links['index']);

            return false;
        }

        //Pinned, like a reassignment: bringing an article back is not a
        //revision of it, and ON UPDATE would say it had been rewritten today
        $done = $this->db->update(
            "UPDATE mdsg_krepo SET deleted = 0, date_modified = date_modified WHERE mdsg_krepo_id = :id",
            ['id' => $id]
        );

        if ($done) {
            $this->stamp_if_public($id);
        }

        $this->core->post_save_action(
            $done ? '"' . $row['title'] . '" is back in Community.' : null,
            $done ? null : 'The article could not be brought back.',
            $done ? $this->links['article'] . '/' . $id : $this->links['index'] . '?cat=' . self::REMOVED_CAT
        );

        return (bool) $done;
    }

    /**
     * Which removed articles this reader could bring back, as SQL: their own,
     * and — for a shelf admin — anyone's public one. The same line as
     * can_manage(), because bringing one back is managing it.
     *
     * @return array{0:string,1:array}
     */
    private function removed_sql(string $alias = 'k'): array
    {
        $sql    = "{$alias}.deleted = 1 AND ({$alias}.user_id = :rm_me";
        $params = ['rm_me' => $this->me];

        if ($this->is_admin) {
            $sql .= " OR {$alias}.is_private = 0";
        }

        return [$sql . ')', $params];
    }

    /* =========================================================================
     * TAGS (core's estuaries\Tags, on mdsg_krepo — 3.10.0)
     * ====================================================================== */

    /** Built on first use, so a page that shows no tags never reads the module configs. */
    private function tags(): Tags
    {
        return $this->tags ??= Tags::for($this->core);
    }

    /**
     * Are core's tag tables there? They arrive with core 2.62.0's Run Updates,
     * which can trail this module's deploy. Until then nothing about tags is
     * shown or saved, rather than every shelf query naming a missing table.
     */
    private function tags_available(): bool
    {
        return $this->tags()->available() && $this->tags()->is_taggable(self::TAG_TABLE);
    }

    /** @var array<string,?array> slug => tag, per request */
    private array $tag_filters = [];

    /**
     * The tag the shelf is filtered by, from ?tag= or a live control's post,
     * or null. An unknown slug is no filter rather than an empty shelf — a link
     * to a tag an admin has since deleted should still open the repo.
     */
    private function tag_filter(array $src): ?array
    {
        $slug = Tags::slug((string) ($src['tag'] ?? ''));

        if ($slug === '' || !$this->tags_available()) {
            return null;
        }

        return array_key_exists($slug, $this->tag_filters)
            ? $this->tag_filters[$slug]
            : ($this->tag_filters[$slug] = $this->tags()->find($slug));
    }

    /**
     * The shelf's tag list: every tag on an article this reader can see, with
     * how many. Counted inside visibility_sql(), so a tag only ever on private
     * articles somebody else wrote does not appear at all — its name alone
     * could say more than its author meant to.
     *
     * @return array<int,array{slug:string,name:string,article_count:int,selected:bool}>
     */
    private function tag_list(string $selected = ''): array
    {
        if (!$this->tags_available()) {
            return [];
        }

        [$visible, $params] = $this->visibility_sql();
        [$join, $tag_params] = $this->tags()->join_sql(self::TAG_TABLE, 'k.mdsg_krepo_id', 'tg');

        $out = [];
        foreach ($this->db->select(
            "SELECT tg.slug, tg.name, COUNT(DISTINCT k.mdsg_krepo_id) AS article_count
               FROM mdsg_krepo k {$join}
              WHERE {$visible}
              GROUP BY tg.core_tags_id, tg.slug, tg.name
              ORDER BY tg.name",
            $params + $tag_params
        ) ?: [] as $row) {
            $out[] = [
                'slug'          => (string) $row['slug'],
                'name'          => (string) $row['name'],
                'article_count' => (int) $row['article_count'],
                'selected'      => (string) $row['slug'] === $selected,
            ];
        }

        return $out;
    }

    /**
     * The article form's tag field: the whole vocabulary to pick from, and any
     * new name typed becomes a tag on save. Empty until core's tables exist.
     *
     * @param array<int,array{name:string}> $current
     */
    private function tag_field(array $current): string
    {
        if (!$this->tags_available()) {
            return '';
        }

        return $this->tag_input(
            'Tags',
            'tags',
            array_column($this->tags()->vocabulary(), 'name'),
            array_column($current, 'name'),
            'krepo_tags',
            'Pick existing tags or type a new one and press Enter. Tags are shared across the site, '
            . 'so reuse one that fits rather than making a near-copy.'
        );
    }

    /** Is this a module-managed category (the personal one)? */
    private function is_system_category(int $cat_id): bool
    {

        $row = $this->db->select(
            "SELECT is_system FROM mdsg_krepo_cats WHERE mdsg_krepo_cats_id = :id",
            ['id' => $cat_id],
            1
        );

        return !empty($row['is_system']);
    }

    /* =========================================================================
     * SHARING (3.5.0)
     *
     * One table, mdsg_krepo_shares, for both kinds of target. The form posts
     * four lists — people and roles, each read or edit — and save_shares()
     * makes the rows match them.
     * ====================================================================== */

    /** The four posted lists, as [field name, grantee type, can_edit]. */
    private const SHARE_FIELDS = [
        ['share_read_users', 'user', 0],
        ['share_edit_users', 'user', 1],
        ['share_read_roles', 'role', 0],
        ['share_edit_roles', 'role', 1],
    ];

    /**
     * The current grants on a target, with a display name for each.
     *
     * @return array<int, array{grantee_type: string, grantee_id: int, can_edit: int, name: string}>
     */
    private function get_shares(string $type, int $id): array
    {

        if (!$id || !$this->has_sharing()) {
            return [];
        }

        $rows = $this->db->select(
            "SELECT s.grantee_type, s.grantee_id, s.can_edit,
                    CASE s.grantee_type
                        WHEN 'user' THEN TRIM(CONCAT_WS(' ', u.user_first, u.user_last))
                        ELSE r.role_name
                    END AS name,
                    ur.user_email AS email
               FROM mdsg_krepo_shares s
               LEFT JOIN users u      ON s.grantee_type = 'user' AND u.user_id = s.grantee_id
               LEFT JOIN user_registry ur ON s.grantee_type = 'user' AND ur.user_id = s.grantee_id
               LEFT JOIN user_roles r ON s.grantee_type = 'role' AND r.user_roles_id = s.grantee_id
              WHERE s.target_type = :t AND s.target_id = :id
              ORDER BY s.grantee_type DESC, name",
            ['t' => $type, 'id' => $id]
        ) ?: [];

        foreach ($rows as &$row) {
            $row['grantee_id'] = (int) $row['grantee_id'];
            $row['can_edit']   = (int) $row['can_edit'];
            $row['name']       = (string) ($row['name'] ?? '') !== ''
                ? (string) $row['name']
                : ucfirst($row['grantee_type']) . ' ' . $row['grantee_id'];
        }

        return $rows;
    }

    /**
     * The four lists from a POST, validated: real, undeleted users other than
     * the owner, and real, undeleted roles. Somebody on both a read and an
     * edit list gets edit.
     *
     * @return array<string, int> "user:5" / "role:24" => can_edit
     */
    private function wanted_shares(array $post, int $owner): array
    {

        $ids = ['user' => [], 'role' => []];

        foreach (self::SHARE_FIELDS as [$field, $type]) {
            foreach ((array) ($post[$field] ?? []) as $id) {
                if ((int) $id > 0) {
                    $ids[$type][(int) $id] = true;
                }
            }
        }

        $real = ['user' => [], 'role' => []];

        foreach (['user' => ['user_registry', 'user_id'], 'role' => ['user_roles', 'user_roles_id']] as $type => [$table, $col]) {

            if (!$ids[$type]) {
                continue;
            }

            $holders = [];
            $params  = [];

            foreach (array_keys($ids[$type]) as $i => $id) {
                $holders[] = ':id' . $i;
                $params['id' . $i] = $id;
            }

            //$table and $col come from the literal map above, never a request
            $found = $this->db->select(
                "SELECT {$col} AS id FROM {$table} WHERE deleted = 0 AND {$col} IN (" . implode(', ', $holders) . ')',
                $params
            ) ?: [];

            foreach ($found as $row) {
                $real[$type][(int) $row['id']] = true;
            }
        }

        //the owner reads it already, and a row naming them would only show up
        //in the sharing list as though it meant something
        unset($real['user'][$owner]);

        $wanted = [];

        foreach (self::SHARE_FIELDS as [$field, $type, $edit]) {
            foreach ((array) ($post[$field] ?? []) as $id) {
                $id = (int) $id;

                if (isset($real[$type][$id])) {
                    $key = $type . ':' . $id;
                    $wanted[$key] = max($wanted[$key] ?? 0, $edit);
                }
            }
        }

        return $wanted;
    }

    /**
     * Make a target's grants match a POST.
     *
     * @return int[] the users who can now read it and could not before, to
     *               be told. Roles are not notified: a role can be most of
     *               the staff, and a notice to everyone is noise.
     */
    private function save_shares(string $type, int $id, array $post, int $owner): array
    {
        return $this->apply_shares($type, $id, $post, $owner)['users'];
    }

    /**
     * save_shares(), answering the roles newly added as well as the users, for
     * the Share dialog, which tells a new role's members too (3.15.0).
     *
     * @return array{users: int[], roles: int[]}
     */
    private function apply_shares(string $type, int $id, array $post, int $owner): array
    {

        if (!$id || !$this->has_sharing()) {
            return ['users' => [], 'roles' => []];
        }

        $wanted   = $this->wanted_shares($post, $owner);
        $existing = [];

        foreach ($this->get_shares($type, $id) as $row) {
            $existing[$row['grantee_type'] . ':' . $row['grantee_id']] = $row['can_edit'];
        }

        $added = ['users' => [], 'roles' => []];

        foreach ($existing as $key => $edit) {
            if (!array_key_exists($key, $wanted)) {
                [$g_type, $g_id] = explode(':', $key);
                $this->db->delete(
                    "DELETE FROM mdsg_krepo_shares
                      WHERE target_type = :t AND target_id = :id AND grantee_type = :gt AND grantee_id = :gid",
                    ['t' => $type, 'id' => $id, 'gt' => $g_type, 'gid' => (int) $g_id]
                );
            }
        }

        foreach ($wanted as $key => $edit) {
            [$g_type, $g_id] = explode(':', $key);

            if (!array_key_exists($key, $existing)) {
                $this->db->insert(
                    "INSERT INTO mdsg_krepo_shares (target_type, target_id, grantee_type, grantee_id, can_edit, added_by)
                     VALUES (:t, :id, :gt, :gid, :e, :by)",
                    ['t' => $type, 'id' => $id, 'gt' => $g_type, 'gid' => (int) $g_id, 'e' => $edit, 'by' => $this->me]
                );

                $added[$g_type === 'user' ? 'users' : 'roles'][] = (int) $g_id;
            } elseif ((int) $existing[$key] !== $edit) {
                $this->db->update(
                    "UPDATE mdsg_krepo_shares SET can_edit = :e
                      WHERE target_type = :t AND target_id = :id AND grantee_type = :gt AND grantee_id = :gid",
                    ['e' => $edit, 't' => $type, 'id' => $id, 'gt' => $g_type, 'gid' => (int) $g_id]
                );
            }
        }

        return $added;
    }

    /** Remove every grant on a target. */
    private function clear_shares(string $type, int $id): void
    {

        if ($id && $this->has_sharing()) {
            $this->db->delete(
                "DELETE FROM mdsg_krepo_shares WHERE target_type = :t AND target_id = :id",
                ['t' => $type, 'id' => $id]
            );
        }
    }

    /**
     * Who a share can be given to: active, undeleted accounts other than the
     * owner, user id => name. Names are as typed: escape them before they go
     * through select_drop(), which prints option text raw.
     *
     * @return array<int, string>
     */
    private function share_people_options(int $owner): array
    {
        $users = [];

        foreach ($this->db->select(
            "SELECT r.user_id, TRIM(CONCAT_WS(' ', u.user_first, u.user_last)) AS name
               FROM user_registry r
               LEFT JOIN users u ON u.user_id = r.user_id
              WHERE r.deleted = 0 AND r.active = 1 AND r.user_id <> :owner
              ORDER BY u.user_first, u.user_last",
            ['owner' => $owner]
        ) ?: [] as $row) {
            $users[(int) $row['user_id']] = (string) $row['name'] !== '' ? (string) $row['name'] : 'User ' . $row['user_id'];
        }

        return $users;
    }

    /**
     * Every undeleted role, role id => name, unescaped as share_people_options().
     *
     * @return array<int, string>
     */
    private function share_role_options(): array
    {
        $roles = [];

        foreach ($this->db->select(
            "SELECT user_roles_id, role_name FROM user_roles WHERE deleted = 0 ORDER BY role_name"
        ) ?: [] as $row) {
            $roles[(int) $row['user_roles_id']] = (string) $row['role_name'];
        }

        return $roles;
    }

    /**
     * Tell the people newly given an article or a category.
     *
     * Only on a real change: save_shares() returns just the users added by
     * THIS save, so re-saving an article does not notify everyone again.
     */
    private function notify_new_grantees(string $type, int $id, string $title, array $user_ids, string $note = ''): void
    {

        if (!$user_ids) {
            return;
        }

        $me_name = $this->sharer_name();

        [$what, $url] = $type === 'article'
            ? ['the private article', $this->absolute_url('/article/' . $id)]
            : ['the private Knowledge Repo folder', $this->absolute_url('/?cat=' . $id)];

        (new CoreNotifications($this->core, $this->get, $this->post, $this->session))->add_notification(
            $this->me,
            'Shared with you in the Knowledge Repo',
            htmlspecialchars($me_name) . ' has shared ' . $what . ' "' . htmlspecialchars($title) . '" with you.'
                . ($note !== '' ? '<br><br>' . nl2br(htmlspecialchars($note)) : ''),
            $user_ids,
            $url,
            $type === 'article' ? 'Read the article' : 'Open the folder',
            'krepo_grant_' . $type . '_' . $id . '_' . date('YmdHis')
        );
    }

    /**
     * fn(int $author_id, int $id, string $title, bool $handed): void, telling
     * the person an article was written for, or handed to, them. Tests replace
     * it; null means a notification and an email from the writer (3.15.0; the
     * $handed flag for an existing article's handover is 3.16.0).
     */
    private ?\Closure $author_notifier = null;

    /**
     * Tell somebody an article is theirs: "<writer> wrote "<title>" for you"
     * for a brand-new article, or "<writer> handed "<title>" to you" when an
     * existing one changed hands — in-site and by email. Never the writer.
     */
    private function tell_the_author(int $id, string $title, int $author, bool $handed = false): void
    {
        if ($id <= 0 || $author <= 0 || $author === $this->me) {
            return;
        }

        if ($this->author_notifier) {
            ($this->author_notifier)($author, $id, $title, $handed);

            return;
        }

        $writer = $this->sharer_name();
        $url    = $this->absolute_url('/article/' . $id);
        $verb   = $handed ? 'handed' : 'wrote';
        $prep   = $handed ? 'to' : 'for';

        (new CoreNotifications($this->core, $this->get, $this->post, $this->session))->add_notification(
            $this->me,
            $handed ? 'Handed to you in the Knowledge Repo' : 'Written for you in the Knowledge Repo',
            htmlspecialchars($writer) . ' ' . $verb . ' “' . htmlspecialchars($title) . '” ' . $prep . ' you in the Knowledge Repo.',
            [$author],
            $url,
            'Read the article',
            ($handed ? 'krepo_handed_' : 'krepo_author_') . $id . '_' . date('YmdHis')
        );

        $who      = $this->userObj->get_user($author);
        $who      = is_array($who) ? $who : [];
        $to_email = trim((string) ($who['user_email'] ?? ''));

        if ($to_email === '') {
            return;
        }

        $site_name = $this->core->site['site_name'] ?? 'the intranet';

        $body = Templater::fill_template(
            $this->module_path . '/assets/templates/' . ($handed ? 'email-handed-to-you.twig' : 'email-written-for-you.twig'),
            null,
            [
                'to_first'  => $who['user_first'] ?? '',
                'from_name' => $writer,
                'title'     => $title,
                'site_name' => $site_name,
                'url'       => $url,
            ]
        );

        //the mail is a courtesy: the article is theirs whether or not it sends
        Mailer::sendamail2($to_email, ($handed ? 'Handed to you: ' : 'Written for you: ') . $title, $body, $site_name);
    }

    /** The sharer's name as notifications and emails give it. */
    private function sharer_name(): string
    {
        return trim(
            ($this->core->session['user']['user_first'] ?? '') . ' ' .
            ($this->core->session['user']['user_last'] ?? '')
        ) ?: 'Somebody';
    }

    /**
     * core_settings key for "Your organization's name" (sharedoutside's
     * settings box, Kevin 2026-12-01): blank means fall back to the site's
     * own name. No dot — Settings::set() only accepts [a-z0-9_].
     */
    public const ORG_NAME_SETTING = 'knowledgerepo_org_name';

    /** Longest "Your organization's name" a save keeps; plain text. */
    private const ORG_NAME_MAX = 120;

    /**
     * What this site's sharing wording calls it — never MDSG. An admin's own
     * setting wins; failing that, the site's own name; failing that, "this
     * site". Was site_name() before the setting existed (3.18.3).
     */
    private function org_name(): string
    {
        $set = trim((string) (Settings::get($this->core, self::ORG_NAME_SETTING) ?? ''));
        if ($set !== '') {
            return $set;
        }

        $name = trim((string) ($this->core->site['site_name'] ?? ''));

        return $name !== '' ? $name : 'this site';
    }

    /* =========================================================================
     * THE SHARE DIALOG (3.15.0)
     *
     * One modal for who may read an article or a private folder, replacing the
     * share fields in the edit forms. It changes nothing about the rules: only
     * whoever can_manage() the article / can_manage_category() the folder opens
     * or saves it, making an article readable by everyone deletes its grants,
     * and a folder never changes between private and shelf.
     * ====================================================================== */

    /**
     * fn(string $type, int $id, string $title, int[] $notify_ids, int[] $email_ids, string $note): void,
     * telling the people a dialog save newly added. Tests replace it; null means
     * notify_new_grantees() to every one of $notify_ids and email_the_share()
     * to each of $email_ids (the people added by name, articles only).
     */
    private ?\Closure $share_notifier = null;

    /**
     * The dialog's posted rows, grant["user:12"] => "viewer" | "editor", as the
     * four SHARE_FIELDS lists save_shares() reads. Anything else is dropped:
     * a key that is not user:/role: and a positive id, a level that is not one
     * of the two. A row taken out of the dialog posts nothing, so its grant goes.
     *
     * @return array<string, int[]>
     */
    private static function grants_to_share_post(array $grants): array
    {
        $out = [];

        foreach ($grants as $key => $level) {
            if (!is_string($key) || !preg_match('/^(user|role):([1-9][0-9]*)$/', $key, $m)) {
                continue;
            }
            if ($level !== 'viewer' && $level !== 'editor') {
                continue;
            }
            foreach (self::SHARE_FIELDS as [$field, $type, $edit]) {
                if ($type === $m[1] && $edit === ($level === 'editor' ? 1 : 0)) {
                    $out[$field][] = (int) $m[2];
                }
            }
        }

        return $out;
    }

    /** The one line the dialog answers anyone it will not open for. */
    private static function share_refusal(string $why): string
    {
        return '<p class="krepo-share-refused">' . htmlspecialchars($why, ENT_QUOTES) . '</p>';
    }

    /**
     * What a dialog request names, if this user may share it: ['article', the
     * article] or ['category', the folder]. Null for anything missing, deleted,
     * invisible to them or not theirs to manage, which all read alike. Read
     * through get_article() / get_category(), so visibility is applied first.
     *
     * @return array{0: string, 1: array}|null
     */
    private function share_target(array $post): ?array
    {
        $target = (string) ($post['target'] ?? '');
        //target_id, never id: PostRouter calls a method with $post['id'] ALONE
        //when one is posted, so the handler would get the id as $get and no post
        $id     = (int) ($post['target_id'] ?? 0);

        if ($id <= 0 || !in_array($target, ['article', 'folder'], true) || !$this->has_sharing()) {
            return null;
        }

        if ($target === 'article') {
            $article = $this->get_article($id);

            return $article && $this->can_manage($article) ? ['article', $article] : null;
        }

        $cat = $this->get_category($id);

        return $cat && $this->can_manage_category($cat) ? ['category', $cat] : null;
    }

    /** The Share dialog for an article or a folder (3.15.0). */
    public function ajax_share_dialog($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return self::share_refusal('Sign in to use the Knowledge Repo.');
        }

        $target = $this->share_target((array) $post);

        if (!$target) {
            return self::share_refusal('That is not yours to share.');
        }

        return $this->share_dialog($target[0], $target[1]);
    }

    /**
     * Save the Share dialog: the grants, an article's general access, and
     * telling whoever was newly added when the sharer asked to (3.15.0).
     */
    public function submit_share($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return self::share_refusal('Sign in to use the Knowledge Repo.');
        }

        $post   = (array) $post;
        $target = $this->share_target($post);

        if (!$target) {
            return self::share_refusal('That is not yours to share.');
        }

        [$type, $row] = $target;

        //the note goes into a notification and every email: held to the Email
        //link's cap, and refused before anything is saved, as that one is
        $note = trim((string) ($post['note'] ?? ''));

        //outside guests (3.16.0): every invitation is checked before anything
        //is saved, so a refused address leaves the whole dialog unsaved
        $invites = self::posted_invites($post);

        if ((!empty($post['notify']) || $invites) && mb_strlen($note) > self::EMAIL_LINK_NOTE_MAX) {
            return $this->share_dialog($type, $row, 'Keep the note to ' . number_format(self::EMAIL_LINK_NOTE_MAX) . ' characters.', $invites);
        }

        //the open link (3.17.0): admins only, checked here and not only by the
        //dialog leaving the switch out; refused before anything is saved
        [$link_refusal, $link_change] = $this->posted_link_change($type, $row, $post);

        if ($link_refusal !== null) {
            return $this->share_dialog($type, $row, $link_refusal, $invites);
        }

        $public_path = null;

        if ($invites) {
            [$refusal, $refused] = $this->invite_refusal($type, $row, $invites);

            if ($refusal === null) {
                $public_path = $this->public_page_path();
                if ($public_path === null) {
                    $refusal = 'Sharing outside ' . $this->org_name() . ' is not set up on this site yet.';
                } elseif (!$this->invites_within_limit(count($invites))) {
                    $refusal = self::GUEST_INVITE_FLOOD_REFUSAL;
                }
            }

            if ($refusal !== null) {
                return $this->share_dialog($type, $row, $refusal, $invites, $refused);
            }
        }

        $grants = self::grants_to_share_post((array) ($post['grant'] ?? []));
        $added  = ['users' => [], 'roles' => []];

        if ($type === 'article') {
            $id     = (int) $row['mdsg_krepo_id'];
            $access = $post['access'] ?? null;
            //a post that names no access keeps what the article has
            $private = $access === 'everyone' ? 0 : ($access === 'private' ? 1 : (int) $row['is_private']);

            if ($private !== (int) $row['is_private']) {
                //who reads it is not a revision of it: date_modified is set to
                //itself, which stops ON UPDATE stamping it
                $saved = $this->db->update(
                    "UPDATE mdsg_krepo SET is_private = :is_private, date_modified = date_modified WHERE mdsg_krepo_id = :id",
                    ['is_private' => $private, 'id' => $id]
                );

                if (!$saved) {
                    return $this->share_dialog($type, $row, 'The change could not be saved. Try again.');
                }

                $this->sync_personal_category($id, $private === 1);

                if ($private === 0) {
                    $this->stamp_if_public($id);
                }
            }

            //readable by everyone: its grants go (3.5.0), and nobody is told
            if ($private === 1) {
                $added = $this->apply_shares('article', $id, $grants, (int) $row['user_id']);
            } else {
                $this->clear_shares('article', $id);
            }
        } else {
            $id = (int) $row['mdsg_krepo_cats_id'];

            //a shelf folder is everybody's already, so a grant on it means
            //nothing; its privacy is never changed here
            if ((int) $row['is_private'] === 1) {
                $added = $this->apply_shares('category', $id, $grants, (int) $row['user_id']);
            }
        }

        if (!empty($post['notify'])) {
            $this->tell_new_grantees($type, $id, $row, $added, $note);
        }

        $unsent = $this->save_guests($type, $id, $row, $post, $invites, (string) $public_path, $note);

        $link_made = $link_change !== null && $this->apply_link_change($type, $id, $link_change);

        if ($unsent) {
            return $this->share_dialog(
                $type,
                $row,
                'Saved, but the invitation to ' . implode(', ', $unsent)
                    . ' could not be emailed. Invite ' . (count($unsent) === 1 ? 'them' : 'each of them') . ' again to send a new one.'
            );
        }

        //a new open link: the dialog stays open on it, so it can be copied
        if ($link_made) {
            $fresh = $this->share_target($post);

            return $this->share_dialog($type, $fresh[1] ?? $row, notice: self::LINK_MADE_NOTICE);
        }

        return '~reload';
    }

    /* =========================================================================
     * OUTSIDE GUESTS IN THE SHARE DIALOG (3.16.0)
     *
     * A manager invites an outside address, view only, for 7, 30, 90 or 365
     * days; ExternalShares keeps the row and the token's hash, and the token
     * goes into the invitation email and nowhere else, in the link's FRAGMENT
     * (…/shared/guest#t=…), which a browser never sends to a server.
     * ====================================================================== */

    /** At most this many invitations in one save. */
    public const GUEST_INVITE_MAX = 25;

    /**
     * Invitations counted per sender (estuaries\Flood): 50 a day, every one
     * sent counting, a re-invite included, so the dialog cannot be used to
     * mail strangers in bulk.
     */
    public const GUEST_INVITE_FLOOD_EVENT  = 'krepo_guest_invite';
    public const GUEST_INVITE_FLOOD_LIMIT  = 50;
    public const GUEST_INVITE_FLOOD_WINDOW = 86400;

    /** What a sender over the day's limit is told. */
    public const GUEST_INVITE_FLOOD_REFUSAL = "You've sent a lot of invitations today — try again tomorrow, or ask an admin.";

    /** The expiry choices as the dialog words them, days => label. */
    private const GUEST_EXPIRY_LABELS = [7 => '7 days', 30 => '30 days', 90 => '90 days', 365 => '1 year'];

    /** Lazily built; tests put one on a FakeDB here. */
    private ?ExternalShares $external_shares = null;

    /**
     * fn(string $email, string $subject, string $body, string $link, ?string $reply_to): bool,
     * sending one invitation. Tests replace it; null means Mailer.
     */
    private ?\Closure $guest_inviter = null;

    private function external(): ExternalShares
    {
        return $this->external_shares ??= new ExternalShares($this->db);
    }

    /**
     * How many outside addresses can read this article now: a live guest
     * share on it, or on a private folder it is filed in, whose creator may
     * still manage it (the outside door's own test, creator_may_manage(): a
     * share left behind by a handover opens nothing, so it is not counted).
     * A number for its manager's "who can read this" line, never the addresses.
     */
    private function outside_guest_count(int $article_id): int
    {
        if (!$this->has_guests()) {
            return 0;
        }

        $rows = $this->db->select(
            "SELECT e.email, e.target_type, e.target_id, e.created_by
               FROM mdsg_krepo_external e
              WHERE e.kind = 'guest' AND e.revoked_at IS NULL AND e.expires_at > :now
                AND ((e.target_type = 'article' AND e.target_id = :article)
                  OR (e.target_type = 'category' AND e.target_id IN (
                        SELECT lu.mdsg_krepo_cats_id FROM mdsg_krepo_cats_lu lu
                          JOIN mdsg_krepo_cats c ON c.mdsg_krepo_cats_id = lu.mdsg_krepo_cats_id
                                                AND c.deleted = 0 AND c.is_private = 1
                         WHERE lu.mdsg_krepo_id = :in_folder)))",
            ['now' => date('Y-m-d H:i:s'), 'article' => $article_id, 'in_folder' => $article_id]
        ) ?: [];

        $live = [];
        foreach ($rows as $row) {
            if (is_array($row) && $this->creator_may_manage($row)) {
                $live[strtolower((string) ($row['email'] ?? ''))] = true;
            }
        }

        return count($live);
    }

    /** estuaries\Flood, or a test's MemoryFlood: the sign-in and invitation limits. */
    private function flood(): Flood
    {
        return $this->guest_flood ??= new Flood($this->db);
    }

    /** Would $n more invitations keep this sender inside the day's limit? */
    private function invites_within_limit(int $n): bool
    {
        $sent = $this->flood()->count(self::GUEST_INVITE_FLOOD_EVENT, (string) $this->me, self::GUEST_INVITE_FLOOD_WINDOW);

        return $sent + $n <= self::GUEST_INVITE_FLOOD_LIMIT;
    }

    /** Is the 3.16.0 table there? Until the migration runs, nobody is offered guests. */
    private function has_guests(): bool
    {
        return $this->has_column('token_hash', 'mdsg_krepo_external');
    }

    /**
     * May this target take outside guests? Any article its manager can share
     * (share_target() has already said they can), and a PRIVATE folder: a
     * shelf folder is everybody's, and sharing it outside would share the shelf.
     */
    private function guests_allowed(string $type, array $row): bool
    {
        return $this->has_guests()
            && ($type === 'article' || (int) ($row['is_private'] ?? 0) === 1);
    }

    /**
     * The invitations a dialog posts, email => days: each guest_invite[N]
     * row, and an address typed into the invite box but not yet Added (Save
     * should not silently drop it). Lower-cased and trimmed, one per address;
     * a period that is not one of the four becomes the default.
     *
     * @return array<string, int>
     */
    private static function posted_invites(array $post): array
    {
        $rows = array_values(array_filter((array) ($post['guest_invite'] ?? []), 'is_array'));
        $rows[] = ['email' => $post['guest_invite_email'] ?? '', 'days' => $post['guest_invite_days'] ?? ''];

        $out = [];
        foreach ($rows as $invite) {
            $email = is_string($invite['email'] ?? null) ? strtolower(trim($invite['email'])) : '';
            if ($email === '') {
                continue;
            }
            $days = (int) ($invite['days'] ?? 0);
            $out[$email] ??= in_array($days, ExternalShares::EXPIRY_DAYS, true) ? $days : ExternalShares::DEFAULT_DAYS;
        }

        return $out;
    }

    /**
     * Why these invitations cannot be sent, or [null, '']: too many, an
     * address that is not one, or one belonging to an active account (who
     * should be added as a person, so they read it signed in, as staff).
     * The second value is the address refused, to put back in the box.
     *
     * @param array<string, int> $invites
     * @return array{0: ?string, 1: string}
     */
    private function invite_refusal(string $type, array $row, array $invites): array
    {
        if (!$this->guests_allowed($type, $row)) {
            return ['Only a private folder or an article can be shared outside ' . $this->org_name() . '.', ''];
        }

        if (count($invites) > self::GUEST_INVITE_MAX) {
            return ['Invite up to ' . self::GUEST_INVITE_MAX . ' people at a time.', ''];
        }

        foreach (array_keys($invites) as $email) {
            if (mb_strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return [$email . ' is not an email address.', $email];
            }
        }

        foreach (array_keys($invites) as $email) {
            if ($this->is_staff_address($email)) {
                return [$email . ' has an account — add them as a person.', $email];
            }
        }

        return [null, ''];
    }

    /** Does an active account sign in with this address? */
    private function is_staff_address(string $email): bool
    {
        $row = $this->db->select(
            'SELECT user_id FROM user_registry
              WHERE LOWER(TRIM(user_email)) = :email AND active = 1 AND deleted = 0
              LIMIT 1',
            ['email' => strtolower(trim($email))],
            1
        );

        return is_array($row) && !empty($row['user_id']);
    }

    /**
     * The site-relative path of this site's public Knowledge Repo page (the
     * 3.16.0 migration's "Shared document", /shared or /kr-shared): the
     * published Knowledge Repo page with no roles. Null when there is none.
     */
    private function public_page_path(): ?string
    {
        $site   = (int) ($this->core->site['core_sites_id'] ?? 0);
        $params = $site > 0 ? ['site' => $site] : [];

        $rows = $this->db->select(
            "SELECT page_url FROM core_pages
              WHERE module_id = 'KnowledgeRepo' AND (roles IS NULL OR TRIM(roles) = '')
                AND is_published = 1 AND deleted < 1"
                . ($site > 0 ? ' AND core_sites_id = :site' : '')
                . ' ORDER BY core_pages_id LIMIT 1',
            $params
        ) ?: [];

        $path = rtrim(trim((string) ($rows[0]['page_url'] ?? '')), '/');

        return $path !== '' && str_starts_with($path, '/') ? $path : null;
    }

    /**
     * The invitation link: the public page's guest route with the token in
     * the FRAGMENT. Never in the path or the query, which a server, its access
     * log and core_logger all see; the landing page posts it instead.
     */
    private function guest_link(string $public_path, string $token): string
    {
        return $this->absolute_url('/guest', $public_path) . '#t=' . $token;
    }

    /**
     * Withdraw, renew and invite, after submit_share() has checked the
     * caller manages the target and every invitation is acceptable. A posted
     * revoke or renew counts only for a guest row of THIS target: the ids come
     * from the request, the rows they may name from guests_for().
     *
     * Returns the addresses whose invitation was saved but not emailed.
     *
     * @param array<string, int> $invites
     * @return string[]
     */
    private function save_guests(string $type, int $id, array $row, array $post, array $invites, string $public_path, string $note): array
    {
        $revokes = (array) ($post['guest_revoke'] ?? []);
        $renews  = (array) ($post['guest_renew'] ?? []);

        if ((!$revokes && !$renews && !$invites) || !$this->guests_allowed($type, $row)) {
            return [];
        }

        $shares = $this->external();
        $mine   = [];
        foreach ($shares->guests_for($type, $id) as $guest) {
            $mine[$guest['id']] = $guest;
        }

        $revoked = [];
        foreach ($revokes as $rid) {
            $rid = is_scalar($rid) ? (int) $rid : 0;
            if (isset($mine[$rid]) && !isset($revoked[$rid])) {
                $shares->revoke($rid, $this->me);
                $revoked[$rid] = true;
            }
        }

        foreach ($renews as $rid => $days) {
            $rid  = (int) $rid;
            $days = is_scalar($days) ? (int) $days : 0;
            //renewing takes the share over, so it works under whoever vouches for it now
            if (isset($mine[$rid]) && !isset($revoked[$rid]) && in_array($days, ExternalShares::EXPIRY_DAYS, true)) {
                $shares->renew($rid, $days, $this->me);
            }
        }

        $unsent = [];
        foreach ($invites as $email => $days) {
            $made = $shares->invite_guest($type, $id, $email, $days, $this->me);
            $this->flood()->register(self::GUEST_INVITE_FLOOD_EVENT, (string) $this->me, self::GUEST_INVITE_FLOOD_WINDOW);

            if (!$this->send_guest_invite($email, $type, $row, $this->guest_link($public_path, $made['token']), $this->share_expiry((int) $made['id'], $days), $note)) {
                $unsent[] = $email;
            }
        }

        return $unsent;
    }

    /**
     * What share-dialog.twig needs for guests: the rows, the invite box (only
     * where guests are allowed) and, after a refused save, the invitations it
     * posted, minus the one refused, which goes back into the box.
     *
     * @param array<string, int> $pending
     * @return array<string, mixed>
     */
    private function guest_dialog_values(string $type, int $id, array $row, array $pending, string $refused): array
    {
        //no public page on this site: an invitation would open nothing, so the
        //dialog says nothing about guests at all
        if (!$this->guests_allowed($type, $row) || $this->public_page_path() === null) {
            return ['can_invite' => false, 'guests' => [], 'pending' => []];
        }

        $choices = [];
        foreach (self::GUEST_EXPIRY_LABELS as $days => $label) {
            $choices[] = ['days' => $days, 'label' => $label];
        }

        $kept = [];
        foreach ($pending as $email => $days) {
            if ($email !== $refused) {
                $kept[] = ['email' => (string) $email, 'days' => $days, 'label' => self::GUEST_EXPIRY_LABELS[$days] ?? ''];
            }
        }

        return [
            'can_invite'     => true,
            'guests'         => $this->guest_rows($type, $id),
            'pending'        => $kept,
            'invite_email'   => $refused,
            'invite_days'    => $pending[$refused] ?? ExternalShares::DEFAULT_DAYS,
            'expiry_choices' => $choices,
            'invite_max'     => self::GUEST_INVITE_MAX,
        ];
    }

    /** "Dec 4", or "Dec 4, 2027" outside this year. */
    private static function short_date(string $stamp): string
    {
        $at = strtotime($stamp);
        if ($at === false) {
            return '';
        }

        return date(date('Y', $at) === date('Y') ? 'M j' : 'M j, Y', $at);
    }

    /**
     * The dialog's guest rows: who, until when, and whether they have opened it.
     *
     * @return list<array<string, mixed>>
     */
    private function guest_rows(string $type, int $id): array
    {
        $out = [];

        foreach ($this->external()->guests_for($type, $id) as $guest) {
            $until = self::short_date($guest['expires_at']);
            //the outside door's own test: a share whose creator no longer
            //manages the target (a handover, an admin making it private) opens
            //nothing until somebody who does renews it, which takes it over
            $inactive = !$this->creator_may_manage([
                'created_by'  => $guest['created_by'],
                'target_type' => $type,
                'target_id'   => $id,
            ]);
            $out[] = [
                'id'       => $guest['id'],
                'email'    => $guest['email'],
                'expired'  => $guest['expired'],
                'inactive' => $inactive,
                'until'    => $inactive
                    ? 'inactive — renew to restore'
                    : ($guest['expired'] ? 'expired ' : 'expires ') . $until,
                'opened'  => !empty($guest['last_used_at'])
                    ? 'last opened ' . self::short_date((string) $guest['last_used_at'])
                    : 'never opened',
            ];
        }

        return $out;
    }

    /**
     * When a share stops working, as the row says: the date an invitation
     * promises is the one the door will keep. Worked out from $days only if
     * the row cannot be read back.
     */
    private function share_expiry(int $id, int $days): int
    {
        $row = $id > 0 ? $this->db->select(
            'SELECT expires_at FROM mdsg_krepo_external WHERE mdsg_krepo_external_id = :id LIMIT 1',
            ['id' => $id],
            true
        ) : null;
        $at = is_array($row) && !empty($row['expires_at']) ? strtotime((string) $row['expires_at']) : false;

        return $at ?: time() + $days * 86400;
    }

    /**
     * Email one invitation. The link holds the token, so this is the one place
     * it goes; the sender seam lets the tests see it without Mailer.
     */
    private function send_guest_invite(string $email, string $type, array $row, string $link, int $expires_at, string $note): bool
    {
        $from      = $this->sharer_name();
        $title     = (string) ($row['title'] ?? '');
        $site_name = $this->core->site['site_name'] ?? 'the intranet';
        $subject   = $from . ' shared “' . $title . '” with you';

        $body = Templater::fill_template(
            $this->module_path . '/assets/templates/email-guest-invite.twig',
            null,
            [
                'from_name' => $from,
                'what'      => $type === 'article' ? 'the article' : 'the folder',
                'title'     => $title,
                'note'      => $note,
                'site_name' => $site_name,
                'expires'   => date('F j, Y', $expires_at),
                'url'       => $link,
            ]
        );

        //a reply goes to the person who shared it, not to the intranet
        $reply_to = $this->sharer_email();

        if ($this->guest_inviter) {
            return (bool) ($this->guest_inviter)($email, $subject, $body, $link, $reply_to);
        }

        return Mailer::sendamail2($email, $subject, $body, $site_name, null, null, $reply_to);
    }

    /** The sharer's own address, for an invitation's Reply-To, or null. */
    private function sharer_email(): ?string
    {
        $email = trim((string) ($this->core->session['user']['user_email'] ?? ''));

        if ($email === '' && $this->me > 0) {
            $row = $this->db->select(
                'SELECT user_email FROM user_registry WHERE user_id = :id LIMIT 1',
                ['id' => $this->me],
                true
            );
            $email = is_array($row) ? trim((string) ($row['user_email'] ?? '')) : '';
        }

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }

    /* =========================================================================
     * OPEN LINKS IN THE SHARE DIALOG (3.17.0)
     *
     * "Anyone with the link": a Knowledge Repo admin (or site admin) who
     * manages an article or a private folder turns it on, for 7, 30, 90 or
     * 365 days, with an optional password. One live link per target;
     * ExternalShares keeps it (kind 'link'), its token hashed for the lookup
     * and SEALED with this server's key so it can be copied again: by the
     * dialog, and by every reader of the article (Copy public link).
     *
     * The address carries the token in its FRAGMENT, …/shared/link#k=TOKEN,
     * never in a path or query that a server log would keep. A password is
     * never part of it.
     *
     * A link works only while its creator could still make it: active, able
     * to manage the target (creator_may_manage(), as for guests) AND still an
     * admin (link_creator_may_manage()).
     * ====================================================================== */

    /** What the dialog says after making a link, when it stays open on it. */
    public const LINK_MADE_NOTICE = 'Anyone with the link can view it now. Copy the link below.';

    /** What anybody but an admin is told for posting a link change. */
    public const LINK_ADMINS_ONLY = 'Only a Knowledge Repo admin can change the public link.';

    /** Is the 3.17.0 column there? Until the migration runs, nobody is offered a link. */
    private function has_open_links(): bool
    {
        return $this->has_guests() && $this->has_column('token_sealed', 'mdsg_krepo_external');
    }

    /** May this target have an open link? An article, or a PRIVATE folder, as for guests. */
    private function links_allowed(string $type, array $row): bool
    {
        return $this->has_open_links()
            && ($type === 'article' || (int) ($row['is_private'] ?? 0) === 1);
    }

    /**
     * May a link's creator still vouch for it? What a guest share needs
     * (creator_may_manage()) and an admin role still held: a link dies when
     * the admin who made it stops being one.
     */
    private function link_creator_may_manage(array $share): bool
    {
        return $this->creator_may_manage($share)
            && $this->holds_admin_role((int) ($share['created_by'] ?? 0));
    }

    /** The open link's address: the public page's link route, the token in the fragment. */
    private function link_address(string $public_path, string $token): string
    {
        return $this->absolute_url('/link', $public_path) . '#k=' . $token;
    }

    /** The target's live link whose creator may still vouch for it, or null. */
    private function working_link(string $type, int $id): ?array
    {
        if ($id < 1 || !$this->has_open_links()) {
            return null;
        }

        $link = $this->external()->live_link_for($type, $id);

        return $link && $this->link_creator_may_manage([
            'created_by'  => $link['created_by'],
            'target_type' => $type,
            'target_id'   => $id,
        ]) ? $link : null;
    }

    /**
     * A working link's address, opened from its sealed token, or null: no
     * public page, nothing sealed, or sealed with a key this server lacks.
     */
    private function open_link_address(array $link): ?string
    {
        $public = $this->public_page_path();
        $sealed = (string) ($link['token_sealed'] ?? '');
        if ($public === null || $sealed === '') {
            return null;
        }

        $token = Secrets::decrypt($this->core->config_root, $sealed);
        if (!is_string($token) || !preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
            return null;
        }

        return $this->link_address($public, $token);
    }

    /**
     * The open link a reader of this article may copy: the article's own, or
     * else one on a private folder it is filed in that this reader can see.
     * Null when there is none. $article is get_article()'s row, so the
     * visibility check has been made.
     */
    private function article_open_link(array $article): ?string
    {
        $id = (int) ($article['mdsg_krepo_id'] ?? 0);
        if ($id < 1 || !$this->has_open_links()) {
            return null;
        }

        $link = $this->working_link('article', $id);
        if ($link && ($url = $this->open_link_address($link)) !== null) {
            return $url;
        }

        foreach ((array) ($article['categories'] ?? []) as $cat) {
            if ((int) ($cat['is_private'] ?? 0) !== 1) {
                continue;
            }
            $link = $this->working_link('category', (int) ($cat['mdsg_krepo_cats_id'] ?? 0));
            if ($link && ($url = $this->open_link_address($link)) !== null) {
                return $url;
            }
        }

        return null;
    }

    /**
     * What a dialog post asks of the open link: [refusal, change]. Both null
     * when it names no link field. A change is what apply_link_change() does:
     * on/off, the period (null keeps it), a new link, dropping the password,
     * and the password typed — counted only where it takes effect.
     *
     * The password box is read only when the link is being turned on or a
     * new link is being made. Anywhere else a browser's autofill could have
     * put something there, and a save that changes nothing else must not
     * quietly replace the link (and stop the old address working).
     *
     * Every link field from anyone but an admin is refused, the whole save
     * with it; so are a link on a target that may not have one, a password
     * outside 8 to 72 bytes, and a link this server cannot seal.
     *
     * @return array{0: ?string, 1: ?array{on: bool, days: ?int, password: string, new: bool, clear: bool}}
     */
    private function posted_link_change(string $type, array $row, array $post): array
    {
        $named = false;
        foreach (['link_field', 'link_on', 'link_new', 'link_days', 'link_password', 'link_password_clear'] as $field) {
            if (array_key_exists($field, $post)) {
                $named = true;
            }
        }
        if (!$named) {
            return [null, null];
        }

        if (!$this->is_admin) {
            return [self::LINK_ADMINS_ONLY, null];
        }

        $on    = !empty($post['link_on']);
        $days  = is_scalar($post['link_days'] ?? null) ? (int) $post['link_days'] : 0;
        $typed = is_string($post['link_password'] ?? null) ? $post['link_password'] : '';
        $change = [
            'on'       => $on,
            'days'     => in_array($days, ExternalShares::EXPIRY_DAYS, true) ? $days : null,
            'password' => '',
            'new'      => !empty($post['link_new']),
            'clear'    => !empty($post['link_password_clear']),
        ];

        if (!$on) {
            return [null, $change];
        }

        if (!$this->links_allowed($type, $row) || $this->public_page_path() === null) {
            return ['A public link can’t be made for this.', null];
        }

        $id      = (int) ($type === 'article' ? ($row['mdsg_krepo_id'] ?? 0) : ($row['mdsg_krepo_cats_id'] ?? 0));
        $working = $this->working_link($type, $id);

        //turning it on, or making a new one: the only saves the box speaks for
        if ($typed !== '' && (!$working || $change['new'])) {
            $problem = ExternalShares::link_password_problem($typed);
            if ($problem !== null) {
                return [$problem, null];
            }
            $change['password'] = $typed;
        }

        if ((!$working || $change['new'] || $change['clear']) && $this->secret_key() === null) {
            return ['The public link could not be made: this server’s encryption key could not be read.', null];
        }

        return [null, $change];
    }

    /**
     * Do what posted_link_change() allowed. Off withdraws the live link.
     * On makes one when there is no working link, when "Make a new link" was
     * confirmed, or when "Remove the password" was ticked (a password change
     * is a new link, so the old address stops working); a new link keeps the
     * old one's password unless a new one was typed or it was removed.
     * Otherwise a chosen period renews the link, which the admin renewing it
     * takes over.
     *
     * Returns true when a link was made.
     *
     * @param array{on: bool, days: ?int, password: string, new: bool, clear: bool} $change
     */
    private function apply_link_change(string $type, int $id, array $change): bool
    {
        if (!$this->has_open_links()) {
            return false;
        }

        $shares = $this->external();

        if (!$change['on']) {
            $live = $shares->live_link_for($type, $id);
            if ($live) {
                $shares->revoke_link($live['id'], $this->me);
            }

            return false;
        }

        $working = $this->working_link($type, $id);

        if (!$working || $change['new'] || $change['clear']) {
            $key = $this->secret_key();
            if ($key === null) {
                return false;
            }

            $shares->create_link(
                $type,
                $id,
                $change['days'] ?? ExternalShares::DEFAULT_DAYS,
                $change['password'] !== '' ? $change['password'] : null,
                $this->me,
                static fn(string $token): string => Secrets::encrypt_with($token, $key),
                //a replacement keeps the password unless it was removed
                keep_password: $working !== null && !$change['clear']
            );

            return true;
        }

        if ($change['days'] !== null) {
            $shares->renew($working['id'], $change['days'], $this->me);
        }

        return false;
    }

    /**
     * What share-dialog.twig needs for the open link. Shown to the target's
     * managers; changeable by admins only.
     *
     * @return array<string, mixed>
     */
    private function link_dialog_values(string $type, int $id, array $row): array
    {
        if (!$this->links_allowed($type, $row) || $this->public_page_path() === null) {
            return ['link_offered' => false];
        }

        $link = $this->working_link($type, $id);

        $choices = [];
        foreach (self::GUEST_EXPIRY_LABELS as $days => $label) {
            $choices[] = ['days' => $days, 'label' => $label];
        }

        $views = (int) ($link['views'] ?? 0);

        return [
            'link_offered'    => true,
            'link_can_change' => $this->is_admin,
            'link_on'         => $link !== null,
            //'' when the sealed token cannot be opened here: the dialog then says to make a new link
            'link_url'        => $link ? (string) $this->open_link_address($link) : '',
            'link_until'      => $link ? self::short_date($link['expires_at']) : '',
            'link_password'   => $link ? $link['has_password'] : false,
            'link_opened'     => match (true) {
                $views === 0 => 'never opened',
                $views === 1 => 'opened once',
                default      => 'opened ' . number_format($views) . ' times',
            },
            'link_days'           => ExternalShares::DEFAULT_DAYS,
            'link_expiry_choices' => $choices,
            'link_password_min'   => ExternalShares::LINK_PASSWORD_MIN,
            'link_password_max'   => ExternalShares::LINK_PASSWORD_MAX_BYTES,
        ];
    }

    /**
     * The dialog's HTML, wrapped in its modal form.
     *
     * @param string             $type    'article' or 'category'
     * @param array<string, int>  $pending invitations a refused save posted, email => days, shown again as pending rows
     * @param string             $refused the address refused, put back in the invite box to correct
     */
    private function share_dialog(string $type, array $row, string $error = '', array $pending = [], string $refused = '', string $notice = ''): string
    {
        $article = $type === 'article';
        $id      = (int) ($article ? $row['mdsg_krepo_id'] : $row['mdsg_krepo_cats_id']);
        $private = (int) ($row['is_private'] ?? 0) === 1;
        //an article is shared whatever its access; a folder only when private
        $can_add = $article || $private;
        $owner_id = (int) ($row['user_id'] ?? 0);

        $owner = null;
        if ($owner_id && ($article || $private)) {
            $who = $this->db->select(
                "SELECT ur.user_email, TRIM(CONCAT_WS(' ', u.user_first, u.user_last)) AS name
                   FROM user_registry ur
                   LEFT JOIN users u ON u.user_id = ur.user_id
                  WHERE ur.user_id = :owner",
                ['owner' => $owner_id],
                1
            ) ?: [];
            $owner = [
                'name'  => (string) ($who['name'] ?? '') !== '' ? (string) $who['name'] : 'User ' . $owner_id,
                'email' => (string) ($who['user_email'] ?? ''),
            ];
        }

        $rows = [];
        foreach ($can_add ? $this->get_shares($type, $id) : [] as $share) {
            $rows[] = [
                'key'   => $share['grantee_type'] . ':' . $share['grantee_id'],
                'kind'  => $share['grantee_type'],
                'name'  => $share['name'],
                'email' => $share['grantee_type'] === 'user' ? (string) ($share['email'] ?? '') : '',
                'level' => $share['can_edit'] ? 'editor' : 'viewer',
            ];
        }

        $people_picker = '';
        $role_picker   = '';
        $role_counts   = [];

        if ($can_add) {
            //no name: a pick posts nothing until the script makes it a row
            $picker = function (string $label, string $select_id, array $options, string $placeholder): string {
                return $this->type_ahead_select(
                    $label,
                    null,
                    array_map(static fn($n) => htmlspecialchars((string) $n, ENT_QUOTES), $options),
                    [],
                    $select_id,
                    noselect_label: '',
                    extra_attributes: 'data-krepo-share-picker',
                    config_additions: ['width' => "'100%'", 'placeholder' => "'" . $placeholder . "'"]
                );
            };

            $people_picker = $picker('Add people', 'krepo-share-person', $this->share_people_options($owner_id), 'Add a person');
            $role_picker   = $picker('Add roles', 'krepo-share-role', $this->share_role_options(), 'Add a role');
            $role_counts   = $this->share_role_counts($owner_id);
        }

        $body = Templater::fill_template($this->module_path . '/assets/templates/share-dialog.twig', null, [
            'target'        => $article ? 'article' : 'folder',
            'id'            => $id,
            'title'         => (string) ($row['title'] ?? ''),
            'error'         => $error,
            'notice'        => $notice,
            'owner'         => $owner,
            'org_name'      => $this->org_name(),
            'rows'          => $rows,
            'can_add'       => $can_add,
            'access'        => $private ? 'private' : 'everyone',
            'access_text'   => $private
                ? 'Private folder: only you and the people added.'
                : 'Community folder: everyone at ' . $this->org_name() . '.',
            'url'           => $this->absolute_url($article ? '/article/' . $id : '/?cat=' . $id),
            'people_picker' => $people_picker,
            'role_picker'   => $role_picker,
            //role id => members who would be told, for "Notifies N people"
            'role_counts'   => (object) $role_counts,
            'note_max'      => self::EMAIL_LINK_NOTE_MAX,
        ] + $this->guest_dialog_values($type, $id, $row, $pending, $refused)
          + $this->link_dialog_values($type, $id, $row));

        $fields  = $body;
        $fields .= $this->hidden('useclass', __CLASS__);
        $fields .= $this->hidden('usemethod', 'submit_share');
        $fields .= $this->hidden('target', $article ? 'article' : 'folder');
        $fields .= $this->hidden('target_id', (string) $id);

        return $this->wrap_ajax_form($fields, 'ajax', extra_classes: 'es_ajax_submit krepo-share-form', submit_label: 'Save');
    }

    /**
     * Tell the people a dialog save newly added: the users, and the active
     * members of the roles, each once, never the sharer and never the target's
     * owner (an admin sharing somebody's article must not tell its author it
     * was "shared with you").
     *
     * Everyone told gets the in-site notification; only the people added BY
     * NAME are emailed about an article. A role can be everybody (Authenticated
     * User), and one tick should not mail the whole staff (3.15.0).
     *
     * @param array{users: int[], roles: int[]} $added
     */
    private function tell_new_grantees(string $type, int $id, array $row, array $added, string $note): void
    {
        $owner = (int) ($row['user_id'] ?? 0);
        $keep  = fn(array $ids): array => array_values(array_unique(array_filter(
            array_map('intval', $ids),
            fn(int $uid) => $uid > 0 && $uid !== $this->me && $uid !== $owner
        )));

        $people  = $keep($added['users']);
        $members = $added['roles'] ? $keep($this->active_role_members($added['roles'])) : [];
        $notify  = array_values(array_unique(array_merge($people, $members)));
        //a folder share was never emailed
        $email   = $type === 'article' ? $people : [];

        if (!$notify) {
            return;
        }

        $title = (string) ($row['title'] ?? '');

        if ($this->share_notifier) {
            ($this->share_notifier)($type, $id, $title, $notify, $email, $note);

            return;
        }

        $this->notify_new_grantees($type, $id, $title, $notify, $note);

        if ($email) {
            $from = $this->sharer_name();

            foreach ($email as $uid) {
                $who = $this->userObj->get_user($uid);

                if ($who) {
                    $this->email_the_share($who, $row, $from, $note, $id);
                }
            }
        }
    }

    /**
     * How many active, undeleted accounts hold each role, leaving out the
     * sharer and the owner, who are never told: role id => count. The dialog's
     * "Notifies N people" line reads it (3.15.0).
     *
     * Joined against user_roles with the same deleted = 0 filter
     * share_role_options() uses for the picker, so a deleted role's count
     * is never serialized to a dialog that offers no way to pick it.
     *
     * @return array<int, int>
     */
    private function share_role_counts(int $owner): array
    {
        $counts = [];

        foreach ($this->db->select(
            "SELECT rl.user_roles_id, COUNT(DISTINCT rl.user_id) AS members
               FROM user_roles_lu rl
               JOIN user_registry ur ON ur.user_id = rl.user_id
               JOIN user_roles r ON r.user_roles_id = rl.user_roles_id AND r.deleted = 0
              WHERE ur.active = 1 AND ur.deleted = 0
                AND rl.user_id <> :me AND rl.user_id <> :owner
              GROUP BY rl.user_roles_id",
            ['me' => $this->me, 'owner' => $owner]
        ) ?: [] as $row) {
            $counts[(int) $row['user_roles_id']] = (int) $row['members'];
        }

        return $counts;
    }

    /**
     * The active, undeleted accounts holding any of these roles.
     *
     * @param int[] $role_ids
     * @return int[]
     */
    private function active_role_members(array $role_ids): array
    {
        $holders = [];
        $params  = [];

        foreach (array_values(array_unique(array_map('intval', $role_ids))) as $i => $rid) {
            $holders[] = ':r' . $i;
            $params['r' . $i] = $rid;
        }

        if (!$holders) {
            return [];
        }

        $found = $this->db->select(
            "SELECT DISTINCT lu.user_id
               FROM user_roles_lu lu
               JOIN user_registry ur ON ur.user_id = lu.user_id
              WHERE ur.active = 1 AND ur.deleted = 0
                AND lu.user_roles_id IN (" . implode(', ', $holders) . ')',
            $params
        ) ?: [];

        return array_map(static fn($r) => (int) $r['user_id'], $found);
    }

    /* =========================================================================
     * SHARED OUTSIDE OVERVIEW (3.17.0, Task 3)
     *
     * One row per outside share — a guest or an open link — for [Knowledge
     * Repo] Admin and site admins: what is shared, who made it, when it
     * stops working, and whether its creator could still make it today
     * (link_creator_may_manage() for a link, creator_may_manage() for a
     * guest). The shell-plus-fragment list rule: rout_sharedoutside() draws
     * the page, ajax_sharedoutside_table() answers every live search, sort
     * and page turn, and shared_outside_table() builds the fragment both of
     * them render, so the two can never show different things.
     * ====================================================================== */

    /** The overview's list, declared once for the page load and every live update. */
    private function shared_outside_list(string $usemethod): ListView
    {
        return new ListView(
            __CLASS__,
            $usemethod,
            'sharedoutside_table',
            ['what' => 'What', 'kind' => 'Kind', 'creator' => 'Created by', 'expires' => 'Expires', 'opened' => 'Last opened'],
            'expires',
            'asc',
            self::SHARED_OUTSIDE_PER_PAGE,
            'shares'
        );
    }

    /**
     * The shell: Live and Show expired and revoked (last 90 days) are a link
     * each, as CorePages' Active/Deleted tabs are, so a view can be
     * bookmarked and the live search box carries whichever tab it was typed
     * in (the 'dead' carry).
     */
    public function rout_sharedoutside($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return self::SIGNED_OUT_PAGE;
        }

        if (!$this->is_admin) {
            return $this->login_prompt(self::SHARED_OUTSIDE_ADMIN_ONLY);
        }

        $src  = (array) $this->get;
        $dead = self::shared_outside_dead($src);
        $list = $this->shared_outside_list('ajax_sharedoutside_table');

        $temp = [
            'links'           => $this->links,
            'classname'       => __CLASS__,
            'dead'            => $dead,
            'tabs'            => [
                ['label' => 'Live', 'href' => $this->links['sharedoutside'], 'active' => !$dead],
                ['label' => 'Show expired and revoked (last 90 days)', 'href' => $this->links['sharedoutside'] . '?dead=1', 'active' => $dead],
            ],
            'search_box'      => $list->search_box(ListView::query($src), 'Search shared outside links…', ['dead' => $dead ? '1' : '0']),
            'list_target'     => $list->target(),
            'table_html'      => $this->shared_outside_table($src),
            //"Your organization's name" (Kevin, 2026-12-01): the setting
            //itself, not org_name()'s resolved fallback — a blank box here
            //means "using the site's own name", not a literal 'this site'.
            'org_name_setting' => (string) (Settings::get($this->core, self::ORG_NAME_SETTING) ?? ''),
            'org_name_max'      => self::ORG_NAME_MAX,
        ];

        return $this->page(
            Templater::fill_template($this->module_path . '/assets/templates/shared-outside.twig', null, $temp),
            self::SEARCH_OFF
        );
    }

    /** What anybody but [Knowledge Repo] Admin or a site admin is told. */
    private const SHARED_OUTSIDE_ADMIN_ONLY = 'Only a Knowledge Repo admin can see shared outside links.';

    /** Live search, sort and paging all land here. */
    public function ajax_sharedoutside_table($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return $this->login_prompt();
        }

        if (!$this->is_admin) {
            return $this->login_prompt(self::SHARED_OUTSIDE_ADMIN_ONLY);
        }

        return $this->shared_outside_table((array) $post);
    }

    /** 'dead' carried by the tab link, the search box and every live control. */
    private static function shared_outside_dead(array $src): bool
    {
        return !empty($src['dead']) && $src['dead'] !== '0';
    }

    /**
     * The fragment: every live (or, on the dead tab, recently dead) outside
     * share, searched over its title, its guest address and its creator's
     * name (estuaries\Search::where — never a hand-rolled LIKE), sorted
     * through SHARED_OUTSIDE_SORTS' whitelist, and paged 25 at a time.
     */
    private function shared_outside_table(array $src, array $notice = []): string
    {
        $list = $this->shared_outside_list('ajax_sharedoutside_table');
        $q    = ListView::query($src);
        $dead = self::shared_outside_dead($src);

        //The injected clock ExternalShares already carries, not a second,
        //separately-ticking time() of this method's own: a test fixes one
        //clock, and this is the same 90 days ExternalShares::prune() sweeps
        //by (elapsed SECONDS, not a calendar subtraction — strtotime('-90
        //days') and time() - 90*86400 disagree by an hour across a DST
        //change), so a row here is exactly a row prune() has not reached yet.
        $now    = $this->external()->stamp(0);
        $cutoff = $this->external()->stamp(-90 * 86400);

        $state_sql = $dead
            ? "((e.revoked_at IS NOT NULL AND e.revoked_at >= :cutoff)
                OR (e.revoked_at IS NULL AND e.expires_at <= :now AND e.expires_at >= :cutoff))"
            : '(e.revoked_at IS NULL AND e.expires_at > :now)';
        $params = $dead ? ['now' => $now, 'cutoff' => $cutoff] : ['now' => $now];

        //users.user_first/user_last are latin1_swedish_ci on this database (an
        //old table), mdsg_krepo.title is utf8mb4_general_ci and this table's
        //own columns are utf8mb4_0900_ai_ci: three collations in one OR of
        //LIKEs is "Illegal mix of collations" the moment a query actually
        //reaches a row, which a query with no matching row never shows. Every
        //column is normalized to the same one before it is compared.
        [$search_sql, $search_params] = Search::where($q, array_map(
            static fn(string $c): string => "CONVERT({$c} USING utf8mb4) COLLATE utf8mb4_general_ci",
            ['COALESCE(a.title, c.title)', 'e.email', "TRIM(CONCAT_WS(' ', u.user_first, u.user_last))"]
        ));

        $where  = $state_sql . ($search_sql !== '' ? " AND {$search_sql}" : '');
        $params = $params + $search_params;

        $from = "FROM mdsg_krepo_external e
                  LEFT JOIN mdsg_krepo a ON e.target_type = 'article' AND a.mdsg_krepo_id = e.target_id
                  LEFT JOIN mdsg_krepo_cats c ON e.target_type = 'category' AND c.mdsg_krepo_cats_id = e.target_id
                  LEFT JOIN users u ON u.user_id = e.created_by
                 WHERE {$where}";

        //counted with the same WHERE, so the pager is clamped after filtering
        $total = (int) ($this->db->select("SELECT COUNT(*) AS c {$from}", $params, true)['c'] ?? 0);

        $state = $list->state($src, $total);
        $dir   = $state['dir'] === 'desc' ? 'DESC' : 'ASC';
        $order = self::SHARED_OUTSIDE_SORTS[$state['sort']] ?? self::SHARED_OUTSIDE_SORTS['expires'];

        //named, not e.* — the row holds token_hash and token_sealed, which
        //this screen never shows and so must never pull into PHP at all
        $rows = $total === 0 ? [] : ($this->db->select(
            "SELECT e.mdsg_krepo_external_id, e.kind, e.target_type, e.target_id, e.created_by,
                    e.email, e.expires_at, e.revoked_at, e.last_used_at,
                    a.title AS article_title, c.title AS folder_title,
                    TRIM(CONCAT_WS(' ', u.user_first, u.user_last)) AS creator_name,
                    (SELECT COUNT(*) FROM mdsg_krepo_external_log l WHERE l.external_id = e.mdsg_krepo_external_id) AS views
               {$from}
              ORDER BY {$order} {$dir}, e.mdsg_krepo_external_id {$dir}
              LIMIT {$state['limit']} OFFSET {$state['offset']}",
            $params
        ) ?: []);

        return Templater::fill_template(
            $this->module_path . '/assets/templates/shared-outside-table.twig',
            null,
            [
                'rows'        => array_map($this->shared_outside_view_row(...), $rows),
                'dead'        => $dead,
                'total'       => $state['total'],
                'classname'   => __CLASS__,
                'targetdiv'   => $list->targetdiv(),
                'list'        => $list->controls($state, ['dead' => $dead ? '1' : '0']),
                //carried by the per-row Revoke button, so revoking keeps the
                //search, sort and page it was watched from (ajax_restore_task's rule)
                'q'           => $state['q'],
                'sort'        => $state['sort'],
                'dir'         => $state['dir'],
                'page'        => $state['page'],
                'notice'      => $notice['text'] ?? '',
                'notice_kind' => $notice['kind'] ?? 'success',
                'org_name'    => $this->org_name(),
            ]
        );
    }

    /**
     * One row for the template: what it is and where it leads, who made it
     * and whether they still could, and the numbers a manager would want —
     * never the token, the password, or anything an outsider is shown.
     *
     * @return array<string, mixed>
     */
    private function shared_outside_view_row(array $row): array
    {
        $kind = (string) ($row['kind'] ?? 'guest');
        $type = (string) ($row['target_type'] ?? 'article');
        $id   = (int) ($row['target_id'] ?? 0);

        $article = $type === 'article';
        $title   = $article ? (string) ($row['article_title'] ?? '') : (string) ($row['folder_title'] ?? '');

        $share    = ['created_by' => (int) ($row['created_by'] ?? 0), 'target_type' => $type, 'target_id' => $id];
        $inactive = $kind === 'link' ? !$this->link_creator_may_manage($share) : !$this->creator_may_manage($share);

        return [
            'id'         => (int) $row['mdsg_krepo_external_id'],
            'title'      => $title !== '' ? $title : '(removed)',
            'what'       => $article ? 'Article' : 'Folder',
            'href'       => $title !== '' ? ($article ? $this->links['article'] . '/' . $id : $this->links['index'] . '?cat=' . $id) : '',
            'kind'       => $kind,
            'kind_label' => $kind === 'link' ? 'Anyone with the link' : 'Guest: ' . (string) ($row['email'] ?? ''),
            'creator'    => trim((string) ($row['creator_name'] ?? '')) ?: 'Unknown',
            'expires_at' => (string) ($row['expires_at'] ?? ''),
            'revoked'    => !empty($row['revoked_at']),
            'last_used'  => $row['last_used_at'] ?? null,
            'views'      => (int) ($row['views'] ?? 0),
            'inactive'   => $inactive,
        ];
    }

    /**
     * Re-checked here, not trusted from the request: the row named by
     * external_id must still be live, and the caller a [Knowledge Repo]
     * Admin or a site admin — is_admin, already required to reach this
     * screen at all. A link's revoke also drops its sealed token
     * (ExternalShares::revoke_link()); a guest's has none to drop.
     */
    public function submit_revoke_external($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return $this->login_prompt();
        }

        if (!$this->is_admin) {
            return $this->login_prompt(self::SHARED_OUTSIDE_ADMIN_ONLY);
        }

        $id  = (int) ($post['external_id'] ?? 0);
        $row = $this->external()->find_live_by_id($id);

        if (!$row) {
            return $this->shared_outside_table($post, [
                'kind' => 'danger',
                'text' => 'That share is no longer live — somebody may already have revoked it.',
            ]);
        }

        if (($row['kind'] ?? '') === 'link') {
            $this->external()->revoke_link($id, $this->me);
        } else {
            $this->external()->revoke($id, $this->me);
        }

        return $this->shared_outside_table($post, ['kind' => 'success', 'text' => 'That share no longer works.']);
    }

    /**
     * Saves "Your organization's name" (the Shared outside screen's own
     * settings box, Kevin 2026-12-01): [Knowledge Repo] Admin or a site
     * admin only, re-checked here as every handler must be — the screen's
     * own gate protects only the browser path in. Blank clears the
     * setting, handing the sharing wording back to the site's own name;
     * see org_name().
     */
    public function submit_org_name($get = [], $post = []): bool
    {
        if (!$this->signed_in()) {
            return $this->refuse_signed_out();
        }

        if (!$this->is_admin) {
            $this->core->set_message_error('Only a Knowledge Repo admin can change this.');

            return false;
        }

        $name = trim(mb_substr(trim((string) ($post['org_name'] ?? '')), 0, self::ORG_NAME_MAX));

        $user_id = $this->core->session['user']['user_id'] ?? null;
        $saved   = Settings::set(
            $this->core,
            self::ORG_NAME_SETTING,
            $name !== '' ? $name : null,
            $user_id !== null ? (int) $user_id : null
        );

        $this->core->post_save_action(
            $saved ? 'Saved.' : null,
            $saved ? null : "The organization's name could not be saved.",
            $this->links['sharedoutside']
        );

        return $saved;
    }

    /**
     * Nightly maintenance (core Cron, declared in config.php as
     * krepo_prune_external): withdraws a link its creator can no longer
     * vouch for, drops an expired link's sealed token, sweeps long-dead
     * shares and trims old views. See ExternalShares::prune().
     *
     * Step 1 (the creator-check withdrawal) is irreversible, and
     * holds_admin_role() falls back to roles 1 and 2 alone when
     * [Knowledge Repo] Admin has not resolved to a real id — which would
     * fail that check for every plain KR admin and permanently revoke every
     * link they made. So an unresolved role id skips step 1 entirely rather
     * than running it on a check that would answer every row wrong, and the
     * summary says so, so a resolution problem is visible without reading
     * the job log.
     */
    public function cron_prune_external(): string
    {
        $role = (int) ($this->module_config['roles']['[Knowledge Repo] Admin'] ?? 0);

        $result = $this->external()->prune(
            $role > 0 ? fn(array $share): bool => $this->link_creator_may_manage($share) : null
        );

        $withdrawn = $role > 0
            ? "{$result['links_revoked']} link(s) withdrawn (their creator could no longer vouch for them)"
            : 'the creator-check withdrawal was SKIPPED — the [Knowledge Repo] Admin role has not resolved';

        return sprintf(
            'Shared outside: %s, %d expired link(s) had their sealed token dropped, %d share(s) and %d of their '
                . 'view(s) swept after 90 days, %d older view(s) trimmed to a year.',
            $withdrawn,
            $result['links_unsealed'],
            $result['rows_deleted'],
            $result['rows_log_deleted'],
            $result['log_trimmed']
        );
    }

    /* =========================================================================
     * BOOKMARKS
     * ====================================================================== */

    /**
     * Is this article bookmarked by the reader?
     */
    private function is_bookmarked(int $article_id): bool
    {

        if (!$article_id || !$this->me) {
            return false;
        }

        return (bool) $this->db->select(
            "SELECT mdsg_krepo_bookmarks_id FROM mdsg_krepo_bookmarks
              WHERE user_id = :me AND mdsg_krepo_id = :id",
            ['me' => $this->me, 'id' => $article_id],
            1
        );
    }

    /**
     * Add or remove a bookmark, and hand back the button in its new state.
     *
     * Goes through get_article() first, so an article the reader may not see
     * cannot be bookmarked by guessing its id.
     */
    public function ajax_toggle_bookmark($id = 0): string
    {
        if (!$this->signed_in()) {
            return $this->login_prompt();
        }

        //a single argument, not ($get, $post): PostRouter passes
        //method_attribute_to_pass straight through when it is set, and only
        //falls back to the pair when it is not
        $id = (int) $id;
        $article = $this->get_article($id);

        if (!$article) {
            return '';
        }

        if ($this->is_bookmarked($id)) {
            $this->db->delete(
                "DELETE FROM mdsg_krepo_bookmarks WHERE user_id = :me AND mdsg_krepo_id = :id",
                ['me' => $this->me, 'id' => $id]
            );
        } else {
            $this->db->insert(
                "INSERT IGNORE INTO mdsg_krepo_bookmarks (user_id, mdsg_krepo_id) VALUES (:me, :id)",
                ['me' => $this->me, 'id' => $id]
            );
        }

        return $this->bookmark_button($id);
    }

    /**
     * The bookmark toggle, rendered from scratch so the AJAX reply and the page
     * render cannot drift apart.
     */
    private function bookmark_button(int $article_id): string
    {

        $on = $this->is_bookmarked($article_id);

        $class = $on ? 'btn btn-warning' : 'btn btn-default';
        $icon  = $on ? 'fa-bookmark' : 'fa-bookmark-o';
        $label = $on ? 'Bookmarked' : 'Bookmark';
        $title = $on ? 'Remove this from your bookmarks' : 'Keep this in your bookmarks';

        return "<button class='{$class} html_element_post onclick krepo-bookmark'
                        title='" . htmlspecialchars($title) . "'
                        data-targetdiv='#krepo_bookmark'
                        data-useclass='" . htmlspecialchars(__CLASS__) . "'
                        data-usemethod='ajax_toggle_bookmark'
                        data-method_attribute_to_pass='{$article_id}'>
                    <i class='fa {$icon}'></i> {$label}
                </button>";
    }

    /**
     * What to say under the Author field.
     *
     * The warning that matters is about privacy, and it is different in each
     * direction. Editing an article that is ALREADY private, the loss is
     * immediate and certain. Writing a new one, it depends on a checkbox further
     * up the same form — so it is put as a condition rather than a fact, and
     * only to somebody who could still walk into it.
     */
    private function author_field_hint(array $article): string
    {

        if (!empty($article['mdsg_krepo_id'])) {

            return (int) $article['is_private'] === 1
                ? 'This article is private. Handing it to someone else hands over the only copy — unless it is shared with you, it will disappear from your personal folder immediately.'
                : 'Who this article belongs to. They will be able to edit it; the previous author will not, unless they are an administrator.';
        }

        return 'Who the article will belong to. Leave it as yourself unless you are writing this up for somebody else. '
             . "Writing it for someone else? It will be theirs and private; you'll keep Editor access and they'll be told it's there. They decide who else can read it.";
    }

    /**
     * The display name of a user who may be given an article, or null.
     *
     * Answers two questions at once: whether the id is a real, current account,
     * and what to call them in the confirmation. A deleted account is refused —
     * handing an article to one would leave it with an author nobody can reach
     * and, if it were private, no reader at all.
     */
    private function user_for_author(int $user_id): ?string
    {

        if (!$user_id) {
            return null;
        }

        $row = $this->db->select(
            "SELECT u.user_first, u.user_last
               FROM user_registry r
               LEFT JOIN users u ON u.user_id = r.user_id
              WHERE r.user_id = :id AND r.deleted = 0",
            ['id' => $user_id],
            1
        );

        if (!$row) {
            return null;
        }

        $name = trim(($row['user_first'] ?? '') . ' ' . ($row['user_last'] ?? ''));

        return $name !== '' ? $name : 'user ' . $user_id;
    }

    /**
     * The id of the module-owned personal category, created on demand.
     */
    private function personal_category_id(): int
    {

        $cat = $this->db->select(
            "SELECT mdsg_krepo_cats_id FROM mdsg_krepo_cats WHERE title = :t AND deleted = 0",
            ['t' => self::PERSONAL_CATEGORY],
            1
        );

        if (!empty($cat['mdsg_krepo_cats_id'])) {
            return (int) $cat['mdsg_krepo_cats_id'];
        }

        return (int) $this->db->insert(
            "INSERT INTO mdsg_krepo_cats (title, sort_order, is_system) VALUES (:t, 0, 1)",
            ['t' => self::PERSONAL_CATEGORY],
            1
        );
    }

    /**
     * Keep the personal category in step with the private flag.
     *
     * Filed when an article is private, unfiled when it stops being private —
     * otherwise an article made public would keep a personal shelf it no longer
     * belongs on, and the count would be wrong for its author alone, which is
     * the hardest kind of wrong to notice.
     */
    private function sync_personal_category(int $article_id, bool $is_private): void
    {

        if (!$article_id) {
            return;
        }

        $cat_id = $this->personal_category_id();

        if (!$cat_id) {
            return;
        }

        if ($is_private) {
            $this->db->insert(
                "INSERT IGNORE INTO mdsg_krepo_cats_lu (mdsg_krepo_id, mdsg_krepo_cats_id) VALUES (:a, :c)",
                ['a' => $article_id, 'c' => $cat_id]
            );
        } else {
            $this->db->delete(
                "DELETE FROM mdsg_krepo_cats_lu WHERE mdsg_krepo_id = :a AND mdsg_krepo_cats_id = :c",
                ['a' => $article_id, 'c' => $cat_id]
            );
        }
    }

    /* =========================================================================
     * SHARING
     * ====================================================================== */

    /**
     * Email link (3.15.0): tell one or more colleagues about a public article,
     * with an optional note. Each gets the notification and the email. It
     * grants nothing — whoever can read the article can already read it, and
     * the sender is someone who can read but not share it (a manager has the
     * Share dialog), though the handler does not care who sends.
     *
     * Refuses a private article. The recipient could not read it — the link
     * would take them to "that article could not be found", which is worse
     * than not being told about it, and it would leak the title of something
     * meant to be invisible into their notifications.
     *
     * Posts mdsg_krepo_id, share_with[] (the single share_with still works),
     * share_note — never id, which PostRouter would hand over ALONE. Answers
     * the dialog again with a one-line error, or ~reload with the message.
     */
    public function share_article($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return self::share_refusal('Sign in to use the Knowledge Repo.');
        }

        $post    = (array) $post;
        $article = $this->email_link_target($post);

        if (!$article) {
            return self::share_refusal(self::EMAIL_LINK_REFUSAL);
        }

        $id   = (int) $article['mdsg_krepo_id'];
        $note = trim((string) ($post['share_note'] ?? ''));

        //one or more ids, each once, never the sender (the owner is fine)
        $wanted = array_values(array_unique(array_filter(
            array_map('intval', (array) ($post['share_with'] ?? [])),
            fn(int $uid) => $uid > 0 && $uid !== $this->me
        )));

        if (!$wanted) {
            return $this->email_link_dialog($article, 'Choose somebody to send it to.', [], $note);
        }

        if (count($wanted) > self::EMAIL_LINK_MAX) {
            return $this->email_link_dialog($article, 'Choose up to ' . self::EMAIL_LINK_MAX . ' people.', $wanted, $note);
        }

        if (mb_strlen($note) > self::EMAIL_LINK_NOTE_MAX) {
            return $this->email_link_dialog($article, 'Keep the note to ' . number_format(self::EMAIL_LINK_NOTE_MAX) . ' characters.', $wanted, $note);
        }

        //only active, undeleted accounts: an unknown id is dropped, not told
        $bind = [];
        foreach ($wanted as $i => $uid) {
            $bind['u' . $i] = $uid;
        }

        $people = $this->db->select(
            "SELECT r.user_id, r.user_email, u.user_first, u.user_last
               FROM user_registry r
               LEFT JOIN users u ON u.user_id = r.user_id
              WHERE r.deleted = 0 AND r.active = 1
                AND r.user_id IN (:" . implode(', :', array_keys($bind)) . ")",
            $bind
        ) ?: [];

        if (!$people) {
            return $this->email_link_dialog($article, 'Choose somebody to send it to.', [], $note);
        }

        $me_name = $this->sharer_name();

        $content = htmlspecialchars($me_name) . ' has shared the article "'
                 . htmlspecialchars((string) $article['title']) . '" with you.';

        if ($note !== '') {
            $content .= '<br><br>' . nl2br(htmlspecialchars($note));
        }

        $failed = $this->send_link($article, $people, $content, $me_name, $note);

        $count = count($people);
        //names are what people typed: the message is HTML, so escape them
        $message = 'Sent to ' . ($count === 1 ? htmlspecialchars(self::person_name($people[0], 'them')) : $count . ' people') . '.';

        if ($failed) {
            $message .= ' ' . htmlspecialchars(implode(', ', $failed)) . ' will find it in their notifications, but the email could not be sent —'
                      . ' they may have no address on file.';
        }

        $this->core->set_message_success($message);

        return '~reload';
    }

    /** Email link's limits (3.15.0): recipients per send, and the note's length. */
    private const EMAIL_LINK_MAX = 25;
    private const EMAIL_LINK_NOTE_MAX = 1000;

    private const EMAIL_LINK_REFUSAL = 'Only a public article you can read can be emailed.';

    /**
     * fn(array $article, array $people, string $content, string $from, string $note): string[],
     * sending Email link's notification and emails and answering the names of
     * the people whose email failed. Tests replace it; null means one
     * CoreNotifications row for everyone and email_the_share() to each.
     */
    private ?\Closure $link_sender = null;

    /**
     * Tell them: one notification to everyone, then an email each.
     *
     * The notification is saved first, and it is the part that cannot fail.
     * The email is the part that reaches somebody who is not on the site
     * today — so a failure to send is said out loud rather than reported as a
     * clean "Sent to X" that is only half true.
     *
     * @return string[] the names of the people whose email could not be sent
     */
    private function send_link(array $article, array $people, string $content, string $from, string $note): array
    {
        if ($this->link_sender) {
            return ($this->link_sender)($article, $people, $content, $from, $note);
        }

        $id = (int) $article['mdsg_krepo_id'];

        //absolute: a notification is read from anywhere, including an email
        //digest, where a site-relative link resolves against the wrong thing
        (new CoreNotifications($this->core, $this->get, $this->post, $this->session))->add_notification(
            $this->me,
            'An article has been shared with you',
            $content,
            array_map(static fn($p) => (int) $p['user_id'], $people),
            $this->absolute_url('/article/' . $id),
            'Read the article',
            'krepo_share_' . $id . '_' . date('YmdHis')
        );

        $failed = [];

        foreach ($people as $who) {
            if (!$this->email_the_share($who, $article, $from, $note, $id)) {
                $failed[] = self::person_name($who, 'User ' . $who['user_id']);
            }
        }

        return $failed;
    }

    /** First and last name, or the fallback when the account has none. */
    private static function person_name(array $who, string $fallback): string
    {
        return trim(($who['user_first'] ?? '') . ' ' . ($who['user_last'] ?? '')) ?: $fallback;
    }

    /**
     * The article an Email link request names, if this reader may send it:
     * visible to them (get_article()) and public. Null otherwise, all alike.
     */
    private function email_link_target(array $post): ?array
    {
        $id = (int) ($post['mdsg_krepo_id'] ?? 0);

        if ($id <= 0) {
            return null;
        }

        $article = $this->get_article($id);

        return $article && (int) $article['is_private'] === 0 ? $article : null;
    }

    /** The Email link modal (3.15.0), for a reader of a public article. */
    public function ajax_email_link_dialog($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return self::share_refusal('Sign in to use the Knowledge Repo.');
        }

        $article = $this->email_link_target((array) $post);

        if (!$article) {
            return self::share_refusal(self::EMAIL_LINK_REFUSAL);
        }

        return $this->email_link_dialog($article);
    }

    /**
     * The dialog's HTML in its modal form, posting to share_article(). Shown
     * again with an error, keeping who was picked and the note.
     *
     * @param int[] $picked
     */
    private function email_link_dialog(array $article, string $error = '', array $picked = [], string $note = ''): string
    {
        $id = (int) $article['mdsg_krepo_id'];

        //the Share dialog's picker: every active account but the sender
        $people = $this->type_ahead_select(
            'Send to',
            'share_with[]',
            array_map(static fn($n) => htmlspecialchars((string) $n, ENT_QUOTES), $this->share_people_options($this->me)),
            $picked,
            'krepo-email-link-people',
            noselect_label: '',
            allow_multiple: true,
            config_additions: [
                'width'                  => "'100%'",
                'placeholder'            => "'Choose people'",
                'maximumSelectionLength' => (string) self::EMAIL_LINK_MAX,
            ]
        );

        //select_drop() always opens with a blank option; in a multiple
        //select2 it would be a pickable empty chip, so it goes
        $people = str_replace("    <option value=''></option>\n", '', $people);

        $body = Templater::fill_template($this->module_path . '/assets/templates/email-link-dialog.twig', null, [
            'title'    => (string) ($article['title'] ?? ''),
            'error'    => $error,
            'people'   => $people,
            'note'     => $note,
            'note_max' => self::EMAIL_LINK_NOTE_MAX,
            'max'      => self::EMAIL_LINK_MAX,
        ]);

        $fields  = $body;
        $fields .= $this->hidden('useclass', __CLASS__);
        $fields .= $this->hidden('usemethod', 'share_article');
        $fields .= $this->hidden('mdsg_krepo_id', (string) $id);

        return $this->wrap_ajax_form($fields, 'ajax', extra_classes: 'es_ajax_submit krepo-email-link-form', submit_label: 'Send');
    }

    /**
     * Email the person an article has just been shared with.
     *
     * Separate from the notification rather than part of it: CoreNotifications
     * does not send mail, and a notification only works for somebody who comes
     * to the site. Sharing is usually the opposite — you want to put something
     * in front of a person who is not looking.
     *
     * Returns false rather than throwing if there is no address or the send
     * fails. The share itself has already happened and should not be undone by
     * a mail problem; the caller says so in the confirmation.
     */
    private function email_the_share(array $who, array $article, string $from_name, string $note, int $id): bool
    {

        $to_email = trim((string) ($who['user_email'] ?? ''));

        if ($to_email === '') {
            return false;
        }

        $site_name = $this->core->site['site_name'] ?? 'the intranet';

        $body = Templater::fill_template(
            $this->module_path . '/assets/templates/email-share.twig',
            null,
            [
                'to_first'  => $who['user_first'] ?? '',
                'from_name' => $from_name,
                'title'     => $article['title'],
                'note'      => $note,
                'site_name' => $site_name,
                'url'       => $this->absolute_url('/article/' . $id),
            ]
        );

        //the title leads the subject so it is the part that survives a narrow
        //inbox column; who sent it is the first thing in the body
        return Mailer::sendamail2(
            $to_email,
            'Shared with you: ' . $article['title'],
            $body,
            $site_name
        );
    }

    /* =========================================================================
     * WRITES
     * ====================================================================== */

    /** Columns an insert may set beyond the core four, named here so none comes from a caller's keys. */
    private const INSERT_EXTRA = ['secret_field', 'imported_from', 'import_unchecked'];

    /**
     * A new article and its version 1. One write for the editor and the
     * importer, so an import is an ordinary article: search text, revision,
     * the lot. $content must already be SafeHtml::rich()'d.
     */
    private function insert_article(string $title, string $content, int $author, int $private, array $extra = []): int
    {
        $values = ['title' => $title, 'content' => $content, 'user_id' => $author, 'is_private' => $private];

        if ($this->has_search_text()) {
            $values['content_text'] = self::content_to_text($content);
        }
        foreach (self::INSERT_EXTRA as $column) {
            if (array_key_exists($column, $extra) && ($column === 'secret_field' || $this->has_import())) {
                $values[$column] = $extra[$column];
            }
        }

        $columns = array_keys($values);
        $id = (int) $this->db->insert(
            'INSERT INTO mdsg_krepo (' . implode(', ', $columns) . ', date_added)
             VALUES (:' . implode(', :', $columns) . ', NOW())',
            $values,
            1
        );

        if ($id) {
            $this->record_revision($id);
        }

        return $id;
    }

    /** Is the 3.14.0 import schema here? */
    private function has_import(): bool
    {
        return $this->has_column('import_unchecked');
    }

    /**
     * The point for publishing, stamped once for the article's owner (3.18.0).
     * Called after every write that can leave an article public; the ledger's
     * unique key (action, ref, user) makes it first-publish-only, and nothing
     * here takes it back when the article goes private or is deleted.
     */
    private function stamp_published(int $id, int $owner, string $title): void
    {
        if ($id < 1 || $owner < 1) {
            return;
        }

        Points::stamp($this->core, $owner, self::ACTION_PUBLISHED, (string) $id, 'Published: ' . $title);
    }

    /** stamp_published() for an article known only by id: reads it, stamps it if public and undeleted. */
    private function stamp_if_public(int $id): void
    {
        if ($id < 1) {
            return;
        }

        $row = $this->db->select(
            'SELECT mdsg_krepo_id, user_id, title, is_private, deleted FROM mdsg_krepo WHERE mdsg_krepo_id = :id',
            ['id' => $id],
            1
        );

        if (is_array($row) && isset($row['mdsg_krepo_id'])
            && (int) $row['is_private'] === 0 && (int) $row['deleted'] === 0) {
            $this->stamp_published($id, (int) $row['user_id'], (string) $row['title']);
        }
    }

    /**
     * "Looks right" on an imported article: its author (or an admin, on a
     * public one) has checked the conversion. Clears the mark; in a shelf
     * folder it also makes the article shared, which is what the button says.
     */
    public function import_checked($get = [], $post = []): bool
    {
        if (!$this->signed_in()) {
            return $this->refuse_signed_out();
        }

        $id      = (int) ($post['mdsg_krepo_id'] ?? 0);
        $article = $this->get_article($id);

        if (!$article || !$this->can_manage($article) || !$this->has_import()) {
            $this->core->post_save_action(null, 'That article could not be found.', $this->links['index']);

            return false;
        }

        $share = $this->check_import($id);
        $left  = $this->unchecked_imports();
        $done  = $share ? 'Checked and shared: everyone can read it now.' : 'Checked.';

        //where to next. "Looks right, next": the next import still to check,
        //straight away. "…and return to import review": the list of them.
        //Either way, with none left, the article stays on screen.
        $then = (string) ($post['then'] ?? '');
        $to   = $this->links['article'] . '/' . $id;
        if ($then === 'next' || $then === 'review') {
            if ($left === 0) {
                $done .= ' All imports checked.';
            } elseif ($then === 'next' && ($next = $this->next_import($id)) !== null) {
                $to    = $this->links['article'] . '/' . $next;
                $done .= ' ' . $left . ' left to check.';
            } else {
                $to = $this->links['index'] . '?cat=' . self::IMPORTED_CAT;
            }
        }

        $this->core->post_save_action($done, null, $to);

        return true;
    }

    /**
     * Several imports checked at once, from the "Imported, to check" list:
     * the ticked ones, or only the row whose own button was pressed. Each is
     * checked only if this reader may manage it, as Looks right asks.
     */
    public function import_checked_many($get = [], $post = []): bool
    {
        if (!$this->signed_in()) {
            return $this->refuse_signed_out();
        }

        $ids = isset($post['only']) ? [$post['only']] : (array) ($post['ids'] ?? []);
        $ids = array_values(array_unique(array_filter(
            array_map(static fn($id): int => is_numeric($id) ? (int) $id : 0, $ids),
            static fn(int $id): bool => $id > 0
        )));

        $checked = 0;
        $shared  = 0;
        if ($this->has_import()) {
            foreach (array_slice($ids, 0, 500) as $id) {
                $article = $this->get_article($id);
                if (!$article || !$this->can_manage($article) || empty($article['import_unchecked'])) {
                    continue;
                }
                $shared += $this->check_import($id) ? 1 : 0;
                $checked++;
            }
        }

        $left = $this->unchecked_imports();
        $done = $checked === 0 ? null
            : ($checked === 1 ? '1 checked' : $checked . ' checked')
              . ($shared ? ' (' . $shared . ' shared: everyone can read ' . ($shared === 1 ? 'it' : 'them') . ' now)' : '')
              . ($left === 0 ? '. All imports checked.' : '.');

        $this->core->post_save_action(
            $done,
            $checked === 0 ? 'Tick the imports that look right first.' : null,
            $left > 0 ? $this->links['index'] . '?cat=' . self::IMPORTED_CAT : $this->links['index']
        );

        return $checked > 0;
    }

    /** Clear one import's mark; in a shelf folder, share it too. Answers whether it was shared. */
    private function check_import(int $id): bool
    {
        $share = $this->import_shares_on_check($id);

        $this->db->update(
            'UPDATE mdsg_krepo SET import_unchecked = 0' . ($share ? ', is_private = 0' : '') . ' WHERE mdsg_krepo_id = :id',
            ['id' => $id]
        );

        if ($share) {
            $this->sync_personal_category($id, false);
            $this->clear_shares('article', $id);
            $this->stamp_if_public($id);
        }

        return $share;
    }

    /** The next import this reader has still to check: the one imported after $after, else the first. */
    private function next_import(int $after): ?int
    {
        $row = $this->db->select(
            'SELECT k.mdsg_krepo_id FROM mdsg_krepo k
              WHERE k.deleted = 0 AND k.user_id = :imp_me AND k.import_unchecked = 1
              ORDER BY k.mdsg_krepo_id > :after DESC, k.mdsg_krepo_id ASC
              LIMIT 1',
            ['imp_me' => $this->me, 'after' => $after],
            1
        );

        return isset($row['mdsg_krepo_id']) ? (int) $row['mdsg_krepo_id'] : null;
    }

    /**
     * The original a PDF import kept, to show beside it: the link the import
     * itself wrote at the very top ("Original: …"), and only when it points
     * at this site's uploads.
     */
    private function import_original(array $article): ?string
    {
        if (strtolower(pathinfo((string) ($article['imported_from'] ?? ''), PATHINFO_EXTENSION)) !== 'pdf') {
            return null;
        }
        if (preg_match('~^<p><a href="(/assets/uploads/[A-Za-z0-9/_.-]+\.pdf)">Original: ~', (string) ($article['content'] ?? ''), $m) !== 1) {
            return null;
        }

        return str_contains($m[1], '..') ? null : $m[1];
    }

    /** How many of this reader's imports are still to check, $except aside. */
    private function unchecked_imports(int $except = 0): int
    {
        if (!$this->has_import()) {
            return 0;
        }

        return (int) ($this->db->select(
            'SELECT COUNT(*) AS c FROM mdsg_krepo k
              WHERE k.deleted = 0 AND k.user_id = :imp_me AND k.import_unchecked = 1 AND k.mdsg_krepo_id <> :except',
            ['imp_me' => $this->me, 'except' => $except],
            1
        )['c'] ?? 0);
    }

    /** Is the article filed in a shelf folder, so checking it shares it? */
    private function import_shares_on_check(int $id): bool
    {
        return (int) ($this->db->select(
            "SELECT COUNT(*) AS c FROM mdsg_krepo_cats_lu lu
               JOIN mdsg_krepo_cats c ON c.mdsg_krepo_cats_id = lu.mdsg_krepo_cats_id
              WHERE lu.mdsg_krepo_id = :id AND c.deleted = 0 AND c.is_private = 0 AND COALESCE(c.is_system, 0) = 0",
            ['id' => $id],
            1
        )['c'] ?? 0) > 0;
    }

    /** The import columns for a list's SELECT, or stand-ins before 3.14.0 has run. */
    private function import_select(string $alias = 'k'): string
    {
        return $this->has_import()
            ? ", {$alias}.import_unchecked, {$alias}.imported_from"
            : ', 0 AS import_unchecked, NULL AS imported_from';
    }

    /**
     * Save an article, new or existing. Reached through the POST pipeline with
     * useclass/usemethod.
     */
    public function save_article($get = [], $post = []): bool
    {
        if (!$this->signed_in()) {
            return $this->refuse_signed_out();
        }

        $id      = (int) ($post['mdsg_krepo_id'] ?? 0);
        $title   = trim((string) ($post['title'] ?? ''));
        //Any signed-in member of staff may write an article and everyone,
        //admins included, reads it as HTML: cleaned before it is stored, so
        //the row, its revision and content_text all hold the same safe text
        $content = SafeHtml::rich((string) ($post['content'] ?? ''));
        $private = !empty($post['is_private']) ? 1 : 0;
        //Who may read it is the Share dialog's (3.15.0). A form that still
        //carries the privacy and share fields says so with sharing_field=1;
        //without it, a save changes neither, and a new article is private.
        $carries_sharing = ($post['sharing_field'] ?? '') === '1';
        $secret  = (string) ($post['secret_field'] ?? '');
        $cats    = array_filter(array_map('intval', (array) ($post['cats'] ?? [])));

        if ($title === '') {
            $this->core->set_message_error('An article needs a title.');
            header('Location: ' . $this->core->last_url);

            return false;
        }

        if ($id) {

            //re-read rather than trusting the form: the posted id says nothing
            //about whether this user may write to it
            $existing = $this->get_article($id);

            if (!$existing || !$this->can_edit($existing)) {
                $this->core->set_message_error('That article is not yours to edit.');
                header('Location: ' . $this->links['index']);

                return false;
            }

            //Somebody editing through a share changes the words and nothing
            //else. The form does not offer them the rest, and that is not the
            //same as the post not carrying it — so privacy is pinned here and
            //filing, sharing and authorship are skipped below.
            $manager = $this->can_manage($existing);

            if (!$manager || !$carries_sharing) {
                $private = (int) $existing['is_private'];
            }

            $params = [
                'title'        => $title,
                'content'      => $content,
                //the searchable copy is derived here, on the one path that
                //writes content, so it cannot fall out of step with it
                'content_text' => self::content_to_text($content),
                'is_private'   => $private,
                'id'           => $id,
            ];

            //not even rewritten with its own value when the form had no say
            $private_set = $carries_sharing ? ', is_private = :is_private' : '';

            if (!$carries_sharing) {
                unset($params['is_private']);
            }

            $extra = '';

            //a save in the editor is the author having looked at it (3.14.0)
            if ($this->has_import()) {
                $extra .= ', import_unchecked = 0';
            }

            [$secret_write, $secret_value] = $this->secret_to_write($secret, $existing);

            if ($secret_write) {
                $extra .= ', secret_field = :secret_field';
                $params['secret_field'] = $secret_value;
            }

            //Reassigning the author. Admins only, and checked here rather than
            //taken from the form — the field being absent from the page is not
            //the same as the value being absent from the post.
            $reassign = null;
            $owner    = (int) $existing['user_id'];

            if ($this->is_admin && $manager) {
                $wanted = (int) ($post['user_id'] ?? 0);

                if ($wanted
                    && $wanted !== (int) $existing['user_id']
                    && ($reassign = $this->user_for_author($wanted))
                ) {
                    $extra .= ', user_id = :user_id';
                    $params['user_id'] = $wanted;
                    $owner = $wanted;
                }
            }

            //Handing an article to someone else is not a revision of it. Left
            //alone, ON UPDATE current_timestamp would stamp date_modified and
            //the article would claim to have been rewritten on a day nobody
            //touched a word of it — the same false history migration 2.4 had to
            //undo. Setting the column explicitly stops the automatic update, so
            //it is pinned to what it already was, null included.
            if ($reassign
                && !$secret_write
                && $title === (string) $existing['title']
                && $content === (string) $existing['content']
                && $private === (int) $existing['is_private']
            ) {
                $extra .= ', date_modified = :date_modified';
                $params['date_modified'] = $existing['date_modified'];
            }

            //content_text is dropped from the statement on a database that has
            //not had 3.3.2 yet, rather than refusing the save. The migration
            //backfills EVERY row when it runs, so an article written in that
            //window is repaired rather than left behind — and losing the search
            //text for a day is a smaller harm than not being able to save.
            $text_set = $this->has_search_text() ? ', content_text = :content_text' : '';

            if (!$this->has_search_text()) {
                unset($params['content_text']);
            }

            //History: an article older than 3.11.0 gets its version 1 from
            //how it stands BEFORE this save overwrites it
            $history = $this->has_revisions();

            if ($history) {
                $this->seed_revision($id);
            }

            $saved = $this->db->update(
                "UPDATE mdsg_krepo SET title = :title, content = :content{$text_set}{$private_set}{$extra}
                  WHERE mdsg_krepo_id = :id",
                $params
            );

            //A revision is the words: a save that only changed privacy, filing,
            //sharing, tags or the author is not a new version of the article
            if ($saved && $history && (
                $title !== (string) $existing['title']
                || $content !== (string) $existing['content']
                || $secret_write
            )) {
                $this->record_revision($id);
            }

            $saved_message = 'Your changes to "' . $title . '" have been saved.';

            if ($reassign) {
                $saved_message .= ' It now belongs to ' . $reassign . '.';
            }

        } else {

            //An admin can write an article up on somebody else's behalf. Anyone
            //else owns what they write, whatever the post happens to contain.
            $manager  = true;
            $author   = $this->me;
            $reassign = null;
            $created  = true;

            if ($this->is_admin) {
                $wanted = (int) ($post['user_id'] ?? 0);

                if ($wanted
                    && $wanted !== $this->me
                    && ($reassign = $this->user_for_author($wanted))
                ) {
                    $author = $wanted;
                }
            }

            $owner = $author;

            if (!$carries_sharing) {
                $private = 1;
            }

            [$secret_write, $secret_value] = $this->secret_to_write($secret, []);

            $id = $this->insert_article($title, $content, $author, $private, $secret_write ? ['secret_field' => $secret_value] : []);

            $saved_message = '"' . $title . '" has been added.';

            if ($reassign) {
                $saved_message .= ' It belongs to ' . $reassign . '.';
            }
        }

        //Written for somebody else (3.15.0): it is theirs, and private, from
        //the start. The writer keeps an Editor grant so the article they have
        //just written does not vanish from under them; an Editor grant never
        //manages, so who else reads it is the new author's to decide.
        $writer_grant = !empty($created) && $reassign && $private === 1 && (int) $id > 0;

        //Tags are anyone's who may edit the article, a share's editor included:
        //unlike filing, a tag grants nobody anything. Only when the form carried
        //the field — an empty multi-select posts nothing at all, which must
        //clear the tags, while a post from a form without the field must not.
        if (!empty($post['tags_field']) && $this->tags_available()) {
            $this->tags()->set(self::TAG_TABLE, (int) $id, (array) ($post['tags'] ?? []), $this->me);
        }

        if ($manager) {
            $this->set_article_categories((int) $id, $cats);

            //the personal category follows the private flag rather than the
            //form: it is not offered as a checkbox, so set_article_categories()
            //above would otherwise have just removed it
            $this->sync_personal_category((int) $id, $private === 1);

            //Sharing is for private articles. A public one is readable by
            //everyone already, so its grants go rather than lying dormant to
            //come back, unannounced, if it is ever made private again.
            //Only when the form carried the fields (3.15.0): one without them
            //posts no share lists, which would otherwise read as "remove them all".
            if ($carries_sharing && $private === 1) {
                if ($writer_grant) {
                    $post['share_edit_users'] = array_merge((array) ($post['share_edit_users'] ?? []), [$this->me]);
                }
                $added = $this->save_shares('article', (int) $id, $post, $owner);
                //the writer's own grant is not news to them
                $this->notify_new_grantees('article', (int) $id, $title, array_values(array_diff($added, [$this->me])));
            } elseif ($carries_sharing) {
                $this->clear_shares('article', (int) $id);
            } elseif ($writer_grant) {
                //only the writer's grant: nothing else this post carries is a share
                $this->save_shares('article', (int) $id, ['share_edit_users' => [$this->me]], $owner);
            }
        }

        //the new author is told it is there, never the saver
        if (!empty($created) && $reassign) {
            $this->tell_the_author((int) $id, $title, $owner);

            if ($writer_grant) {
                $saved_message .= ' It is private; you have Editor access, and they decide who else can read it.';
            }
        } elseif (empty($created) && $reassign) {
            //an existing article changing hands: the writer keeps no grant
            //here (privacy and access are unchanged by a handover), so there
            //is nothing to tell them beyond the one-line notice above
            $this->tell_the_author((int) $id, $title, $owner, true);
        }

        //the first save that leaves it public earns its point (3.18.0)
        if ($private === 0) {
            $this->stamp_published((int) $id, (int) $owner, $title);
        }

        //Where to land afterwards. Normally the article itself — but a private
        //article handed to somebody else, and not shared back, is one this
        //person can no longer open, and sending them to it would answer a
        //successful save with "that article is not yours". The shelf is the
        //honest destination. Asked of visibility itself, not worked out here,
        //so a share back to the writer counts.
        $still_visible = (bool) $this->get_article((int) $id);

        //Written for someone else AND private: it is theirs from this moment.
        //Better said plainly than discovered by clicking the link in the
        //message and being told the article is not theirs.
        if (!$still_visible) {
            $saved_message .= ' Because it is private, you can no longer read it.';
        }

        $redirect      = $still_visible
            ? $this->links['article'] . '/' . $id
            : $this->links['index'];

        //post_save_action() exits; a bare header() would let the request carry
        //on and render a page that consumes the message before the browser has
        //followed the redirect
        $this->core->post_save_action($saved_message, null, $redirect);

        return true;
    }

    /* =========================================================================
     * IMPORTING FILES (3.14.0)
     *
     * A file dropped on a folder (or picked with "Import files...") becomes a
     * private article in that folder, marked import_unchecked until its author
     * has looked at it. One file per request: the page sends a drop's files one
     * after another, so PHP's limits apply per file and a bad one fails alone.
     * Importer converts; this stores the pictures, saves and files.
     * ====================================================================== */

    /** Where an import's pictures go, under uploads. */
    private const IMPORT_FOLDER = 'krepo';

    /** fn(string $bytes, string $ext): ?string, the stored URL. Tests replace it; null means CoreUploads. */
    private ?\Closure $import_image_store = null;

    /** fn(string $url, int $max_bytes): ?string, a picture on the web. Tests replace it; null means Export::fetch_image(). */
    private ?\Closure $import_fetch = null;

    /**
     * What one imported page may make the server fetch: Export's own limits
     * for an export (25 pictures, 5 MB each, 20 MB in all), plus a time limit,
     * since this runs inside one request.
     */
    private const IMPORT_FETCH_IMAGES  = 25;
    private const IMPORT_FETCH_EACH    = 5 * 1024 * 1024;
    private const IMPORT_FETCH_TOTAL   = 20 * 1024 * 1024;
    private const IMPORT_FETCH_SECONDS = 20;

    public function ajax_import_file($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return $this->json(['ok' => false, 'error' => 'Sign in to use the Knowledge Repo.', 'signed_out' => true]);
        }

        $file = $_FILES['file'] ?? null;
        if (!is_array($file) || is_array($file['name'] ?? null)) {
            return $this->json(['ok' => false, 'error' => "The file didn't arrive. Try again."]);
        }

        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE || (int) ($file['size'] ?? 0) > Importer::max_bytes()) {
            return $this->json(['ok' => false, 'error' => Importer::too_big((int) ($file['size'] ?? 0))]);
        }
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            return $this->json(['ok' => false, 'error' => "The file didn't arrive. Try again."]);
        }

        //refused by name before a byte of it is read
        $refusal = Importer::refusal_for(Importer::extension((string) $file['name']));
        if ($refusal !== null) {
            return $this->json(['ok' => false, 'error' => $refusal]);
        }

        //Running out of memory or time is a fatal no catch can hold; a hostile
        //or enormous file must still get an answer, not a broken page. The
        //importer's own budgets are the defence; this is the backstop:
        // - while it runs, errors are logged, not shown (a debug host shows
        //   them, and "Fatal error: …" before the JSON is no answer);
        // - room is set aside, freed first, so a fatal on the last few bytes
        //   still has the memory to answer;
        // - the status line is put back to 200 itself: a SAPI that wrote the
        //   fatal's 500 line (the CLI server) keeps it past http_response_code()
        $importing = true;
        $reserve   = str_repeat(' ', self::IMPORT_RESERVE);
        $shown     = ini_get('display_errors');
        $logged    = ini_get('log_errors');
        @ini_set('display_errors', '0');
        @ini_set('log_errors', '1');
        register_shutdown_function(static function () use (&$importing, &$reserve): void {
            $reserve = null;
            $answer  = $importing ? self::import_fatal_answer(error_get_last()) : null;
            if ($answer === null) {
                return;
            }
            while (ob_get_level() > 0) {
                @ob_end_clean();
            }
            if (!headers_sent()) {
                $protocol = (string) ($_SERVER['SERVER_PROTOCOL'] ?? '');
                header((preg_match('~^HTTP/\d(\.\d)?$~', $protocol) === 1 ? $protocol : 'HTTP/1.1') . ' 200 OK', true, 200);
                http_response_code(200);
                header('Content-Type: application/json');
            }
            echo $answer;
        });

        try {
            return $this->json($this->import_bytes(
                (string) file_get_contents((string) $file['tmp_name']),
                (string) $file['name'],
                (int) ($post['folder'] ?? 0)
            ));
        } finally {
            $importing = false;
            $reserve   = null;
            @ini_set('display_errors', $shown === false ? '' : $shown);
            @ini_set('log_errors', $logged === false ? '' : $logged);
        }
    }

    /** Memory set aside while an import runs, freed first if it dies, so the answer has room. */
    private const IMPORT_RESERVE = 1024 * 1024;

    /** What to answer when an import dies of a fatal error: memory or time run out. Null for anything else. */
    public static function import_fatal_answer(?array $error): ?string
    {
        if ($error === null || !in_array($error['type'] ?? 0, [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            return null;
        }
        $message = (string) ($error['message'] ?? '');
        if (!str_contains($message, 'Allowed memory size') && !str_contains($message, 'Maximum execution time')) {
            return null;
        }

        return (string) json_encode(['ok' => false, 'error' => Importer::TOO_COMPLEX_TO_IMPORT]);
    }

    /**
     * Convert, store the pictures, save private and marked, file. Nothing is
     * saved unless the conversion worked; a picture that will not store is
     * left out and counted.
     *
     * @return array{ok: bool, id?: int, title?: string, url?: string, note?: string, error?: string}
     */
    private function import_bytes(string $bytes, string $file_name, int $folder): array
    {
        try {
            $result = Importer::convert($bytes, $file_name, $this->import_fetcher());
        } catch (ImportRefused $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        //$folder is only a request: checked against the real filing rule before
        //it is used for anything, or its "(2)" / share-count answers would leak
        //whether another user's private folder holds a title, and how shared it is
        $requested = $folder;
        $folder    = $folder > 0 && $this->may_file_in($folder) ? $folder : 0;
        $refused   = $requested > 0 && $folder === 0;

        $html    = $result->html;
        $skipped = $result->skipped_images;
        foreach ($result->images as $i => $image) {
            $url  = $this->store_import_image($image['bytes'], $image['ext']);
            $find = '~<img src="' . preg_quote(Importer::IMAGE_TOKEN, '~') . $i . '" alt=""(?: width="(\d+)")?>~';
            if ($url === null) {
                $skipped++;
                $html = (string) preg_replace($find, '', $html);
            } else {
                //shown at the width it had in the document, as the editor's own
                //resize does: this placement's own width, else the picture's
                $html = (string) preg_replace_callback($find, static function (array $m) use ($url, $image): string {
                    $width = (int) (($m[1] ?? '') !== '' ? $m[1] : ($image['width'] ?? 0));

                    return '<img src="' . htmlspecialchars($url, ENT_QUOTES) . '" alt=""' . ($width > 0 ? ' style="width: ' . $width . 'px"' : '') . '>';
                }, $html);
            }
        }

        //a PDF's own layout is often the point of it: the file itself is kept
        //and linked at the top, above what could be read out of it
        $notes = $result->notes;
        if ($result->keep_original) {
            $name = basename(str_replace('\\', '/', $file_name));
            $url  = $this->store_import_image($bytes, Importer::extension($name), $name);
            if ($url !== null) {
                $html = '<p><a href="' . htmlspecialchars($url, ENT_QUOTES) . '">Original: '
                    . htmlspecialchars($name, ENT_QUOTES) . '</a></p>'
                    //a scan's note says where to look, now that there is somewhere
                    . str_replace(Importer::SCAN_NOTE, substr(Importer::SCAN_NOTE, 0, -4) . ' The original is linked above.</p>', $html);
            } else {
                $notes[] = "the original file couldn't be kept";
            }
        }

        $content = SafeHtml::rich($html);
        $title   = $this->unique_import_title($result->title, $folder);

        $id = $this->insert_article($title, $content, $this->me, 1, [
            'imported_from'    => mb_substr(basename(str_replace('\\', '/', $file_name)), 0, 255),
            'import_unchecked' => 1,
        ]);
        if (!$id) {
            return ['ok' => false, 'error' => "Couldn't save the article. Try again."];
        }

        if ($folder > 0) {
            $this->file_article($id, $folder);
        }
        $this->sync_personal_category($id, true);

        if ($skipped) {
            $notes[] = $skipped === 1 ? '1 picture skipped' : "{$skipped} pictures skipped";
        }
        $shared = $folder > 0 ? count($this->get_shares('category', $folder)) : 0;
        if ($shared) {
            $notes[] = 'shared with ' . ($shared === 1 ? '1 person or role' : "{$shared} people or roles") . ' through this folder';
        }
        if ($refused) {
            $notes[] = "kept in My Personal Articles: you can't file in that folder";
        }

        return ['ok' => true, 'id' => $id, 'title' => $title, 'url' => $this->links['article'] . '/' . $id, 'note' => implode(" \u{B7} ", $notes)];
    }

    /**
     * The importer's way to a picture on the web: Export::fetch_image() (public
     * addresses only, pinned, redirects re-checked, a byte cap while reading),
     * inside a budget for the whole file. Past the budget a picture is simply
     * not fetched, and so is counted as skipped.
     */
    private function import_fetcher(): \Closure
    {
        $fetch   = $this->import_fetch ?? static fn(string $url, int $max): ?string => Export::fetch_image($url, $max);
        $count   = 0;
        $bytes   = 0;
        $started = microtime(true);

        return static function (string $url) use ($fetch, &$count, &$bytes, $started): ?string {
            $left = self::IMPORT_FETCH_TOTAL - $bytes;
            if ($count >= self::IMPORT_FETCH_IMAGES || $left <= 0 || microtime(true) - $started > self::IMPORT_FETCH_SECONDS) {
                return null;
            }

            $count++;
            $answer = $fetch($url, min(self::IMPORT_FETCH_EACH, $left));
            $bytes += strlen((string) $answer);

            return $answer;
        };
    }

    /** A picture (or a kept original) stored under uploads; $name is what core_files records. */
    private function store_import_image(string $bytes, string $ext, string $name = ''): ?string
    {
        if ($this->import_image_store !== null) {
            return ($this->import_image_store)($bytes, $ext, $name);
        }

        //under a random name: uploads are public, and an imported original
        //is shared only with whom the article is
        $name  = $name !== '' ? $name : 'imported.' . $ext;
        $saved = (new CoreUploads($this->core))->store($bytes, $name, self::IMPORT_FOLDER, random: true);

        return $saved['url'] ?? null;
    }

    /**
     * "Notes", or "Notes (2)", "Notes (3)"... when that title is already filed
     * there. $folder must already be checked (may_file_in()) or 0 — a 0 falls
     * back to the personal folder, a single shared system row that holds every
     * user's private articles, so that query is further narrowed to this
     * user's own rows or "(2)" would reveal whether someone else already has
     * that title.
     */
    private function unique_import_title(string $title, int $folder): string
    {
        $personal = $folder <= 0;
        $folder   = $personal ? $this->personal_category_id() : $folder;
        $try      = $title;

        for ($n = 2; $n < 100; $n++) {
            $params = ['folder' => $folder, 'title' => $try];
            $sql    = "SELECT COUNT(*) AS c FROM mdsg_krepo k
                   JOIN mdsg_krepo_cats_lu lu ON lu.mdsg_krepo_id = k.mdsg_krepo_id AND lu.mdsg_krepo_cats_id = :folder
                  WHERE k.deleted = 0 AND k.title = :title";

            if ($personal) {
                $sql .= ' AND k.user_id = :me';
                $params['me'] = $this->me;
            }

            $taken = (int) ($this->db->select($sql, $params, 1)['c'] ?? 0);

            if (!$taken) {
                return $try;
            }
            $try = $title . ' (' . $n . ')';
        }

        return $try;
    }

    /**
     * Replace an article's categories with the given set.
     */
    private function set_article_categories(int $id, array $cat_ids): void
    {

        if (!$id) {
            return;
        }

        //Only within the categories this user may file under. That set is both
        //what the form offered and what they may change: filing an article
        //under someone else's private category shares it, so a forged id is
        //refused, and a filing THEY cannot see or change — a shared folder
        //they have since lost edit on — is left where it is rather than
        //silently removed by a form that never showed it.
        [$fileable, $params] = $this->category_fileable_sql('c');

        $allowed = array_map('intval', array_column($this->db->select(
            "SELECT c.mdsg_krepo_cats_id FROM mdsg_krepo_cats c WHERE c.deleted = 0 AND {$fileable}",
            $params
        ) ?: [], 'mdsg_krepo_cats_id'));

        if (!$allowed) {
            return;
        }

        $holders = [];
        $del     = ['id' => $id];

        foreach ($allowed as $i => $cat_id) {
            $holders[] = ':c' . $i;
            $del['c' . $i] = $cat_id;
        }

        $this->db->delete(
            "DELETE FROM mdsg_krepo_cats_lu WHERE mdsg_krepo_id = :id AND mdsg_krepo_cats_id IN (" . implode(', ', $holders) . ')',
            $del
        );

        foreach (array_intersect(array_unique($cat_ids), $allowed) as $cat_id) {
            $this->db->insert(
                "INSERT IGNORE INTO mdsg_krepo_cats_lu (mdsg_krepo_id, mdsg_krepo_cats_id) VALUES (:id, :cat)",
                ['id' => $id, 'cat' => $cat_id]
            );
        }
    }

    /**
     * Soft-delete an article. Same permission question as editing one.
     */
    public function delete_article($id): bool
    {
        if (!$this->signed_in()) {
            return $this->refuse_signed_out();
        }

        $id = (int) $id;
        $article = $this->get_article($id);

        if (!$article || !$this->can_manage($article)) {
            $this->core->set_message_error('That article is not yours to remove.');
            header('Location: ' . $this->links['index']);

            return false;
        }

        $done = $this->db->update("UPDATE mdsg_krepo SET deleted = 1 WHERE mdsg_krepo_id = :id", ['id' => $id]);

        //post_save_action(), not set_message_* followed by header(): it exits.
        //A bare header() lets execution carry on and render a page nobody sees,
        //and that render calls get_message(), which unsets the message — so the
        //acknowledgment is consumed before the browser follows the redirect
        //and the reader is left with an empty green bar.
        //
        //Name the article back, too: "the article has been removed" tells you
        //nothing about which one went.
        $this->core->post_save_action(
            $done ? '"' . $article['title'] . '" has been removed.' : null,
            $done ? null : 'The article could not be removed.',
            $this->links['index']
        );

        return (bool) $done;
    }

    /**
     * Save a category.
     *
     * Two kinds, told apart by the form rather than guessed: kind=private is a
     * private category of the poster's own, open to anyone; anything else is a
     * shelf category, admin only. A category never changes kind — a shelf
     * category made private would suddenly share every private article anyone
     * had filed there with whoever it was then shared with.
     */
    public function save_category($get = [], $post = []): bool
    {
        if (!$this->signed_in()) {
            return $this->refuse_signed_out();
        }

        $title   = trim((string) ($post['title'] ?? ''));
        $id      = (int) ($post['mdsg_krepo_cats_id'] ?? 0);
        $private = ($post['kind'] ?? '') === 'private';

        if ($title === '') {
            $this->core->post_save_action(null, 'A folder needs a name.', $this->core->last_url ?: $this->links['categories']);

            return false;
        }

        if ($private) {
            return $this->save_private_category($id, $title, $post);
        }

        if (!$this->is_admin) {
            $this->core->set_message_error('You do not have permission to manage community folders.');

            return false;
        }

        //where it goes (3.12.0): checked against the shelf's own tree
        $parent = (int) ($post['parent_id'] ?? 0);
        if ($this->has_folders()) {
            $problem = $this->placement_problem(['mdsg_krepo_cats_id' => $id, 'is_private' => 0, 'user_id' => null], $parent);
            if ($problem !== null) {
                $this->core->post_save_action(null, $problem, $this->links['categories']);

                return false;
            }
        }

        if ($id) {
            $this->db->update(
                "UPDATE mdsg_krepo_cats SET title = :title WHERE mdsg_krepo_cats_id = :id"
                . ($this->has_sharing() ? ' AND is_private = 0' : ''),
                ['title' => $title, 'id' => $id]
            );
        } elseif ($this->has_folders()) {
            $this->db->insert(
                "INSERT INTO mdsg_krepo_cats (title, parent_id) VALUES (:title, :parent)",
                ['title' => $title, 'parent' => $parent ?: null]
            );
        } else {
            $this->db->insert(
                "INSERT INTO mdsg_krepo_cats (title) VALUES (:title)",
                ['title' => $title]
            );
        }

        $this->core->set_message_success('Folders updated.');
        header('Location: ' . $this->links['categories']);

        return true;
    }

    /** The private half of save_category(). */
    private function save_private_category(int $id, string $title, array $post): bool
    {

        if (!$this->has_sharing()) {
            $this->core->post_save_action(null, 'Private folders are not available until the Knowledge Repo has been updated.', $this->links['categories']);

            return false;
        }

        //where it goes (3.12.0): only among the poster's own private folders
        $parent  = (int) ($post['parent_id'] ?? 0);
        $folders = $this->has_folders();
        if ($folders) {
            $problem = $this->placement_problem(['mdsg_krepo_cats_id' => $id, 'is_private' => 1, 'user_id' => $this->me], $parent);
            if ($problem !== null) {
                $this->core->post_save_action(null, $problem, $this->links['categories']);

                return false;
            }
        }

        if ($id) {
            $cat = $this->get_category($id);

            if (!$cat || (int) $cat['is_private'] !== 1 || !$this->can_manage_category($cat)) {
                $this->core->post_save_action(null, 'That folder is not yours to change.', $this->links['categories']);

                return false;
            }

            $this->db->update(
                "UPDATE mdsg_krepo_cats SET title = :title" . ($folders ? ', parent_id = :parent' : '') . " WHERE mdsg_krepo_cats_id = :id",
                ['title' => $title, 'id' => $id] + ($folders ? ['parent' => $parent ?: null] : [])
            );
        } else {
            $id = (int) $this->db->insert(
                "INSERT INTO mdsg_krepo_cats (title, user_id, is_private" . ($folders ? ', parent_id' : '') . ")
                 VALUES (:title, :me, 1" . ($folders ? ', :parent' : '') . ")",
                ['title' => $title, 'me' => $this->me] + ($folders ? ['parent' => $parent ?: null] : []),
                1
            );
        }

        //only a form carrying the share fields changes the grants (3.15.0);
        //the Share dialog does it otherwise
        if (($post['sharing_field'] ?? '') === '1') {
            $this->notify_new_grantees('category', $id, $title, $this->save_shares('category', $id, $post, $this->me));
        }

        $this->core->post_save_action('"' . $title . '" has been saved.', null, $this->links['categories']);

        return true;
    }

    /**
     * Soft-delete a category. The articles filed under it are untouched; they
     * simply stop being filed there.
     */
    public function delete_category($id): bool
    {
        if (!$this->signed_in()) {
            return $this->refuse_signed_out();
        }

        $cat = $this->get_category((int) $id);

        if (!$cat || !$this->can_manage_category($cat)) {
            $this->core->post_save_action(null, 'That folder cannot be removed.', $this->links['categories']);

            return false;
        }

        $id = (int) $cat['mdsg_krepo_cats_id'];

        //What was inside moves up a level (3.12.0): its folders to its
        //parent (or the top), its articles filed in its parent as well as
        //wherever else they are. Nothing in it is lost with it.
        if ($this->has_folders()) {
            $parent = (int) ($cat['parent_id'] ?? 0);
            $this->db->update(
                'UPDATE mdsg_krepo_cats SET parent_id = :parent WHERE parent_id = :id AND deleted = 0',
                ['parent' => $parent ?: null, 'id' => $id]
            );
            if ($parent) {
                $this->db->insert(
                    'INSERT IGNORE INTO mdsg_krepo_cats_lu (mdsg_krepo_id, mdsg_krepo_cats_id)
                     SELECT mdsg_krepo_id, :parent FROM mdsg_krepo_cats_lu WHERE mdsg_krepo_cats_id = :id',
                    ['parent' => $parent, 'id' => $id]
                );
            }
        }

        $this->db->update("UPDATE mdsg_krepo_cats SET deleted = 1 WHERE mdsg_krepo_cats_id = :id", ['id' => $id]);
        $this->db->delete("DELETE FROM mdsg_krepo_cats_lu WHERE mdsg_krepo_cats_id = :id", ['id' => $id]);
        $this->clear_shares('category', $id);

        $this->core->post_save_action(
            '"' . $cat['title'] . '" has been removed. The articles filed under it were kept'
            . ((int) $cat['is_private'] === 1
                ? ', and anyone who could read them only through this folder no longer can.'
                : '.'),
            null,
            $this->links['categories']
        );

        return true;
    }

    /**
     * One category this user can see, with its article count, or [].
     */
    private function get_category(int $id): array
    {

        if (!$id) {
            return [];
        }

        [$cat_visible, $params] = $this->category_visible_sql('c');

        $cat = $this->db->select(
            "SELECT c.*, (SELECT COUNT(*) FROM mdsg_krepo_cats_lu lu WHERE lu.mdsg_krepo_cats_id = c.mdsg_krepo_cats_id) AS article_count
               FROM mdsg_krepo_cats c
              WHERE c.mdsg_krepo_cats_id = :id AND c.deleted = 0 AND {$cat_visible}",
            ['id' => $id] + $params,
            1
        );

        if (empty($cat['mdsg_krepo_cats_id'])) {
            return [];
        }

        $cat['is_private'] = (int) ($cat['is_private'] ?? 0);

        return $cat;
    }

    /**
     * May this user rename, share or remove this category?
     *
     * A private one: its owner, and nobody else — an edit share lets you file
     * into it, not decide who it reaches. A shelf one: an admin, unless the
     * module owns it (removing the personal category would unfile everybody's
     * private articles at once).
     */
    private function can_manage_category(array $cat): bool
    {

        if (!empty($cat['is_system'])) {
            return false;
        }

        if ((int) ($cat['is_private'] ?? 0) === 1) {
            return (int) ($cat['user_id'] ?? 0) === $this->me;
        }

        return $this->is_admin;
    }

    /* =========================================================================
     * FORMS AND CHROME
     * ====================================================================== */

    /**
     * The add / edit form.
     */
    private function article_form(array $article = []): string
    {

        $article['mdsg_krepo_id'] = $article['mdsg_krepo_id'] ?? '';
        $article['title']         = $article['title'] ?? '';
        $article['content']       = $article['content'] ?? '';
        $article['user_id']       = $article['user_id'] ?? $this->me;
        $article['secret']        = $article['secret'] ?? self::open_secret(null, null);

        $secret_hint = 'This field is for sensitive things like passwords that get encrypted in the database.';

        //open_secret() explains why this is not the same as "no secret"
        if (!$article['secret']['readable']) {
            $secret_hint .= ' <strong>A secret is stored, but this server cannot decrypt it.</strong>'
                          . ' Leave the box empty to keep it, or type a new one to replace it.';
        }

        $on = array_column($article['categories'] ?? [], 'mdsg_krepo_cats_id');

        //Somebody editing through a share gets the words and nothing else —
        //see save_article(), which enforces the same line.
        $manager = !$article['mdsg_krepo_id'] || $this->can_manage($article);

        //The categories this user may file under (category_fileable_sql()).
        //System categories are not among them: the personal one follows the
        //private flag, which the Share dialog sets, not a checkbox here that
        //would only mislead by overriding itself on save. Titles escaped:
        //checkboxes() prints labels raw, and a private category is named by
        //whoever made it.
        $cats         = [];
        $any_shared   = false;
        [$fileable, $fparams] = $this->category_fileable_sql('c');

        //as a tree (3.12.0): shelf folders, then private, each nested under
        //its parent — or at the top when its parent is not fileable here
        $fileable_rows = $this->db->select(
            "SELECT c.mdsg_krepo_cats_id, c.title, c.sort_order, c.is_system, c.user_id,
                    " . ($this->has_folders() ? 'c.parent_id' : 'NULL AS parent_id') . ",
                    " . ($this->has_sharing() ? 'c.is_private' : '0') . " AS is_private
               FROM mdsg_krepo_cats c
              WHERE c.deleted = 0 AND {$fileable}",
            $fparams
        ) ?: [];
        $fileable_tree = new FolderTree($fileable_rows);
        $ordered = array_merge(
            $fileable_tree->flat(static fn(array $r): bool => (int) $r['is_private'] === 0),
            $fileable_tree->flat(static fn(array $r): bool => (int) $r['is_private'] === 1)
        );

        foreach ($ordered as $cat) {
            $label = str_repeat('<span class="krepo-indent" aria-hidden="true"></span>', (int) $cat['depth'])
                   . htmlspecialchars((string) $cat['title']);

            if ((int) $cat['is_private'] === 1) {
                $label     .= ' <i class="fa fa-lock krepo-lock" title="A private folder"></i>';
                $any_shared = true;
            }

            $cats[$cat['mdsg_krepo_cats_id']] = $label;
        }

        $cats_hint = $any_shared
            ? 'Filing a private article in a private folder (<i class="fa fa-lock"></i>) shares it with '
              . 'everyone that folder is shared with.'
            : null;

        $temp = [
            'links'     => $this->links,
            'classname' => __CLASS__,
            'heading'   => $article['mdsg_krepo_id'] ? 'Edit article' : 'New article',
            'id'        => $this->hidden('mdsg_krepo_id', $article['mdsg_krepo_id'], 'mdsg_krepo_id'),
            'title'     => $this->text('Title', 'title', htmlspecialchars((string) $article['title']), 'title', 1),
            //cleaned (get_article() did that), then escaped INTO the textarea:
            //text_area() prints its value raw, and an attribute carrying
            //"</textarea>" would otherwise end the field and run what follows
            'content'   => $this->text_area('Article', 'content', (string) $article['content'], 'content', wysiwyg: true),
            //escaped here: text_area() prints its value raw, and a plain
            //textarea (unlike the editor above) would render markup as markup.
            //Omitted until 3.4.0 has run, so nobody types into a box that
            //save_article() would then quietly drop.
            'secret'    => $this->has_column('secret_field')
                ? $this->text_area(
                    'Secret Field',
                    'secret_field',
                    htmlspecialchars($article['secret']['value']),
                    'secret_field',
                    extra_styles: ' min-height: 5em; font-family: monospace;',
                    wysiwyg: false,
                    verbiage: $secret_hint,
                    extra_attributes: 'autocomplete="off" spellcheck="false" rows="3"'
                )
                : '',
            'tags'      => $this->tag_field($article['tags'] ?? []),
            'cats'      => $manager && $cats
                ? $this->checkboxes('Folders', 'cats', $cats, $on) . ($cats_hint ? "<span class='label-info'>{$cats_hint}</span>" : '')
                : '',
            //said to an editor so the missing controls read as deliberate
            'editor_note' => $manager ? '' : 'This article was shared with you to edit. Its author decides who can read it, where it is filed and whether it stays private.',
            //Admins only. On an existing article the field is offered for
            //anything an admin can open, which get_article() has already limited
            //to what they may see — so somebody else's private article can never
            //appear here to be reassigned. On a new one it decides who the
            //article belongs to from the start, which is for writing something
            //up on behalf of a colleague.
            'author'    => $this->is_admin && $manager
                ? $this->user_drop(
                    'Author',
                    'user_id',
                    (int) $article['user_id'],
                    'user_id',
                    verbiage: $this->author_field_hint($article)
                )
                : '',
            'cancel'    => $article['mdsg_krepo_id']
                ? $this->links['article'] . '/' . $article['mdsg_krepo_id']
                : $this->links['index'],
        ];

        return Templater::fill_template($this->module_path . '/assets/templates/form-article.twig', null, $temp);
    }

    /**
     * Wrap content in the module's own page furniture.
     */
    private function page(string $content, string $search = self::SEARCH_PANEL): string
    {

        //panel is the default on purpose: a route added later gets a search box
        //that WORKS rather than one that silently does nothing, which is the
        //failure this argument exists to stop repeating.
        $temp = [
            'content'   => $content,
            'links'     => $this->links,
            'is_admin'  => $this->is_admin,
            'classname' => __CLASS__,
            'search'    => [
                'box'       => $search !== self::SEARCH_OFF,
                'panel'     => $search === self::SEARCH_PANEL,
                'useclass'  => __CLASS__,
                //the shelf's box refills the shelf, so an empty query there
                //means "show everything again". The panel has no shelf behind
                //it, so the same reply would drop the whole repo between the
                //header and the article being read — a different method.
                'usemethod' => $search === self::SEARCH_PANEL ? 'ajax_search_panel' : 'ajax_search',
                //string, not int: 'bookmarks' is a category here too
                'cat'       => (string) ($this->get['cat'] ?? ''),
                'tag'       => $this->tag_filter($this->get)['slug'] ?? '',
                //what a link searched for (?q=, the widget's "N more folders"),
                //so the box says what the shelf below it is showing
                'q'         => $search === self::SEARCH_SHELF ? ListView::query($this->get) : '',
            ],
            //importing files (3.14.0): the rules the page checks before sending
            'import'    => [
                'max_bytes' => Importer::max_bytes(),
                'max_files' => Importer::MAX_FILES,
                'formats'   => Importer::FORMATS,
                'refusals'  => Importer::REFUSALS,
            ],
        ];

        return Templater::fill_template($this->module_path . '/assets/templates/page.twig', null, $temp);
    }

    /* =========================================================================
     * DASHBOARD WIDGET
     * =========================================================================
     * Registered in Dashboard_widgets with use_class = this class and
     * use_method = 'widget'. The dashboard renders the row as an empty div
     * carrying 'html_element_post onload', so this method is reached through
     * PostRouter as an AJAX call, not as part of the dashboard's own render.
     *
     * Two consequences worth keeping in mind when editing this:
     *
     * 1. The module's CSS and JS are registered by set_module_config() during
     *    THIS request, which is the AJAX one — far too late for the dashboard
     *    page that has already been sent. The widget template therefore carries
     *    its own <link> and <script>, the same way the Tasks and Desk
     *    Reservations widgets do.
     * 2. A PHP notice here is echoed into the AJAX body on the dev and test
     *    hosts, where display_errors is on, and the dashboard silently shows an
     *    empty widget. Nothing in here may assume a key exists.
     * ====================================================================== */

    /**
     * The widget: title, live search, and a button to write an article.
     *
     * Reading is open to anyone with an account, so there is no role test — but
     * a signed-out request has no user to scope the search by, and
     * visibility_sql() would compare is_private against user 0. Return nothing
     * rather than run that.
     */
    public function widget($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return '';
        }

        if (!$this->me) {
            return '';
        }

        $temp = [
            'module_folder' => $this->modules_folder . '/' . $this->module_name,
            'url'        => $this->links['index'] ?? '',
            'write_url'  => $this->links['write'] ?? '',
            'results'    => $this->widget_initial(),
            'search'     => [
                'useclass'  => __CLASS__,
                'usemethod' => 'ajax_widget_search',
            ],
        ];

        return Templater::fill_template(
            $this->module_path . '/assets/templates/widget.twig',
            null,
            $temp
        );
    }

    /**
     * What the widget shows before anyone has searched, and again whenever the
     * box is cleared: the articles most recently written or revised, among
     * those this person can see. A repo they can see nothing in falls back to
     * the prompt.
     */
    private function widget_initial(): string
    {

        $rows = $this->recent_rows(self::WIDGET_RECENT);

        if (!$rows) {
            return $this->widget_prompt();
        }

        return Templater::fill_template(
            $this->module_path . '/assets/templates/content-widget-list.twig',
            null,
            [
                'links'  => $this->links,
                'rows'   => $rows,
                'frag'   => '',
                'recent' => true,
            ]
        );
    }

    /**
     * The newest $limit articles by whichever came last, writing or revising,
     * under the shared visibility rule — so a private article only appears to
     * its author and the people it is shared with, exactly as in a search.
     * Undated articles sort last. Read by the widget and by the shelf.
     */
    private function recent_rows(int $limit): array
    {

        [$visible, $params] = $this->visibility_sql();

        $params['widget_me'] = $this->me;

        return $this->db->select(
            "SELECT k.mdsg_krepo_id, k.title, k.is_private, k.user_id = :widget_me AS is_mine,
                    u.user_first, u.user_last,
                    " . self::TOUCHED_SQL . " AS touched,
                    " . self::IS_EDITED_SQL . " AS is_edited
                    " . $this->import_select() . "
               FROM mdsg_krepo k
               LEFT JOIN users u ON u.user_id = k.user_id
              WHERE {$visible}
              ORDER BY touched DESC, k.mdsg_krepo_id DESC
              LIMIT " . max(1, $limit),
            $params
        ) ?: [];
    }

    /** The widget with nothing to list: no search yet, and nothing recent. */
    private function widget_prompt(): string
    {

        return "<div class='krepo-empty'>Search the repo for an answer.</div>";
    }

    /**
     * Search results, trimmed for a dashboard column.
     *
     * content-list.twig is not reused here: it carries the author, the date and
     * the private badge, which is right on a full-width page and too much in a
     * widget. The visibility rule is the shared one, so a private article still
     * only ever reaches the person who wrote it.
     */
    private function widget_rows(string $q): string
    {

        [$visible, $params] = $this->visibility_sql();

        //the shelf's builder, so the widget cannot answer a search differently
        [$search_sql, $search_params] = $this->search_sql($q);

        $params = $params + $search_params + ['widget_me' => $this->me];

        $rows = $this->db->select(
            "SELECT k.mdsg_krepo_id, k.title, k.is_private, k.user_id = :widget_me AS is_mine
                    " . $this->import_select() . "
               FROM mdsg_krepo k
              WHERE {$visible} {$search_sql}
              GROUP BY k.mdsg_krepo_id
              ORDER BY k.title
              LIMIT 8",
            $params
        ) ?: [];

        //matching folders, apart from the articles, as on the shelf (3.13.1);
        //a few, then a link to the full search for the rest
        $folders = $this->folder_hits($q);

        $temp = [
            'links'   => $this->links,
            'rows'    => $rows,
            'frag'    => $this->text_fragment($q),
            'folders' => array_slice($folders, 0, self::WIDGET_FOLDER_HITS),
            'more_folders' => max(0, count($folders) - self::WIDGET_FOLDER_HITS),
            'q'       => $q,
        ];

        return Templater::fill_template(
            $this->module_path . '/assets/templates/content-widget-list.twig',
            null,
            $temp
        );
    }

    /* =========================================================================
     * ModulesInterface
     * ====================================================================== */

    public function view($id = null, $get = [], $post = []): string
    {
        // The public page (3.16.0, "Shared document" at /shared) is open to
        // anyone, so the page's own roles gate nothing there. It answers the
        // outside door's routes and nothing else: never the shelf, an article
        // or a download meant for staff.
        if ($this->on_public_page()) {
            return $this->outside_door();
        }

        return parent::view($id, $get, $post);
    }

    /** on_public_page(), per build. */
    private ?bool $public_page = null;

    /**
     * Is this build mounted on a page open to anyone, which is what the
     * outside-share page is? Read the way core reads a page's roles
     * (Modules::page_admits()): no role id in the list is "anyone". A page id
     * whose row cannot be found counts as public, so an unknown page gets the
     * closed door rather than the shelf. Only a page build carries a page id;
     * PostRouter, the dashboard and the tests carry none and are not.
     */
    private function on_public_page(): bool
    {
        if ($this->public_page !== null) {
            return $this->public_page;
        }

        $page_id = (int) (Utilities::module_vars_to_array($this->module_page_vars ?? [])['core_pages_id'] ?? 0);
        if ($page_id < 1) {
            return $this->public_page = false;
        }

        $page = $this->db->select(
            'SELECT roles FROM core_pages WHERE core_pages_id = :id LIMIT 1',
            ['id' => $page_id],
            true
        );

        if (!is_array($page) || !array_key_exists('roles', $page)) {
            return $this->public_page = true;
        }

        return $this->public_page = array_filter(array_map('intval', explode(',', (string) $page['roles']))) === [];
    }

    /* =========================================================================
     * THE OUTSIDE DOOR (3.16.0)
     *
     * An outside guest (mdsg_krepo_external, kind 'guest') opens the link in
     * their invitation, /shared/guest#t=TOKEN. The token is in the fragment,
     * which a browser never sends: the landing page reads it, clears it from
     * the address bar and POSTs it to guest_signin(), which looks its hash up
     * (ExternalShares) and starts a guest session (estuaries\Guest) that holds
     * the guest's address and nothing else about access.
     *
     * Every read after that asks the database again, every time: is a share
     * for this address live (not withdrawn, not expired), does it cover this
     * article now (directly, or through the folder it is filed in), is the
     * article still there, and may the share's creator still manage what they
     * shared (creator_may_manage()). Any no is the same closed page, so a
     * guest learns nothing about what exists.
     *
     * The pages are whole documents of their own (external-page.twig): no
     * theme, no site navigation, no staff controls, and the outsider headers
     * (no indexing, no referrer, no caching, no sniffing) on every answer.
     * ====================================================================== */

    /** The estuaries\Guest type an outside guest signs in as. */
    public const GUEST_TYPE = 'krepo_guest';

    /** Failed sign-ins counted per address (estuaries\Flood): 10 in 15 minutes. */
    public const GUEST_FLOOD_EVENT  = 'krepo_guest_signin';
    public const GUEST_FLOOD_LIMIT  = 10;
    public const GUEST_FLOOD_WINDOW = 900;

    /** Sent with every answer the outside door gives. */
    public const OUTSIDER_HEADERS = [
        'X-Robots-Tag: noindex, nofollow',
        'Referrer-Policy: no-referrer',
        'Cache-Control: private, no-store',
        'X-Content-Type-Options: nosniff',
    ];

    /** The closed page's words for a link that does not open. */
    public const LINK_CLOSED = 'This link has expired or been withdrawn.';

    /**
     * fn(array $response): void, handed each outside answer
     * (status, headers, body, location, file). Tests record it; null sends it
     * and ends the request, so no theme or navigation is ever wrapped round it.
     */
    private ?\Closure $outside_sender = null;

    /** estuaries\Flood, or a test's MemoryFlood. */
    private ?Flood $guest_flood = null;

    /**
     * The public page's routes, read from the address: /guest, /link (3.17.0),
     * /article/{id}, /folder/{id}, /original/{id}, /signout. Anything else is
     * the closed page.
     */
    private function outside_door(): string
    {
        $parts = array_values(array_filter(array_map('strval', (array) $this->url_array), static fn(string $s) => $s !== ''));
        $first = $parts[0] ?? '';
        $two   = count($parts) === 2 && ctype_digit($parts[1]);

        return match (true) {
            $parts === ['guest']                                   => $this->rout_guest(),
            $parts === ['link']                                    => $this->rout_link(),
            $parts === ['signout']                                 => $this->rout_guest_signout(),
            $two && in_array($first, ['article', 'folder'], true)  => $this->rout_shared(),
            $two && $first === 'original'                          => $this->rout_original(),
            default                                                => $this->outside_closed(),
        };
    }

    /**
     * The invitation's landing page, /shared/guest: "Opening your shared
     * item…" and a form javascript.js fills from the fragment and posts.
     */
    public function rout_guest($get = [], $post = []): string
    {
        if (!$this->on_public_page()) {
            return $this->outside_closed();
        }

        return $this->send_outside([
            'body' => $this->outside_page('external-landing.twig', [
                'classname' => __CLASS__,
                'action'    => $this->outside_base() . '/guest',
            ], 'Opening your shared item', true),
        ]);
    }

    /**
     * The landing page's post: the token, by its hash, to a live guest share,
     * then a guest session and the shared item. Flood limited per address
     * before anything is looked up; every failure counts.
     */
    public function guest_signin($get = [], $post = []): string
    {
        $flood = $this->flood();
        $ip    = Authentication::client_ip();

        if (!$flood->is_allowed(self::GUEST_FLOOD_EVENT, $ip, self::GUEST_FLOOD_LIMIT, self::GUEST_FLOOD_WINDOW)) {
            return $this->outside_closed('Too many tries from here. Wait a few minutes, then open the link in your invitation again.', 429);
        }

        $token = is_string($post['token'] ?? null) ? trim($post['token']) : '';
        $share = ($token !== '' && strlen($token) <= 128 && $this->has_guests())
            ? $this->external()->find_guest_by_token($token)
            : null;
        $path  = $share ? $this->shared_path($share) : null;

        if ($share === null || $path === null) {
            $flood->register(self::GUEST_FLOOD_EVENT, $ip, self::GUEST_FLOOD_WINDOW);

            return $this->outside_closed(self::LINK_CLOSED);
        }

        Guest::start(self::GUEST_TYPE, (int) $share['mdsg_krepo_external_id'], [
            'email' => (string) $share['email'],
            'label' => (string) $share['email'],
        ]);

        //a new session id for the new identity, as a staff sign-in gets
        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            session_regenerate_id(true);
        }

        return $this->send_outside(['status' => 303, 'location' => $path]);
    }

    /**
     * Where a signed-in guest's share opens, on the public page, or null when
     * there is no public page or the share does not open now (its creator
     * lost access, the article went): a link that opens nothing is closed.
     */
    private function shared_path(array $share): ?string
    {
        $base   = $this->outside_base();
        $target = (int) ($share['target_id'] ?? 0);
        $email  = (string) ($share['email'] ?? '');

        if ($base === '' || $target < 1) {
            return null;
        }

        if (($share['target_type'] ?? '') === 'article') {
            return $this->external()->guest_may_read($email, $target, $this->creator_may_manage(...)) !== null
                && $this->outside_article($target)
                ? $base . '/article/' . $target
                : null;
        }

        return $this->guest_folder_share($email, $target) ? $base . '/folder/' . $target : null;
    }

    /**
     * /shared/article/{id} and /shared/folder/{id}, for a signed-in guest a
     * live share lets read it now, or (3.17.0) a link visitor whose open link
     * lets them read it now. Anything else is the closed page, with no hint
     * whether the item exists.
     */
    public function rout_shared($get = [], $post = []): string
    {
        if (!$this->on_public_page() || !$this->has_guests()) {
            return $this->outside_closed();
        }

        $kind  = (string) ($this->url_array[0] ?? '');
        $id    = (int) ($this->url_array[1] ?? 0);
        $guest = Guest::is_active(self::GUEST_TYPE);
        $email = $guest ? Guest::email() : '';
        $base  = $this->outside_base();

        if ($kind === 'folder') {
            //a guest's share first; failing that, an open link in this session
            $share = $guest ? $this->guest_folder_share($email, $id) : null;
            $link  = $share ? null : $this->visitor_folder_link($id);
            $share = $share ?? $link;
            if (!$share) {
                return $this->outside_closed();
            }

            $this->external()->log_view((int) $share['mdsg_krepo_external_id'], null, Authentication::client_ip(), (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));

            return $this->send_outside([
                'body' => $this->outside_page('external-folder.twig', [
                    'title'    => (string) ($share['folder_title'] ?? ''),
                    'articles' => array_map(static fn(array $a) => [
                        'title' => (string) $a['title'],
                        'url'   => $base . '/article/' . (int) $a['mdsg_krepo_id'],
                    ], $this->outside_folder_articles($id)),
                ] + $this->outside_footer((int) ($share['created_by'] ?? 0), $link ? (int) $link['mdsg_krepo_external_id'] : null),
                    (string) ($share['folder_title'] ?? 'Shared folder'), $link !== null),
            ]);
        }

        if ($kind !== 'article') {
            return $this->outside_closed();
        }

        $share_id = $guest ? $this->external()->guest_may_read($email, $id, $this->creator_may_manage(...)) : null;
        $link_id  = $share_id === null ? $this->visitor_article_link($id) : null;
        $share_id = $share_id ?? $link_id;
        $article  = $share_id !== null ? $this->outside_article($id) : [];
        if (!$article) {
            return $this->outside_closed();
        }

        $this->external()->log_view($share_id, $id, Authentication::client_ip(), (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));

        return $this->send_outside([
            'body' => $this->outside_page('external-article.twig', [
                'title'    => (string) $article['title'],
                'content'  => SafeHtml::rich((string) ($article['content'] ?? '')),
                'original' => $this->import_original($article) !== null ? $base . '/original/' . $id : '',
            ] + $this->outside_footer($this->share_creator($share_id), $link_id), (string) $article['title'], $link_id !== null),
        ]);
    }

    /**
     * The reader's footer: who shared it, and the way out. A guest signs out;
     * a link visitor, anonymous, has nothing to sign out of, so they get
     * "Close" (which forgets the link in this session) and, while the link
     * they came by still works, Copy public link (working_link(): the same
     * link, opened from its sealed token, never the password).
     */
    private function outside_footer(int $sharer, ?int $link_id): array
    {
        $base = $this->outside_base();

        return [
            'sharer'      => $this->person_name_by_id($sharer),
            'shared_by'   => $link_id !== null ? 'Shared publicly by' : 'Shared by',
            'leave_url'   => $base . '/signout',
            'leave_label' => $link_id !== null ? 'Close' : 'Sign out',
            'copy_url'    => $link_id !== null ? (string) $this->visitor_copy_url($link_id) : '',
        ];
    }

    /**
     * /shared/original/{id}: a PDF import's kept original, to a guest or a
     * link visitor who may read the article now, with the same headers the
     * staff copy has and the outsider headers besides. Logged like a page view.
     */
    private function outside_original(): string
    {
        $id = (int) ($this->url_array[1] ?? 0);

        if (!$this->has_guests() || ($this->url_array[0] ?? '') !== 'original') {
            return $this->outside_closed();
        }

        $share_id = Guest::is_active(self::GUEST_TYPE)
            ? $this->external()->guest_may_read(Guest::email(), $id, $this->creator_may_manage(...))
            : null;
        $share_id = $share_id ?? $this->visitor_article_link($id);
        $article  = $share_id !== null ? $this->outside_article($id) : [];
        $file     = $article ? $this->original_file($article) : null;

        if ($file === null) {
            return $this->outside_closed();
        }

        $this->external()->log_view($share_id, $id, Authentication::client_ip(), (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));

        return $this->send_outside([
            'headers' => [
                'Content-Type: application/pdf',
                'Content-Disposition: inline; filename="' . str_replace(['"', '\\', "\r", "\n"], '', $file['name']) . '"',
                'Content-Length: ' . filesize($file['path']),
                "Content-Security-Policy: default-src 'none'; frame-ancestors 'self'",
            ],
            'file' => $file['path'],
        ]);
    }

    /**
     * /shared/signout: the guest session ends, and (3.17.0) any open link
     * this session was let in by is forgotten, which is the link reader's
     * Close. A staff sign-in, if any, is left alone.
     */
    public function rout_guest_signout($get = [], $post = []): string
    {
        if (!$this->on_public_page()) {
            return $this->outside_closed();
        }

        $was_guest = Guest::is_active();
        Guest::end();
        unset($_SESSION[self::LINK_SESSION_KEY], $_SESSION[self::LINK_PENDING_KEY]);

        return $this->send_outside([
            'body' => $was_guest
                ? $this->outside_page('external-closed.twig', ['message' => 'You’ve signed out.'], 'Signed out')
                : $this->outside_page('external-closed.twig', ['message' => 'You’ve closed the shared item.'], 'Closed'),
        ]);
    }

    /* =========================================================================
     * OPEN LINKS ON THE OUTSIDE DOOR (3.17.0)
     *
     * An open link is /shared/link#k=TOKEN. As with an invitation, the token
     * is in the fragment, which a browser never sends: the landing page reads
     * it, clears it from the address bar and POSTs it to link_open(), which
     * looks its hash up. A password-protected link then asks for its password
     * (link_password()).
     *
     * A link visitor is ANONYMOUS: no estuaries\Guest identity, no address.
     * The session holds only which links let it in and when,
     * krepo_link_ok[<link id>] = time(), good for twelve hours, or the one
     * link waiting for its password, krepo_link_pending = <link id>. Never the
     * token. Every read asks the database again (link_may_read(): the link
     * live, the article filed directly in the linked folder now, the creator
     * active, still able to manage it AND still an admin).
     *
     * Failures (a bad token, a wrong password) count against the address,
     * 10 in 15 minutes, checked before anything is looked up; wrong
     * passwords count against the link as well.
     * ====================================================================== */

    /** Failed link openings per address (a bad token OR a wrong password): 10 in 15 minutes. */
    public const LINK_FLOOD_EVENT  = 'krepo_link_open';
    public const LINK_FLOOD_LIMIT  = 10;
    public const LINK_FLOOD_WINDOW = 900;

    /** Wrong passwords per link (identifier: the link id), 10 in 15 minutes. */
    public const LINK_PW_FLOOD_EVENT = 'krepo_link_pw';

    /** The session's record of the links that let it in: link id => when. */
    public const LINK_SESSION_KEY = 'krepo_link_ok';

    /** The session's one link waiting for its password: a link id. */
    public const LINK_PENDING_KEY = 'krepo_link_pending';

    /** How long a link lets a session in before it must be opened again. */
    public const LINK_SESSION_TTL = 12 * 3600;

    public const LINK_WRONG_PASSWORD = 'That password isn’t right.';

    private const LINK_TOO_MANY = 'Too many tries from here. Wait a few minutes, then open the link again.';

    private const LINK_PW_TOO_MANY = 'Too many wrong passwords for this link. Wait a few minutes, then try again.';

    /** /shared/link: the open link's landing page. The token never reaches the server in the address. */
    public function rout_link($get = [], $post = []): string
    {
        if (!$this->on_public_page()) {
            return $this->outside_closed();
        }

        return $this->send_outside([
            'body' => $this->outside_page('external-link-landing.twig', [
                'classname' => __CLASS__,
                'action'    => $this->outside_base() . '/link',
            ], 'Opening the shared item', true),
        ]);
    }

    /**
     * The landing page's post: the token from the fragment. The flood check
     * comes first, before the token is even read. A link that opens nothing
     * is the closed page and a counted failure; a password-protected one
     * shows its password form; any other lets this session in.
     */
    public function link_open($get = [], $post = []): string
    {
        $flood = $this->flood();
        $ip    = Authentication::client_ip();

        if (!$flood->is_allowed(self::LINK_FLOOD_EVENT, $ip, self::LINK_FLOOD_LIMIT, self::LINK_FLOOD_WINDOW)) {
            return $this->outside_closed(self::LINK_TOO_MANY, 429);
        }

        $token = is_string($post['token'] ?? null) ? trim($post['token']) : '';
        $link  = preg_match('/^[A-Za-z0-9_-]{20,128}$/', $token) && $this->has_open_links()
            ? $this->external()->find_link_by_token($token)
            : null;
        $path  = $link ? $this->link_path($link) : null;

        if ($link === null || $path === null) {
            $flood->register(self::LINK_FLOOD_EVENT, $ip, self::LINK_FLOOD_WINDOW);

            return $this->outside_closed(self::LINK_CLOSED);
        }

        $id = (int) $link['mdsg_krepo_external_id'];

        if (!empty($link['password_hash']) && !isset($this->link_session()[$id])) {
            $_SESSION[self::LINK_PENDING_KEY] = $id;

            return $this->link_password_form();
        }

        return $this->admit_link($id, $path);
    }

    /**
     * The password form's post. Counted per address (the same limit as a bad
     * token) and per link, both checked before the password is; the link is
     * the one this session is waiting on, never one the form names.
     */
    public function link_password($get = [], $post = []): string
    {
        $flood = $this->flood();
        $ip    = Authentication::client_ip();

        if (!$flood->is_allowed(self::LINK_FLOOD_EVENT, $ip, self::LINK_FLOOD_LIMIT, self::LINK_FLOOD_WINDOW)) {
            return $this->outside_closed(self::LINK_TOO_MANY, 429);
        }

        $id   = (int) ($_SESSION[self::LINK_PENDING_KEY] ?? 0);
        $link = $id > 0 && $this->has_open_links() ? $this->external()->find_link_by_id($id) : null;
        $path = $link ? $this->link_path($link) : null;

        if ($link === null || $path === null) {
            unset($_SESSION[self::LINK_PENDING_KEY]);
            $flood->register(self::LINK_FLOOD_EVENT, $ip, self::LINK_FLOOD_WINDOW);

            return $this->outside_closed(self::LINK_CLOSED);
        }

        $hash = (string) ($link['password_hash'] ?? '');
        if ($hash !== '') {
            if (!$flood->is_allowed(self::LINK_PW_FLOOD_EVENT, (string) $id, self::LINK_FLOOD_LIMIT, self::LINK_FLOOD_WINDOW)) {
                return $this->outside_closed(self::LINK_PW_TOO_MANY, 429);
            }

            $password = is_string($post['password'] ?? null) ? $post['password'] : '';
            if ($password === '' || strlen($password) > 1024 || !password_verify($password, $hash)) {
                $flood->register(self::LINK_FLOOD_EVENT, $ip, self::LINK_FLOOD_WINDOW);
                $flood->register(self::LINK_PW_FLOOD_EVENT, (string) $id, self::LINK_FLOOD_WINDOW);

                return $this->link_password_form(self::LINK_WRONG_PASSWORD);
            }
        }

        return $this->admit_link($id, $path);
    }

    /** The password form, posting link_password; the link it is for stays in the session. */
    private function link_password_form(string $error = ''): string
    {
        return $this->send_outside([
            'body' => $this->outside_page('external-link-password.twig', [
                'classname' => __CLASS__,
                'action'    => $this->outside_base() . '/link',
                'error'     => $error,
            ], 'This link needs a password'),
        ]);
    }

    /** Let this session in by link $id, with a new session id, and send it to what the link opens. */
    private function admit_link(int $id, string $path): string
    {
        $ok      = $this->link_session();
        $ok[$id] = time();
        $_SESSION[self::LINK_SESSION_KEY] = $ok;
        unset($_SESSION[self::LINK_PENDING_KEY]);

        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            session_regenerate_id(true);
        }

        return $this->send_outside(['status' => 303, 'location' => $path]);
    }

    /**
     * The links this session was let in by in the last twelve hours, link id
     * => when. Anything older, or malformed, is dropped from the session.
     *
     * @return array<int, int>
     */
    private function link_session(): array
    {
        $raw = $_SESSION[self::LINK_SESSION_KEY] ?? null;
        if ($raw === null) {
            return [];
        }

        $now = time();
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $id => $at) {
            if (is_int($id) && $id > 0 && is_int($at) && $at <= $now + 60 && $at > $now - self::LINK_SESSION_TTL) {
                $out[$id] = $at;
            }
        }

        if ($out !== $raw) {
            if ($out) {
                $_SESSION[self::LINK_SESSION_KEY] = $out;
            } else {
                unset($_SESSION[self::LINK_SESSION_KEY]);
            }
        }

        return $out;
    }

    /** Where a live link opens on the public page now, or null: it opens nothing. */
    private function link_path(array $link): ?string
    {
        $base   = $this->outside_base();
        $id     = (int) ($link['mdsg_krepo_external_id'] ?? 0);
        $target = (int) ($link['target_id'] ?? 0);

        if ($base === '' || $id < 1 || $target < 1) {
            return null;
        }

        if (($link['target_type'] ?? '') === 'article') {
            return $this->external()->link_may_read($id, $target, $this->link_creator_may_manage(...))
                && $this->outside_article($target)
                ? $base . '/article/' . $target
                : null;
        }

        return $this->link_folder($id, $target) ? $base . '/folder/' . $target : null;
    }

    /** Link $link_id, if it is a live link on this folder whose creator may still vouch for it, with folder_title. */
    private function link_folder(int $link_id, int $folder_id): ?array
    {
        $link = $folder_id > 0 ? $this->external()->find_link_by_id($link_id) : null;
        if (!$link || ($link['target_type'] ?? '') !== 'category' || (int) ($link['target_id'] ?? 0) !== $folder_id
            || !$this->link_creator_may_manage($link)) {
            return null;
        }

        $folder = $this->db->select(
            'SELECT title, deleted FROM mdsg_krepo_cats WHERE mdsg_krepo_cats_id = :id LIMIT 1',
            ['id' => $folder_id],
            true
        );
        if (!is_array($folder) || !isset($folder['title']) || (int) ($folder['deleted'] ?? 1) !== 0) {
            return null;
        }

        return $link + ['folder_title' => (string) $folder['title']];
    }

    /** The link in this session that lets it read the article now, or null. */
    private function visitor_article_link(int $article_id): ?int
    {
        if ($article_id < 1 || !$this->has_open_links()) {
            return null;
        }

        foreach (array_keys($this->link_session()) as $link_id) {
            if ($this->external()->link_may_read($link_id, $article_id, $this->link_creator_may_manage(...))) {
                return $link_id;
            }
        }

        return null;
    }

    /** The link in this session on this folder that works now, with folder_title, or null. */
    private function visitor_folder_link(int $folder_id): ?array
    {
        if ($folder_id < 1 || !$this->has_open_links()) {
            return null;
        }

        foreach (array_keys($this->link_session()) as $link_id) {
            if ($link = $this->link_folder($link_id, $folder_id)) {
                return $link;
            }
        }

        return null;
    }

    /**
     * The address a link visitor may copy: the link they came by, while it is
     * still its target's working link (working_link()), opened from its
     * sealed token. Null otherwise.
     */
    private function visitor_copy_url(int $link_id): ?string
    {
        $link = $this->external()->find_link_by_id($link_id);
        if (!$link) {
            return null;
        }

        $working = $this->working_link((string) ($link['target_type'] ?? ''), (int) ($link['target_id'] ?? 0));

        return $working && (int) $working['id'] === $link_id ? $this->open_link_address($working) : null;
    }

    /**
     * May the person who made this outside share still manage what it
     * shares? Asked on every outside read (ExternalShares hands it the share
     * row), so a leaver's shares die with their access.
     *
     * Their account is active and not deleted, and: for an article, they own
     * it now, or it is public and they hold Super User, Admin or
     * [Knowledge Repo] Admin now (can_manage()'s rule, for them); for a
     * folder, they own it now and it is still private.
     */
    private function creator_may_manage(array $share): bool
    {
        $creator = (int) ($share['created_by'] ?? 0);
        $target  = (int) ($share['target_id'] ?? 0);
        if ($creator < 1 || $target < 1) {
            return false;
        }

        $account = $this->db->select(
            'SELECT user_id FROM user_registry WHERE user_id = :id AND active = 1 AND deleted = 0 LIMIT 1',
            ['id' => $creator],
            true
        );
        if (!is_array($account) || (int) ($account['user_id'] ?? 0) !== $creator) {
            return false;
        }

        if (($share['target_type'] ?? '') === 'article') {
            $article = $this->db->select(
                'SELECT user_id, is_private, deleted FROM mdsg_krepo WHERE mdsg_krepo_id = :id LIMIT 1',
                ['id' => $target],
                true
            );
            if (!is_array($article) || !isset($article['user_id']) || (int) ($article['deleted'] ?? 1) !== 0) {
                return false;
            }
            if ((int) $article['user_id'] === $creator) {
                return true;
            }

            return (int) $article['is_private'] === 0 && $this->holds_admin_role($creator);
        }

        if (($share['target_type'] ?? '') === 'category') {
            $folder = $this->db->select(
                'SELECT user_id, is_private, deleted FROM mdsg_krepo_cats WHERE mdsg_krepo_cats_id = :id LIMIT 1',
                ['id' => $target],
                true
            );

            return is_array($folder) && isset($folder['user_id'])
                && (int) ($folder['deleted'] ?? 1) === 0
                && (int) $folder['is_private'] === 1
                && (int) $folder['user_id'] === $creator;
        }

        return false;
    }

    /** Does this account hold Super User, Admin or [Knowledge Repo] Admin now? */
    private function holds_admin_role(int $user_id): bool
    {
        $roles = array_values(array_unique(array_filter([1, 2, (int) ($this->module_config['roles']['[Knowledge Repo] Admin'] ?? 0)])));

        $holders = [];
        $params  = ['id' => $user_id];
        foreach ($roles as $i => $role) {
            $holders[]        = ':r' . $i;
            $params['r' . $i] = $role;
        }

        $row = $this->db->select(
            'SELECT COUNT(*) AS c FROM user_roles_lu WHERE user_id = :id AND user_roles_id IN (' . implode(', ', $holders) . ')',
            $params,
            true
        );

        return (int) ($row['c'] ?? 0) > 0;
    }

    /** The guest's live folder share on this folder whose creator may still manage it, or null. */
    private function guest_folder_share(string $email, int $folder_id): ?array
    {
        if ($email === '' || $folder_id < 1) {
            return null;
        }

        foreach ($this->external()->guest_folders($email, $this->creator_may_manage(...)) as $row) {
            if ((int) $row['target_id'] === $folder_id) {
                return $row;
            }
        }

        return null;
    }

    /**
     * What an outsider may be shown of an article: its title and words, and
     * the import name its original is found by. Never the Secret Field, which
     * is not even read. Not one deleted, and not an import its author has not
     * checked yet (a draft, as far as anyone else is concerned).
     */
    private function outside_article(int $id): array
    {
        if ($id < 1) {
            return [];
        }

        $row = $this->db->select(
            'SELECT mdsg_krepo_id, title, content, imported_from FROM mdsg_krepo
              WHERE mdsg_krepo_id = :id AND deleted = 0'
              . ($this->has_import() ? ' AND import_unchecked = 0' : '')
              . ' LIMIT 1',
            ['id' => $id],
            true
        );

        return is_array($row) && isset($row['mdsg_krepo_id']) ? $row : [];
    }

    /** The articles filed in a shared folder now, titles only, as outside_article() would show them. */
    private function outside_folder_articles(int $folder_id): array
    {
        return $this->db->select(
            'SELECT k.mdsg_krepo_id, k.title
               FROM mdsg_krepo_cats_lu lu
               JOIN mdsg_krepo k ON k.mdsg_krepo_id = lu.mdsg_krepo_id AND k.deleted = 0'
               . ($this->has_import() ? ' AND k.import_unchecked = 0' : '') . '
              WHERE lu.mdsg_krepo_cats_id = :folder
              ORDER BY k.title, k.mdsg_krepo_id',
            ['folder' => $folder_id]
        ) ?: [];
    }

    /** Who made (or last renewed) a share. */
    private function share_creator(int $share_id): int
    {
        $row = $this->db->select(
            'SELECT created_by FROM mdsg_krepo_external WHERE mdsg_krepo_external_id = :id LIMIT 1',
            ['id' => $share_id],
            true
        );

        return (int) ($row['created_by'] ?? 0);
    }

    /** A member of staff's name, the one staff name an outsider is shown. */
    private function person_name_by_id(int $user_id): string
    {
        $row = $user_id > 0 ? $this->db->select(
            'SELECT user_first, user_last FROM users WHERE user_id = :id LIMIT 1',
            ['id' => $user_id],
            true
        ) : null;

        return is_array($row) ? trim(($row['user_first'] ?? '') . ' ' . ($row['user_last'] ?? '')) : '';
    }

    /** The public page's address: this page's, or (from PostRouter) the site's public page. */
    private function outside_base(): string
    {
        $here = $this->on_public_page()
            ? (string) (Utilities::module_vars_to_array($this->module_page_vars ?? [])['page_url'] ?? '')
            : '';
        $base = rtrim($here !== '' ? $here : (string) $this->public_page_path(), '/');

        return str_starts_with($base, '/') ? $base : '';
    }

    /** The closed page: the same few words whatever was missing, with no hint what. */
    private function outside_closed(string $message = 'Nothing here.', int $status = 404): string
    {
        return $this->send_outside([
            'status' => $status,
            'body'   => $this->outside_page('external-closed.twig', ['message' => $message], 'Knowledge Repo'),
        ]);
    }

    /** One outside template inside the bare document every outside page is. */
    private function outside_page(string $template, array $vars, string $title, bool $script = false): string
    {
        $dir = $this->module_path . '/assets/templates/';

        return Templater::fill_template($dir . 'external-page.twig', null, [
            'title'   => $title,
            'body'    => Templater::fill_template($dir . $template, null, $vars),
            'css_url' => $this->outside_asset($this->css_folder . '/styles.css', '/assets/css/styles.css'),
            'js_url'  => $script ? $this->outside_asset($this->js_folder . '/javascript.js', '/assets/js/javascript.js') : '',
        ]);
    }

    /** A module asset's address, versioned by the file's time as core's are. */
    private function outside_asset(string $url, string $file): string
    {
        $mtime = @filemtime($this->module_path . $file);

        return $url . ($mtime ? '?v=' . $mtime : '');
    }

    /**
     * Send an outside answer and end the request: nothing of the theme, the
     * navigation or a queued message is added to it. The outsider headers go
     * first on every one.
     *
     * @param array{status?:int, headers?:string[], body?:string, location?:?string, file?:?string} $response
     */
    private function send_outside(array $response): string
    {
        $response += ['status' => 200, 'headers' => [], 'body' => '', 'location' => null, 'file' => null];
        $response['headers'] = array_merge(
            self::OUTSIDER_HEADERS,
            $response['file'] === null && $response['location'] === null ? ['Content-Type: text/html; charset=utf-8'] : [],
            $response['headers']
        );

        if ($this->outside_sender) {
            ($this->outside_sender)($response);

            return (string) $response['body'];
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if (!headers_sent()) {
            http_response_code((int) $response['status']);
            foreach ($response['headers'] as $header) {
                header($header);
            }
            if ($response['location'] !== null) {
                header('Location: ' . $response['location'], true, (int) $response['status']);
            }
        }

        if ($response['file'] !== null) {
            readfile($response['file']);
        } else {
            echo $response['body'];
        }
        exit;
    }

    public function add($get = [], $post = [])
    {

        return $this->save_article($get, $post);
    }

    public function edit($id, $get = [], $post = [])
    {

        $post['mdsg_krepo_id'] = $post['mdsg_krepo_id'] ?? $id;

        return $this->save_article($get, $post);
    }

    public function delete($id, $get = [], $post = [])
    {

        return $this->delete_article($id);
    }

    public function form_prep(array $vars_array): array
    {

        return $vars_array;
    }

    /* =========================================================================
     * USER GUIDE
     * =========================================================================
     * The guide ships as partials under assets/templates/guide-*.twig, joined
     * here rather than with {% include %}, which this framework's
     * single-template ArrayLoader cannot resolve.
     *
     * Reading belongs to everybody with an account, so the welcome block
     * reaches people through core_roles rather than a role this module owns.
     * An admin gets the extra section on looking after the shelf.
     * ---------------------------------------------------------------------- */

    /** Guide sections in reading order, and the roles that receive each. */
    const GUIDE_SECTIONS = [
        'paths' => [],
        'user'  => [],
        'admin' => ['[Knowledge Repo] Admin'],
    ];

    /**
     * Render the guide for the person receiving it.
     *
     * An empty $role_names means the recipient holds NONE of this module's
     * roles, and they get the unrestricted sections only.
     *
     * The other modules here read empty as "render the lot", which is safe for
     * them because WelcomeEmail only reaches them through a role they own — it
     * can never hand them an empty list. This one arrives by core_roles
     * instead, so empty is the normal case, and reading it as "everything"
     * mailed the admin section to every account on the site.
     *
     * @param array $role_names this module's roles held by the recipient
     */
    public function guide_html(array $role_names = []): string
    {

        $parts = [];

        foreach (self::GUIDE_SECTIONS as $section => $roles_for_section) {
            if (empty($roles_for_section)
                || array_intersect($roles_for_section, $role_names)
            ) {
                $parts[] = $section;
            }
        }

        //links in email cannot be relative
        $vars = ['base_url' => $this->absolute_url(), 'org_name' => $this->org_name()];
        $html = '';

        foreach ($parts as $part) {
            if (!preg_match('/^[a-z]+$/', (string) $part)) {
                continue;
            }

            $file = $this->module_path . '/assets/templates/guide-' . $part . '.twig';

            if (is_file($file)) {
                $html .= Templater::fill_template($file, null, $vars);
            }
        }

        return $html;
    }

    /**
     * An ABSOLUTE url for one of this module's routes.
     *
     * url_up_to_module is site-RELATIVE. Fine on the page, wrong in an email,
     * where a relative href resolves against the mail client's own document.
     *
     * $page_path, when given, is another page's site-relative path to build
     * on instead of this one's (the public page an invitation links to).
     */
    private function absolute_url(string $route_path = '', ?string $page_path = null): string
    {

        return $this->core->full_base_web_url
             . ($page_path ?? $this->url_up_to_module)
             . $route_path;
    }
}
