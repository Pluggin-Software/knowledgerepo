-- Who a PRIVATE article or PRIVATE category has been shared with (3.5.0).
--
-- One row per grant: a target (an article, or a category acting as a shared
-- folder) and a grantee (one user, or everyone holding one role). Rows are the
-- current state, not a history: removing someone deletes their row.
--
-- A grant only ever means anything while its target is private. A public
-- article is readable by everyone already, so making one public deletes its
-- rows; a category cannot change privacy after it is made.
--
-- can_edit: 0 read only, 1 may also change the title, body and secret field.
-- Sharing, privacy, filing and deletion stay with the article's author (and a
-- category's owner) whatever this says.
create table mdsg_krepo_shares
(
    mdsg_krepo_shares_id int auto_increment
        primary key,
    target_type          enum ('article', 'category')        not null,
    target_id            int                                 not null,
    grantee_type         enum ('user', 'role')               not null,
    grantee_id           int                                 not null,
    can_edit             tinyint(1) default 0                not null,
    added_by             int                                 null,
    date_added           timestamp  default current_timestamp null,
    constraint krepo_share_once
        unique (target_type, target_id, grantee_type, grantee_id)
)
    engine = InnoDB
    charset = utf8mb4;

create index krepo_share_grantee
    on mdsg_krepo_shares (grantee_type, grantee_id);
