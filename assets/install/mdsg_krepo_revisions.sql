-- Every saved version of an article (3.11.0). Append-only: a row is never
-- updated or deleted.
--
-- mdsg_krepo always holds the CURRENT version, so nothing that reads articles
-- changes. Each save that changes the title, the text or the Secret Field
-- appends a row here with the article as it now stands, and points
-- mdsg_krepo.current_revision at it.
--
-- Restoring an old version adds NO row: it copies that version back into
-- mdsg_krepo and moves current_revision to it. Every version after it stays
-- in the list, so restoring one of those is the roll forward. Only an edit
-- makes a new revision — and an edit made while an older one is current
-- records it in based_on, so the list can say which version it grew from.
--
-- secret_field is the ciphertext exactly as mdsg_krepo held it (estuaries\Secrets,
-- key in /config/secrets.key), so an old secret is no more readable here than
-- the current one is there.
--
-- is_baseline marks the row the 3.11.0 migration wrote for an article that
-- predates history. Who wrote that text is not recorded anywhere, so user_id
-- is the article's author and the date its last known change.
create table mdsg_krepo_revisions
(
    mdsg_krepo_revisions_id int auto_increment
        primary key,
    mdsg_krepo_id           int                                  not null,
    revision_no             int                                  not null,
    title                   varchar(250)                         not null,
    content                 longtext                             not null,
    secret_field            text                                 null,
    user_id                 int                                  null comment 'who saved it',
    date_saved              timestamp  default current_timestamp null,
    based_on                int                                  null comment 'the revision_no that was current when this was saved, when that was not the newest — an edit made after a restore',
    is_baseline             tinyint(1) default 0                 not null comment 'written by the 3.11.0 migration from an article older than history',
    constraint krepo_revision_once
        unique (mdsg_krepo_id, revision_no)
)
    engine = InnoDB
    charset = utf8mb4;
