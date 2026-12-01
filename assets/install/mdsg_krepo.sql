create table mdsg_krepo
(
    mdsg_krepo_id int auto_increment
        primary key,
    title         varchar(250)                        not null,
    -- longtext, not mediumtext: converting the old utf8mb3 table to utf8mb4
    -- promotes it, so a fresh install has to match or the two schemas diverge
    content       longtext                            not null,
    -- The visible words of `content`, maintained by KnowledgeRepo::save_article()
    -- through content_to_text(). It exists because the fulltext index below used
    -- to sit on the HTML, which made every class name, inline style and URL a
    -- searchable word: six of thirteen articles matched "style", and "test"
    -- found one whose only match was a data-testid in pasted markup.
    -- Derived, never authored. Nothing reads it but the index.
    content_text  longtext                            null,
    -- "Secret Field": a password or similar, ENCRYPTED with estuaries\Secrets
    -- (the key is /config/secrets.key, which a database dump does not carry).
    -- Written and read only by KnowledgeRepo::seal_secret()/open_secret().
    -- Never searched and never indexed: the ciphertext has no words in it.
    secret_field  text                                null,
    -- Which mdsg_krepo_revisions.revision_no this article currently shows
    -- (3.11.0). Usually the newest; after a restore, the one restored, with
    -- the later ones still there to roll forward to. NULL only for an article
    -- with no history yet, which then reads as its newest revision.
    current_revision int                              null,
    user_id       int                                 not null,
    is_private    tinyint(1) default 0                not null comment '0-public, 1-private. A private article is visible only to its author — admins included.',
    -- 3.14.0: an article made from a dropped file. imported_from is the file's
    -- name, kept for good; import_unchecked is 1 until its author has looked
    -- at it ("Looks right", or a save in the editor). Imports are saved private.
    imported_from    varchar(255)                     null,
    import_unchecked tinyint(1) default 0             not null,
    date_added    timestamp  default current_timestamp null,
    date_modified timestamp                           null on update current_timestamp,
    deleted       int        default 0                not null
)
    engine = InnoDB
    charset = utf8mb4;

create index krepo_title
    on mdsg_krepo (title);

-- Searched with MATCH ... AGAINST. The TEXT column, not the HTML one — see
-- content_text above. Renamed from krepo_content so the 3.3.2 migration can
-- tell a converted table from one that was never touched.
create fulltext index krepo_text
    on mdsg_krepo (title, content_text);
