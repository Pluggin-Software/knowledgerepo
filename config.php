<?php

$config = [
    "module_machine_name"=>"mdsg_knowledge_repo",
    "version_number"=> '3.18.3',
    // templates render with Twig autoescape on (Templater::declares_autoescape())
    'autoescape' => true,
    "module_name"=> "Knowledge Repo",
    "author"=> "Kevin Bruce",
    // Modules::install_tables() reads THIS list and creates any table in it
    // that is missing, from assets/install/{table}.sql. A keyed migration in
    // updates.php also needs its table listed here, so it can be backed up
    // before the statement runs.
    "db_tables"=>[
        'mdsg_krepo',
        'mdsg_krepo_cats',
        'mdsg_krepo_cats_lu',
        'mdsg_krepo_bookmarks',
        'mdsg_krepo_shares',
        // every saved version of an article (3.11.0)
        'mdsg_krepo_revisions',
        // each person's chosen folder view (3.12.0)
        'mdsg_krepo_prefs',
        // outside shares and every outside view (3.16.0)
        'mdsg_krepo_external',
        'mdsg_krepo_external_log',
    ],
    // Articles take core's shared tags (estuaries\Tags, core 2.62.0). Declaring
    // the table is what lets Tags write links to its rows at all; the tables
    // themselves are core's, so this module installs nothing for them.
    // id and deleted are the defaults, spelled out: they are how core tells a
    // live article from a removed one (deleted = 1, which keeps its tags so a
    // restore brings them back) and from one that is gone (swept nightly).
    'taggable' => [
        'mdsg_krepo' => [
            'label'   => 'Knowledge Repo articles',
            'id'      => 'mdsg_krepo_id',
            'deleted' => 'deleted',
        ],
    ],
    // The Secret Field is sealed with this server's secrets.key (core's
    // estuaries\Secrets); declared so a copy to another server knows it
    // cannot open it there (estuaries\SealedColumns).
    'sealed' => [
        'mdsg_krepo'           => ['secret_field'],
        'mdsg_krepo_revisions' => ['secret_field'],
        // an open link's token (3.17.0), so Copy link can hand it out again
        'mdsg_krepo_external'  => ['token_sealed'],
    ],
    "css"=> [
        "styles.css?new=".rand(500,5555)
    ],
    "js"=> [
        "javascript.js?new=".rand(500,5555)
    ],
    // Modules Admin's settings gear links here (route, not a path: no
    // underscore, so no segment split — see Admin\ModulesAdmin::module_admin_url()).
    'admin_link' => 'sharedoutside',
    // Nightly maintenance for outside shares (3.17.0, Task 3): withdraws a
    // link its creator can no longer vouch for, drops an expired link's
    // sealed token, and sweeps long-dead rows and old views. See
    // estuaries\Cron, and KnowledgeRepo::cron_prune_external().
    'cron' => [
        'krepo_prune_external' => [
            'label'  => 'Sweep withdrawn and expired Knowledge Repo outside shares',
            'class'  => 'KnowledgeRepo',
            'method' => 'cron_prune_external',
            'every'  => 'daily 03:00',
        ],
    ],
    // Reading is open to everybody with an account, so there is no role for it.
    // The one role here is for looking after the shelf as a whole: an admin can
    // edit and remove anyone's PUBLIC article and manage the categories. It
    // grants nothing over private articles, which stay with their author.
    'roles'=>[
        '[Knowledge Repo] Admin',
    ],
    // Shown in the welcome email. Reading belongs to everybody with an account
    // and there is no role for it, so core_roles names the core role that
    // qualifies a recipient — 3, '-[core] Authenticated User'. guide_takes_roles
    // then hands guide_html() the recipient's roles so an admin also gets the
    // section on looking after the shelf.
    // See estuaries\WelcomeEmail::core_role_modules().
    'welcome'=>[
        'title' => 'Knowledge Repo',
        'blurb' => 'Written-up answers to the things people ask more than once — and somewhere to put your own.',
        // Deliberately empty: welcome-email.twig prints this straight into an
        // href, and a site-relative path in an email resolves against the mail
        // client's own document, not the site. The guide opens with the
        // absolute address, built at send time from the page it is mounted on.
        'url'   => '',
        'core_roles' => [3],
        'guide_method' => 'guide_html',
        'guide_takes_roles' => true,
    ],
    /*
     * What this module STAMPS into core's points ledger (core 2.98.5,
     * estuaries\Points). An article earns its point the first time it becomes
     * public — written public, shared to everyone, an import checked into a
     * shelf folder, or restored — and keeps it if it is later made private or
     * deleted (Kevin, 2026-11-14: a stamp records that it happened). The
     * 3.18.0 migration stamped every article already public.
     */
    'actions' => [
        'article_published' => [
            'label'  => 'Knowledge Repo articles published',
            'points' => 1,
            'goal'   => 'Publish %d Knowledge Repo articles',
        ],
    ],

    /*
     * Badges for stocking the shelf.
     *
     * Declared here rather than in Achievements' badges.php because they are
     * about this module, and a module already ships its own widget and its own
     * guide. badges.php keeps the cross-cutting ones — the progression ladder,
     * the gifting badges — which are about the system rather than any one part
     * of it. Achievements merges the two and cannot tell them apart afterwards.
     *
     * `test` reads the same pre-computed stats array every other badge does;
     * $s['actions']['knowledgerepo.article_published'] is how many articles this person has published since the start date, and it is
     * always present even for somebody who has written nothing.
     *
     * THRESHOLDS ARE CALIBRATED, not invented — the rule badges.php sets out
     * and the reason its eleventh badge was cut for being unearnable. The whole
     * shelf is 13 live public articles from TWO authors, so a ladder at 1/3/10
     * is one somebody can climb and 25/50/100 would be decoration. First
     * article first: the gap this is meant to close is people who have never
     * written one.
     */
    'badges' => [

        'first_light' => [
            'title'     => 'First Light',
            'blurb'     => 'The first written-up answer is the one that proves Community is for you too.',
            'first'     => "You wrote something down. Somebody will find it.",
            'icon'      => 'fa-solid fa-lightbulb',
            'type'      => 'behaviour',
            'threshold' => 1,
            'test'      => static fn(array $s): bool => ($s['actions']['knowledgerepo.article_published'] ?? 0) >= 1,
            'progress'  => static fn(array $s): int => $s['actions']['knowledgerepo.article_published'] ?? 0,
            'goal_text' => 'Add an article to the Knowledge Repo',
        ],

        'shelf_stocker' => [
            'title'     => 'Shelf Stocker',
            'blurb'     => 'Three answers nobody has to work out twice.',
            'icon'      => 'fa-solid fa-book-bookmark',
            'type'      => 'behaviour',
            'threshold' => 3,
            'test'      => static fn(array $s): bool => ($s['actions']['knowledgerepo.article_published'] ?? 0) >= 3,
            'progress'  => static fn(array $s): int => $s['actions']['knowledgerepo.article_published'] ?? 0,
            'goal_text' => 'Add 3 articles to the Knowledge Repo',
        ],

        'the_reference' => [
            'title'     => 'The Reference',
            'blurb'     => 'Ten articles in. People go looking for your name now.',
            'icon'      => 'fa-solid fa-books',
            'type'      => 'behaviour',
            'threshold' => 10,
            'test'      => static fn(array $s): bool => ($s['actions']['knowledgerepo.article_published'] ?? 0) >= 10,
            'progress'  => static fn(array $s): int => $s['actions']['knowledgerepo.article_published'] ?? 0,
            'goal_text' => 'Add 10 articles to the Knowledge Repo',
        ],
    ],

    // Declares this module's dashboard widget. use_class and the page it
    // belongs to are resolved at scan time rather than written here, because
    // both differ between environments.
    // See estuaries_modules\Dashboard::declared_widgets().
    'widget'=>[
        'title'  => 'Knowledge Repo',
        'method' => 'widget',
        'class'  => 'es_krepo',
    ],
    // the quick links pane's entries for this module (core 2.65.0,
    // CoreQuicklinks): keyed by route, under whichever page carries it
    'quick_actions' => [
        'write' => ['label' => 'Add a Knowledge Repo article', 'icon' => 'fa-book-open', 'group' => 'create', 'order' => 40],
    ],
];
