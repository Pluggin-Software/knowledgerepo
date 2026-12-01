<?php
/**
 * database updates for this version
 *
 * $updates = [
 *     "-- version number (1.2.2) --" => [
 *          "table_name" => "-- SQL Statement --",
 *          "table_name2" => "-- another SQL Statement --"
 *      ],
 * ];
 *
 * A keyed statement backs its table up before running, which is why the article
 * table is migrated this way rather than through __run_update_function__. Each
 * step is its own version so one can be dropped without losing the others.
 *
 * __run_update_function__ takes the NAME of a function, not a closure: the
 * runner logs "running update function {$ud_sql}()" before calling it, so
 * anything that cannot be turned into a string fatals the page before it runs.
 */

if (!function_exists('krepo_seed_categories')) {

    /**
     * Seed a starter set of categories and file the existing articles under
     * them. Called by the '2.5' update below.
     *
     * Articles are matched on their exact title rather than their id: this runs
     * against production too, where ids need not line up with the copy it was
     * written against. Both halves skip what is already there, so running it
     * twice changes nothing and any hand-filing done since is left alone.
     *
     * @param \estuaries\Modules $module the module running the update
     */
    function krepo_seed_categories($module): string
    {

        $db = $module->db;

        $filing = [
            'Software & Licences' => [
                'Adobe: "You don\'t have access to apps" notice in Creative Cloud (CC)',
                'Datawatch connectivity issues',
                'Filemaker Pro Download and License',
                'How to Remove Security from a PDF File',
                'Manually uninstall Cisco VPN client on Mac',
            ],
            'Hardware & Printing' => [
                'How to Access Our Photo Archive Mac Mini',
                'Printer  is not currently available from the software update server',
                'Intune Provisioning',
                'UMD - Intune Enrollment',
            ],
            'Accounts & Access' => [
                'Adobe: "You don\'t have access to apps" notice in Creative Cloud (CC)',
                'How to get shared Google Calendars to show up on iPhone, iPad, and Mac',
                'Intune Provisioning',
                'UMD - Intune Enrollment',
                'mailchimp security questions',
            ],
            'Purchasing & Ordering' => [
                'Ordering from Ikea',
                'Ordering Apple Computers',
                'Quickbooks purchase notes',
            ],
            'Plans & Programme Documents' => [
                'Implementation Plan: Communications Program',
                'Implementation Plan: Program Management',
                'Implementation Plan: Research Program',
                'Constituents for Program Elements',
                'MDSG Disaster Recovery Plan (2017)',
            ],
            'Security & Certificates' => [
                'SSL certificates for eSeagrant',
                'mailchimp security questions',
            ],
        ];

        $sort  = 0;
        $filed = 0;
        $made  = 0;

        foreach ($filing as $cat_title => $titles) {

            $sort++;

            $cat = $db->select(
                "SELECT mdsg_krepo_cats_id FROM mdsg_krepo_cats WHERE title = :t AND deleted = 0",
                ['t' => $cat_title],
                1
            );

            if (!empty($cat['mdsg_krepo_cats_id'])) {
                $cat_id = $cat['mdsg_krepo_cats_id'];
            } else {
                $cat_id = $db->insert(
                    "INSERT INTO mdsg_krepo_cats (title, sort_order) VALUES (:t, :s)",
                    ['t' => $cat_title, 's' => $sort],
                    1
                );
                $made++;
            }

            if (!$cat_id) {
                continue;
            }

            foreach ($titles as $article_title) {

                $article = $db->select(
                    "SELECT mdsg_krepo_id FROM mdsg_krepo WHERE title = :t AND deleted = 0",
                    ['t' => $article_title],
                    1
                );

                if (empty($article['mdsg_krepo_id'])) {
                    continue;
                }

                //the article/category pair is unique, so an existing filing is
                //left as it is rather than duplicated
                $db->insert(
                    "INSERT IGNORE INTO mdsg_krepo_cats_lu (mdsg_krepo_id, mdsg_krepo_cats_id)
                     VALUES (:a, :c)",
                    ['a' => $article['mdsg_krepo_id'], 'c' => $cat_id]
                );

                $filed++;
            }
        }

        return " - created {$made} categories and filed {$filed} articles<br>";
    }
}

if (!function_exists('krepo_seed_personal_category')) {

    /**
     * Create the module-owned "My Personal Articles" category and file every
     * existing private article under it. Called by the '2.6.1' update below.
     *
     * Idempotent: the category is looked up by name first, and the article to
     * category pair is unique, so running it again files nothing twice.
     *
     * @param \estuaries\Modules $module the module running the update
     */
    function krepo_seed_personal_category($module): string
    {

        $db    = $module->db;
        $title = 'My Personal Articles';

        $cat = $db->select(
            "SELECT mdsg_krepo_cats_id FROM mdsg_krepo_cats WHERE title = :t",
            ['t' => $title],
            1
        );

        if (!empty($cat['mdsg_krepo_cats_id'])) {
            $cat_id = $cat['mdsg_krepo_cats_id'];
            $db->update(
                "UPDATE mdsg_krepo_cats SET is_system = 1, deleted = 0 WHERE mdsg_krepo_cats_id = :id",
                ['id' => $cat_id]
            );
        } else {
            //sort_order 0 so it sits at the top of the list, above the shared shelves
            $cat_id = $db->insert(
                "INSERT INTO mdsg_krepo_cats (title, sort_order, is_system) VALUES (:t, 0, 1)",
                ['t' => $title],
                1
            );
        }

        if (!$cat_id) {
            return " - could not create the personal category<br>";
        }

        $privates = $db->select("SELECT mdsg_krepo_id FROM mdsg_krepo WHERE is_private = 1 AND deleted = 0") ?: [];

        foreach ($privates as $p) {
            $db->insert(
                "INSERT IGNORE INTO mdsg_krepo_cats_lu (mdsg_krepo_id, mdsg_krepo_cats_id) VALUES (:a, :c)",
                ['a' => $p['mdsg_krepo_id'], 'c' => $cat_id]
            );
        }

        return " - personal category ready, " . count($privates) . " private articles filed<br>";
    }
}

if (!function_exists('krepo_register_widget')) {

    /**
     * Register the dashboard widget. Called by the '2.9' update below.
     *
     * Emptied at core 2.13. Registering a dashboard widget is now something a
     * module declares rather than something it does: the 'widget' block in
     * config.php is self-installing, and Modules::set_module_config() writes
     * both the catalogue row and the default placement on every instantiation.
     *
     * The key stays, and so does this function. core_updates is matched by
     * exact string equality with no version_compare anywhere, so a key that has
     * run cannot be removed or renamed — a missing key is not "already done",
     * and a renamed one runs again.
     *
     * What it used to do is worth keeping in view, because it is the argument
     * for the replacement. This was the good hand-written version: it looked
     * the page id up rather than assuming it, declined politely when Dashboard
     * was absent, and wrote BOTH tables. Its own comment named the problem —
     * "the alternative is a piece of SQL that has to be remembered separately
     * for every environment" — and Achievements, writing its own a release
     * later, wrote only the catalogue row and registered a widget that rendered
     * for nobody.
     *
     * @param \estuaries\Modules $module the module running the update
     */
    function krepo_register_widget($module): string
    {
        return " - dashboard widgets register themselves since core 2.13; nothing to do<br>";
    }
}

if (!function_exists('krepo_build_search_text')) {

    /**
     * Fill content_text for every existing article, then move the FULLTEXT
     * index onto it. Called by the '3.3.2' update below, after the keyed
     * statement there has added the column.
     *
     * The index used to sit on the HTML column, so markup was searchable prose:
     * six of the thirteen articles here matched "style" and six matched "href",
     * and a search for "test" returned one whose only "test" was a data-testid
     * in markup pasted from an email.
     *
     * Adds the new index BEFORE dropping the old one. The other order leaves a
     * window where MATCH(title, content_text) has no index to use, and MySQL
     * does not degrade there — it errors, so every search on the site would
     * fail for as long as the window lasted.
     *
     * Every step checks before it acts, so this is safe to re-run and does
     * nothing on a fresh install, where the install SQL has already built the
     * final shape.
     *
     * @param \estuaries\Modules $module the module running the update
     */
    function krepo_build_search_text($module): string
    {

        $db  = $module->db;
        $log = [];

        //information_schema rather than SHOW: this has to be a question with a
        //row count for an answer, not output to be parsed
        $column_exists = (int) ($db->select(
            "SELECT COUNT(*) AS c FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'mdsg_krepo'
                AND column_name = 'content_text'",
            [],
            1
        )['c'] ?? 0) > 0;

        if (!$column_exists) {
            $db->install_script("ALTER TABLE mdsg_krepo ADD COLUMN content_text longtext NULL AFTER content");
            $log[] = "&nbsp;&nbsp;- added the content_text column<br>";
        }

        $rows = $db->select("SELECT mdsg_krepo_id, content FROM mdsg_krepo") ?: [];

        //Counted by iterating, not from a return value: DB::update() hands back
        //a BOOL, so using it as a quantity would report "1" whatever happened.
        $filled = 0;

        foreach ($rows as $row) {

            $db->update(
                "UPDATE mdsg_krepo SET content_text = :t WHERE mdsg_krepo_id = :id",
                [
                    't'  => \estuaries_modules\KnowledgeRepo\KnowledgeRepo::content_to_text(
                        (string) ($row['content'] ?? '')
                    ),
                    'id' => (int) $row['mdsg_krepo_id'],
                ]
            );

            $filled++;
        }

        $log[] = "&nbsp;&nbsp;- built search text for {$filled} articles<br>";

        //information_schema rather than SHOW INDEX: this needs to be a question
        //with a row count for an answer, not output to be parsed
        $has = function (string $index) use ($db): bool {
            $r = $db->select(
                "SELECT COUNT(*) AS c FROM information_schema.statistics
                  WHERE table_schema = DATABASE() AND table_name = 'mdsg_krepo'
                    AND index_name = :i",
                ['i' => $index],
                1
            );

            return (int) ($r['c'] ?? 0) > 0;
        };

        if (!$has('krepo_text')) {
            $db->install_script("ALTER TABLE mdsg_krepo ADD FULLTEXT INDEX krepo_text (title, content_text)");
            $log[] = "&nbsp;&nbsp;- added fulltext index krepo_text (title, content_text)<br>";
        } else {
            $log[] = "&nbsp;&nbsp;- fulltext index krepo_text was already there<br>";
        }

        //only now, with somewhere for MATCH to land
        if ($has('krepo_content')) {
            $db->install_script("ALTER TABLE mdsg_krepo DROP INDEX krepo_content");
            $log[] = "&nbsp;&nbsp;- dropped the old fulltext index on the HTML column<br>";
        }

        return implode('', $log);
    }
}


if (!function_exists('krepo_add_secret_field')) {

    /**
     * The "Secret Field" column (3.4.0). Called by the '3.4.0' update below.
     *
     * A function rather than a keyed ALTER so it can be run again: it checks
     * before it acts, and adding a nullable column destroys nothing, so the
     * keyed form's backup buys little.
     *
     * @param \estuaries\Modules $module the module running the update
     */
    function krepo_add_secret_field($module): string
    {

        $db = $module->db;

        $column_exists = (int) ($db->select(
            "SELECT COUNT(*) AS c FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'mdsg_krepo'
                AND column_name = 'secret_field'",
            [],
            1
        )['c'] ?? 0) > 0;

        if ($column_exists) {
            return "&nbsp;&nbsp;- the secret_field column was already there<br>";
        }

        $db->install_script("ALTER TABLE mdsg_krepo ADD COLUMN secret_field text NULL AFTER content_text");

        return "&nbsp;&nbsp;- added the secret_field column<br>";
    }
}


if (!function_exists('krepo_clear_bulk_restamps')) {

    /**
     * Un-stamp the revision dates a migration wrote (3.6.0).
     *
     * date_modified carries ON UPDATE current_timestamp, and 3.3.2's search-text
     * backfill updated every row, so every article claimed to have been revised
     * the second it ran — 31 of 32 locally. The widget's initial view lists
     * articles by when they were last written or revised, and would have shown
     * the whole repo as "Edited" on one day.
     *
     * The second is different on every server, so it is found by its shape: a
     * person saves one article per request, so a timestamp shared by
     * three or more articles was written by a migration, not an edit.
     * Those go back to NULL, which reads as "no known revision" — the same
     * repair as 2.4. A genuine revision made before the backfill was already
     * overwritten by it and cannot be recovered.
     *
     * Re-runnable: once cleared, nothing is shared, so a second run finds
     * nothing. Setting the column explicitly keeps ON UPDATE from restamping
     * the very rows being repaired.
     *
     * @param \estuaries\Modules $module the module running the update
     */
    function krepo_clear_bulk_restamps($module): string
    {

        $db = $module->db;

        $stamps = $db->select(
            "SELECT date_modified AS stamp, COUNT(*) AS c FROM mdsg_krepo
              WHERE date_modified IS NOT NULL
              GROUP BY date_modified
             HAVING COUNT(*) >= 3"
        ) ?: [];

        if (!$stamps) {
            return "&nbsp;&nbsp;- no shared revision dates to clear<br>";
        }

        $log = [];

        //counted from the SELECT: DB::update() returns a bool, not a row count
        foreach ($stamps as $row) {
            $db->update(
                "UPDATE mdsg_krepo SET date_modified = NULL WHERE date_modified = :stamp",
                ['stamp' => $row['stamp']]
            );

            $log[] = "&nbsp;&nbsp;- cleared the revision date {$row['stamp']} from {$row['c']} articles<br>";
        }

        return implode('', $log);
    }
}


if (!function_exists('krepo_seed_revisions')) {

    /**
     * Revision history (3.11.0): the article's pointer, and a first revision.
     *
     * mdsg_krepo.current_revision says which revision the article shows. It is
     * usually the newest, but a restore moves it back without adding a row, so
     * it cannot be worked out from the revisions alone.
     *
     * History starts now, but an article written before it still needs a
     * version 1 to roll back to, or the first edit after the deploy would be
     * revision 1 and the text it replaced would be gone. So each article with
     * no revisions gets one copied from how it stands, removed ones too, since
     * a removed article can be brought back. Marked is_baseline, because who
     * wrote that text is not recorded anywhere: user_id is the article's
     * author and date_saved its last known change.
     *
     * Every step checks before it acts, so a run that dies part way is simply
     * run again. The pointer is written with date_modified pinned: ON UPDATE
     * would otherwise mark every article as revised today, the false history
     * 3.6.0 had to undo.
     */
    function krepo_seed_revisions($module): string
    {

        $db  = $module->db;
        $out = '';

        if (!$db->table_exists('mdsg_krepo_revisions')) {
            throw new \RuntimeException('mdsg_krepo_revisions is not there yet; the update will run again.');
        }

        $has = static fn(string $column): bool => (int) ($db->select(
            "SELECT COUNT(*) AS c FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'mdsg_krepo' AND column_name = :col",
            ['col' => $column],
            1
        )['c'] ?? 0) > 0;

        if (!$has('current_revision')) {
            $db->install_script("ALTER TABLE mdsg_krepo ADD COLUMN current_revision int NULL AFTER secret_field");
            $out .= "&nbsp;&nbsp;- added the current_revision column<br>";
        }

        $count = (int) ($db->select(
            "SELECT COUNT(*) AS c FROM mdsg_krepo k
              WHERE NOT EXISTS (SELECT 1 FROM mdsg_krepo_revisions r WHERE r.mdsg_krepo_id = k.mdsg_krepo_id)",
            [],
            1
        )['c'] ?? 0);

        if ($count > 0) {
            $db->insert(
                "INSERT INTO mdsg_krepo_revisions
                        (mdsg_krepo_id, revision_no, title, content, secret_field, user_id, date_saved, is_baseline)
                 SELECT k.mdsg_krepo_id, 1, k.title, k.content, " . ($has('secret_field') ? 'k.secret_field' : 'NULL') . ", k.user_id,
                        COALESCE(k.date_modified, k.date_added, NOW()), 1
                   FROM mdsg_krepo k
                  WHERE NOT EXISTS (SELECT 1 FROM mdsg_krepo_revisions r WHERE r.mdsg_krepo_id = k.mdsg_krepo_id)",
                []
            );
            $out .= "&nbsp;&nbsp;- gave {$count} existing article" . ($count === 1 ? '' : 's') . " a first revision<br>";
        }

        $db->update(
            "UPDATE mdsg_krepo k
                SET k.current_revision = (SELECT MAX(r.revision_no) FROM mdsg_krepo_revisions r WHERE r.mdsg_krepo_id = k.mdsg_krepo_id),
                    k.date_modified = k.date_modified
              WHERE k.current_revision IS NULL",
            []
        );

        return $out !== '' ? $out : "&nbsp;&nbsp;- every article already had its history<br>";
    }
}


if (!function_exists('krepo_private_categories')) {

    /**
     * Owner and privacy columns on categories (3.5.0). Called by the '3.5.0'
     * update below. The shares table itself needs no migration: it is new, and
     * install_tables() creates it from assets/install/ because it is in
     * db_tables.
     *
     * Checks before it acts, so it can be run again.
     *
     * @param \estuaries\Modules $module the module running the update
     */
    function krepo_private_categories($module): string
    {

        $db  = $module->db;
        $log = [];

        $has = function (string $column) use ($db): bool {
            return (int) ($db->select(
                "SELECT COUNT(*) AS c FROM information_schema.columns
                  WHERE table_schema = DATABASE() AND table_name = 'mdsg_krepo_cats'
                    AND column_name = :col",
                ['col' => $column],
                1
            )['c'] ?? 0) > 0;
        };

        if (!$has('user_id')) {
            $db->install_script("ALTER TABLE mdsg_krepo_cats ADD COLUMN user_id int NULL
                COMMENT 'owner of a private category; NULL for a shelf category'");
            $log[] = "&nbsp;&nbsp;- added mdsg_krepo_cats.user_id<br>";
        }

        if (!$has('is_private')) {
            $db->install_script("ALTER TABLE mdsg_krepo_cats ADD COLUMN is_private tinyint(1) DEFAULT 0 NOT NULL
                COMMENT '1 = visible to its owner and whoever it is shared with'");
            $log[] = "&nbsp;&nbsp;- added mdsg_krepo_cats.is_private<br>";
        }

        return $log ? implode('', $log) : "&nbsp;&nbsp;- category columns were already there<br>";
    }
}


if (!function_exists('krepo_folders')) {

    /**
     * Folders (3.12.0): categories nest, file-system style. parent_id NULL is
     * the top level, which is where every existing category stays. The
     * per-person view (mdsg_krepo_prefs) comes from assets/install, through
     * db_tables. Checks before it acts, so a second run changes nothing.
     *
     * @param \estuaries\Modules $module the module running the update
     */
    function krepo_folders($module): string
    {

        $db  = $module->db;
        $log = [];

        $has_column = (int) ($db->select(
            "SELECT COUNT(*) AS c FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'mdsg_krepo_cats' AND column_name = 'parent_id'",
            [],
            1
        )['c'] ?? 0) > 0;

        if (!$has_column) {
            $db->install_script("ALTER TABLE mdsg_krepo_cats ADD COLUMN parent_id int NULL
                COMMENT 'the folder this one is inside; NULL = top level (3.12.0)'");
            $log[] = "&nbsp;&nbsp;- added mdsg_krepo_cats.parent_id<br>";
        }

        $has_index = (int) ($db->select(
            "SELECT COUNT(*) AS c FROM information_schema.statistics
              WHERE table_schema = DATABASE() AND table_name = 'mdsg_krepo_cats' AND index_name = 'krepo_cats_parent'",
            [],
            1
        )['c'] ?? 0) > 0;

        if (!$has_index) {
            $db->install_script("CREATE INDEX krepo_cats_parent ON mdsg_krepo_cats (parent_id)");
            $log[] = "&nbsp;&nbsp;- added index krepo_cats_parent<br>";
        }

        return $log ? implode('', $log) : "&nbsp;&nbsp;- folders were already set up<br>";
    }
}


if (!function_exists('krepo_import_columns')) {

    /**
     * Importing files (3.14.0): which file an article came from, and whether
     * its author has checked the conversion yet. Checks before it acts, so a
     * second run changes nothing.
     *
     * @param \estuaries\Modules $module the module running the update
     */
    function krepo_import_columns($module): string
    {
        $db  = $module->db;
        $log = [];

        $has = static fn(string $column): bool => (int) ($db->select(
            "SELECT COUNT(*) AS c FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'mdsg_krepo' AND column_name = :col",
            ['col' => $column],
            1
        )['c'] ?? 0) > 0;

        if (!$has('imported_from')) {
            $db->install_script("ALTER TABLE mdsg_krepo ADD COLUMN imported_from varchar(255) NULL AFTER is_private");
            $log[] = "&nbsp;&nbsp;- added mdsg_krepo.imported_from<br>";
        }
        if (!$has('import_unchecked')) {
            $db->install_script("ALTER TABLE mdsg_krepo ADD COLUMN import_unchecked tinyint(1) NOT NULL DEFAULT 0 AFTER imported_from");
            $log[] = "&nbsp;&nbsp;- added mdsg_krepo.import_unchecked<br>";
        }

        return $log ? implode('', $log) : "&nbsp;&nbsp;- import columns were already there<br>";
    }
}


if (!function_exists('krepo_external_shares')) {

    /**
     * Outside shares (3.16.0): the two tables, and the public page an outsider
     * reads on.
     *
     * The tables come from assets/install (they are in db_tables, so a module
     * build creates them too); this makes them where that has not happened.
     *
     * The page: every site with a published Knowledge Repo page gets a second
     * one, "Shared document" at /shared, open to anyone (roles NULL), published,
     * the whole page the module's, in no menu. A guest has no account, so the
     * staff page (signed-in only) cannot serve one. It owns the addresses under
     * it (/shared/guest, /shared/article/{id}) — inert until the module itself
     * declares OWNS_SUBPATHS (core's SubpathClaims needs both). Where /shared is
     * another page's address the page goes at /kr-shared, and the log says so;
     * with both taken it is left for someone to make by hand.
     *
     * Checks before it acts, so a second run changes nothing.
     *
     * @param \estuaries\Modules $module the module running the update
     */
    function krepo_external_shares($module): string
    {
        $db  = $module->db;
        $log = [];

        foreach (['mdsg_krepo_external', 'mdsg_krepo_external_log'] as $table) {
            if ($db->table_exists($table)) {
                $log[] = "&nbsp;&nbsp;- {$table} was already there<br>";
                continue;
            }
            $db->install_script((string) file_get_contents(__DIR__ . "/assets/install/{$table}.sql"));
            $log[] = "&nbsp;&nbsp;- created {$table}<br>";
        }

        // core 2.83.0 added owns_subpaths; before it, the page is made without
        $subpaths = (int) ($db->select(
            "SELECT COUNT(*) AS c FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'core_pages' AND column_name = 'owns_subpaths'",
            [],
            1
        )['c'] ?? 0) > 0;

        $sites = $db->select(
            "SELECT core_sites_id, MIN(user_id) AS user_id FROM core_pages
              WHERE module_id = 'KnowledgeRepo' AND is_published = 1 AND deleted < 1
              GROUP BY core_sites_id
              ORDER BY core_sites_id"
        ) ?: [];

        if (!$sites) {
            $log[] = "&nbsp;&nbsp;- no site has a published Knowledge Repo page; no public page made<br>";
        }

        foreach ($sites as $site) {
            $site_id = (int) $site['core_sites_id'];

            $at = [];
            foreach ($db->select(
                "SELECT core_pages_id, page_url, module_id FROM core_pages
                  WHERE core_sites_id = :site AND deleted < 1
                    AND page_url IN ('/shared', '/kr-shared')
                  ORDER BY core_pages_id",
                ['site' => $site_id]
            ) ?: [] as $row) {
                $at[(string) $row['page_url']] ??= $row;
            }

            $ours = null;
            foreach ($at as $url => $row) {
                if ((string) $row['module_id'] === 'KnowledgeRepo') {
                    $ours = [$url, (int) $row['core_pages_id']];
                    break;
                }
            }
            if ($ours) {
                $log[] = "&nbsp;&nbsp;- site {$site_id}: the public page was already there ({$ours[0]}, page {$ours[1]})<br>";
                continue;
            }

            $url = !isset($at['/shared']) ? '/shared' : (!isset($at['/kr-shared']) ? '/kr-shared' : null);
            if ($url === null) {
                $log[] = "&nbsp;&nbsp;- site {$site_id}: <strong>/shared and /kr-shared are both taken</strong>;"
                    . " no public page made — make one by hand (Knowledge Repo, anyone, full page)<br>";
                continue;
            }

            $columns = 'core_sites_id, user_id, page_title, content, content_text, roles, page_url,'
                . ' page_redirect_to, parent_id, page_order, is_published, module_id, full_page_module, deleted';
            $values  = ":site, :user, :title, '', '', NULL, :url, NULL, 0, 0, 1, :module, 1, 0";
            if ($subpaths) {
                $columns .= ', owns_subpaths';
                $values  .= ', 1';
            }

            $id = $db->insert(
                "INSERT INTO core_pages ({$columns}) VALUES ({$values})",
                [
                    'site'   => $site_id,
                    'user'   => (int) $site['user_id'],
                    'title'  => 'Shared document',
                    'url'    => $url,
                    'module' => 'KnowledgeRepo',
                ],
                true
            );

            $log[] = "&nbsp;&nbsp;- site {$site_id}: made the public page {$url} (page " . (int) $id . ')'
                . ($url === '/kr-shared' ? ' — <strong>/shared is taken</strong> by another page, so it is at /kr-shared' : '')
                . '<br>';
        }

        return implode('', $log);
    }
}


if (!function_exists('krepo_open_links')) {

    /**
     * Open links (3.17.0): mdsg_krepo_external.token_sealed, the link's token
     * sealed with this server's key so Copy link can show it again. A table
     * made from the 3.17.0 install script has it already; checks before it
     * acts, so a second run changes nothing.
     *
     * @param \estuaries\Modules $module the module running the update
     */
    function krepo_open_links($module): string
    {
        $db = $module->db;

        if (!$db->table_exists('mdsg_krepo_external')) {
            return "&nbsp;&nbsp;- mdsg_krepo_external is not there yet; the 3.16.0 update makes it with the column<br>";
        }

        $has = (int) ($db->select(
            "SELECT COUNT(*) AS c FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'mdsg_krepo_external' AND column_name = 'token_sealed'",
            [],
            1
        )['c'] ?? 0) > 0;

        if ($has) {
            return "&nbsp;&nbsp;- mdsg_krepo_external.token_sealed was already there<br>";
        }

        $db->install_script(
            "ALTER TABLE mdsg_krepo_external ADD COLUMN token_sealed text NULL"
            . " COMMENT 'open links only: the token sealed with this server''s secrets.key so it can be shown again (Copy link); guests never'"
            . " AFTER token_hash"
        );

        return "&nbsp;&nbsp;- added mdsg_krepo_external.token_sealed<br>";
    }
}

if (!function_exists('krepo_3180_stamp_articles')) {
    /**
     * 3.18.0: every public, undeleted article stamped as
     * knowledgerepo.article_published in core's points ledger (core 2.98.5),
     * for its owner, dated date_added, reason "Published: {title}". The WHERE
     * is the retired points source's, so the boards score what they did. An
     * article with no date_added never scored (NULL >= start is NULL) and is
     * stamped at 1000-01-01, before every start date, so it still does not.
     * Idempotent (INSERT IGNORE on the ledger's unique key); throws on a
     * failed statement so the version runs again.
     *
     * @param \estuaries\Modules $module the module running the update
     */
    function krepo_3180_stamp_articles(\estuaries\Modules $module): string
    {
        $db     = $module->db;
        $action = 'knowledgerepo.article_published';

        if (!\estuaries\Points::ensure_table($db)) {
            throw new \RuntimeException('Could not create core_points; Knowledge Repo 3.18.0 will run again.');
        }

        if (!$db->table_exists('mdsg_krepo')) {
            return '&nbsp;&nbsp;- No mdsg_krepo here, so no articles to stamp.<br>';
        }

        $before = \estuaries\Points::count_action($db, $action);

        if (!$db->insert(
            "INSERT IGNORE INTO core_points
                    (user_id, action, ref, points, reason, part, awarded_by_user_id, date_stamped, deleted)
             SELECT k.user_id, :action, CAST(k.mdsg_krepo_id AS CHAR), :points,
                    SUBSTRING(CONCAT('Published: ', COALESCE(k.title, '')), 1, 255),
                    NULL, 0, COALESCE(k.date_added, '1000-01-01 00:00:00'), 0
               FROM mdsg_krepo k
              WHERE k.is_private = 0 AND k.deleted = 0 AND k.user_id > 0",
            ['action' => $action, 'points' => 1]
        )) {
            throw new \RuntimeException('Could not stamp the public articles; Knowledge Repo 3.18.0 will run again.');
        }

        $added = \estuaries\Points::count_action($db, $action) - $before;

        return "&nbsp;&nbsp;- Stamped {$added} public article(s) as {$action}.<br>";
    }
}

$updates = [

    // The article table predates this rewrite by five years. date_added was a
    // NOT NULL timestamp, which under MySQL's legacy behavior means rows
    // written without one hold '0000-00-00 00:00:00' rather than nothing — 24
    // of the 29 rows do. Making it nullable lets those read as unknown instead
    // of claiming a date that cannot be formatted or sorted sensibly.
    //
    // date_modified is new. The repo had no way to tell a five-year-old article
    // from one revised last week, which is the first thing worth knowing when
    // reading instructions for software that has since changed.
    '2.0' => [
        'mdsg_krepo' => "ALTER TABLE mdsg_krepo
                            MODIFY date_added timestamp NULL DEFAULT current_timestamp(),
                            ADD date_modified timestamp NULL DEFAULT NULL
                                ON UPDATE current_timestamp() AFTER date_added",
    ],

    // Now the zero dates themselves, kept apart from the ALTER above so that
    // changing the column and rewriting rows stay separately reversible.
    '2.0.1' => [
        'mdsg_krepo' => "UPDATE mdsg_krepo SET date_added = NULL
                          WHERE date_added = '0000-00-00 00:00:00'",
    ],

    // utf8mb3 cannot hold a four-byte character, so anything outside the basic
    // plane is mangled on save rather than stored. Every other table this
    // module now touches is utf8mb4, and the conversion leaves existing content
    // untouched — utf8mb4 is a superset.
    '2.1' => [
        'mdsg_krepo' => "ALTER TABLE mdsg_krepo
                            CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci",
    ],

    // The old fulltext index covered content alone, so searching for words that
    // appear only in a title found nothing.
    '2.2' => [
        'mdsg_krepo' => "ALTER TABLE mdsg_krepo
                            DROP INDEX thought_content,
                            ADD FULLTEXT INDEX krepo_content (title, content)",
    ],

    // 'thought_title' is left over from whatever this table was before it was a
    // knowledge repo. Renamed so a migrated database and a fresh install from
    // assets/install/mdsg_krepo.sql end up describing themselves the same way —
    // otherwise the two drift and the install script stops being a truthful
    // record of the schema.
    '2.3' => [
        'mdsg_krepo' => "ALTER TABLE mdsg_krepo
                            DROP INDEX thought_title,
                            ADD INDEX krepo_title (title)",
    ],

    // date_modified carries ON UPDATE current_timestamp, so the UPDATE in 2.0.1
    // stamped every row it touched with the migration's own date — 24 articles
    // claiming to have been revised the day the column was added, which is
    // exactly the false history the column exists to avoid. Nothing has
    // genuinely been revised: the column did not exist until now, so a null
    // reads correctly as "no known revision".
    //
    // Worth remembering for any future migration here: an UPDATE that touches
    // rows in this table will restamp date_modified unless it sets it too.
    '2.4' => [
        'mdsg_krepo' => "UPDATE mdsg_krepo SET date_modified = NULL",
    ],

    // A starter set of categories, and the existing articles filed under them.
    // Categories are no use empty and the shelf is no use unfiled, so the two
    // go together. See krepo_seed_categories() at the top of this file.
    //
    // __run_update_function__ rather than a keyed statement because this is
    // several inserts across two tables, and neither is the article table that
    // would want backing up.
    '2.5' => [
        '__run_update_function__' => 'krepo_seed_categories',
    ],

    // A category the module owns rather than the admin: private articles are
    // filed under "My Personal Articles" automatically. One shared row serves
    // everybody, because the counts and the filter behind it are already
    // limited to what the viewer may see — so each person sees the category
    // holding their own private articles and nobody else's.
    //
    // is_system marks it as the module's. A system category is not offered as a
    // checkbox on the article form (it follows the private flag, so letting
    // someone untick it would just be a lie) and cannot be deleted by an admin.
    '2.6' => [
        'mdsg_krepo_cats' => "ALTER TABLE mdsg_krepo_cats
                                ADD is_system tinyint(1) DEFAULT 0
                                COMMENT 'the module manages this one; not editable or deletable by an admin'",
    ],

    '2.6.1' => [
        '__run_update_function__' => 'krepo_seed_personal_category',
    ],

    // The dashboard widget. See krepo_register_widget() at the top of this file
    // for why the module registers this itself rather than leaving a piece of
    // SQL to be run by hand on each environment.
    '2.9' => [
        '__run_update_function__' => 'krepo_register_widget',
    ],

    // Two seeded category names carried British spellings. The site's copy is
    // American English, and these two are the only ones a reader ever sees.
    //
    // Done as a migration rather than by editing '2.5' above, which is where
    // the names came from: that key has already run everywhere, so changing
    // its spelling would not rename anything — it would only make the seed
    // disagree with the rows it created, and a fresh install would then build
    // categories no existing site has. The seed stays a record of what it did.
    //
    // Matched on the old spelling, so a site already renamed by hand is left
    // alone and re-running changes nothing.
    '3.2.1' => [
        'mdsg_krepo_cats' => "UPDATE mdsg_krepo_cats
                                 SET title = CASE title
                                     WHEN 'Software & Licences'
                                         THEN 'Software & Licenses'
                                     WHEN 'Plans & Programme Documents'
                                         THEN 'Plans & Program Documents'
                                     ELSE title END
                               WHERE title IN ('Software & Licences',
                                               'Plans & Programme Documents')",
    ],

    // The search matched HTML. See krepo_build_search_text() above.
    //
    // All of it in the function, rather than a keyed statement for the column
    // and a function for the rest. The keyed form would back the table up
    // first, which is its whole advantage — but it is not re-runnable, and this
    // migration has three steps that can each fail on their own. The first
    // attempt here got the column and the backfill and then died on the index,
    // and was correctly NOT recorded, so it runs again; a keyed ALTER would
    // have thrown "Duplicate column name" every time from then on. Every step
    // below checks before it acts instead, and nothing here destroys data —
    // one column added and one index swapped — so the backup buys little.
    '3.3.2' => [
        '__run_update_function__' => 'krepo_build_search_text',
    ],

    // The "Secret Field": somewhere on an article for a password or similar,
    // stored encrypted. See krepo_add_secret_field() above.
    '3.4.0' => [
        '__run_update_function__' => 'krepo_add_secret_field',
    ],

    // Sharing private articles and private categories, by user or by role.
    // See krepo_private_categories() above and assets/install/mdsg_krepo_shares.sql.
    '3.5.0' => [
        '__run_update_function__' => 'krepo_private_categories',
    ],

    // The widget's initial view sorts by revision date, which 3.3.2 had
    // stamped on every article at once. See krepo_clear_bulk_restamps() above.
    '3.6.0' => [
        '__run_update_function__' => 'krepo_clear_bulk_restamps',
    ],

    // Revision history. The table comes from assets/install (db_tables); this
    // gives every existing article its first revision. See krepo_seed_revisions().
    '3.11.0' => [
        '__run_update_function__' => 'krepo_seed_revisions',
    ],

    // Folders: categories nest (parent_id), and each person's view is kept
    // (mdsg_krepo_prefs, from assets/install). See krepo_folders() above.
    '3.12.0' => [
        '__run_update_function__' => 'krepo_folders',
    ],

    // Importing files: an article's source file and whether it has been
    // checked. See krepo_import_columns() above.
    '3.14.0' => [
        '__run_update_function__' => 'krepo_import_columns',
    ],

    // Outside shares: named guests (mdsg_krepo_external, mdsg_krepo_external_log)
    // and the public page they read on. See krepo_external_shares() above.
    '3.16.0' => [
        '__run_update_function__' => 'krepo_external_shares',
    ],

    // Open links: the sealed copy of a link's token. See krepo_open_links() above.
    '3.17.0' => [
        '__run_update_function__' => 'krepo_open_links',
    ],

    // The points ledger (core 2.98.5): every public article stamped as
    // knowledgerepo.article_published. See krepo_3180_stamp_articles() above.
    '3.18.0' => [
        '__run_update_function__' => 'krepo_3180_stamp_articles',
    ],
];
