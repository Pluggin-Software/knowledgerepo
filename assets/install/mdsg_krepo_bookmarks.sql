-- Bookmarks are a reader's own marks on articles, so they cannot go through
-- mdsg_krepo_cats_lu the way "My Personal Articles" does. That category works as
-- one shared row because a private article is already visible only to its
-- author — the visibility filter does the per-user work. A bookmark sits on a
-- PUBLIC article, so filing it that way would show everyone everyone else's
-- bookmarks and give every category count the wrong number.
create table mdsg_krepo_bookmarks
(
    mdsg_krepo_bookmarks_id int auto_increment
        primary key,
    user_id                 int                                 not null,
    mdsg_krepo_id           int                                 not null,
    date_added              timestamp default current_timestamp null,
    constraint krepo_bookmark_pair
        unique (user_id, mdsg_krepo_id)
)
    engine = InnoDB
    charset = utf8mb4
    comment = 'one row per reader per bookmarked article';

create index krepo_bookmark_article
    on mdsg_krepo_bookmarks (mdsg_krepo_id);
