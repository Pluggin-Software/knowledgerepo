-- Shelf categories are shared across the repo rather than owned by a user: two
-- people filing under "Printers" mean the same shelf. Since 3.5.0 a user can
-- also keep PRIVATE categories of their own (user_id + is_private below).
create table mdsg_krepo_cats
(
    mdsg_krepo_cats_id int auto_increment
        primary key,
    title              varchar(200)                       null,
    sort_order         int       default 0                null comment 'order the categories are listed in',
    date_created       datetime  default current_timestamp null,
    deleted            tinyint(1) default 0               null,
    is_system          tinyint(1) default 0               null comment 'the module manages this one; not editable or deletable by an admin',
    -- 3.5.0: a private category belongs to user_id and acts as a shared
    -- folder: sharing it (mdsg_krepo_shares, target_type 'category') shares
    -- every private article filed under it. NULL owner = a shelf category.
    user_id            int                                null comment 'owner of a private category; NULL for a shelf category',
    is_private         tinyint(1) default 0               not null comment '1 = visible to its owner and whoever it is shared with',
    -- 3.12.0: folders nest. A shelf folder sits only inside a shelf folder, a
    -- private one only inside its owner's private folders (KnowledgeRepo\FolderTree).
    parent_id          int                                null comment 'the folder this one is inside; NULL = top level (3.12.0)'
)
    engine = InnoDB
    charset = utf8mb4
    comment = 'knowledge repo categories';

create index krepo_cats_title
    on mdsg_krepo_cats (title);

create index krepo_cats_parent
    on mdsg_krepo_cats (parent_id);
