-- Outside shares (3.16.0): an article or a folder opened to someone with no
-- account here, view only.
--
-- A guest row names one outside address; it is the same row however often the
-- invitation is re-sent (krepo_external_guest_once), so a re-invite renews it
-- rather than adding another. A link row (3.17.0) is "anyone with the link".
--
-- A guest's token is never stored, only its SHA-256: a copy of this table (a
-- dump, a snapshot) opens nothing. An open link's token is also kept sealed with
-- this server's secrets.key (token_sealed, 3.17.0), so Copy link can show it
-- again; another server cannot open it. Every outside request re-checks the
-- row live: not revoked, not expired, and its creator still able to manage the
-- target (ExternalShares).
create table mdsg_krepo_external
(
    mdsg_krepo_external_id int auto_increment
        primary key,
    kind                   enum ('guest', 'link')              not null comment 'guest = a named outside address (3.16.0); link = anyone with the link (3.17.0)',
    target_type            enum ('article', 'category')        not null comment 'what is shared: an article, or a folder and whatever is filed in it now',
    target_id              int                                 not null comment 'mdsg_krepo_id or mdsg_krepo_cats_id',
    email                  varchar(254)                        null comment 'guest only; lower-cased',
    token_hash             char(64)                            not null comment 'sha256 of the token; the token itself is never stored',
    token_sealed           text                                null comment 'open links only: the token sealed with this server''s secrets.key so it can be shown again (Copy link); guests never',
    password_hash          varchar(255)                        null comment '3.17.0 open links only',
    created_by             int                                 not null comment 'user_id of the sharer; the share lives only while they may manage the target',
    date_created           timestamp default current_timestamp not null comment 'when the share was first made',
    expires_at             datetime                            not null comment 'no access after this; a renewal moves it',
    revoked_at             datetime                            null comment 'withdrawn when set; a re-invite clears it',
    revoked_by             int                                 null comment 'user_id who withdrew it',
    last_used_at           datetime                            null comment 'the last outside view',
    constraint krepo_external_token
        unique (token_hash),
    constraint krepo_external_guest_once
        unique (kind, target_type, target_id, email)
)
    engine = InnoDB
    charset = utf8mb4;

create index krepo_external_email
    on mdsg_krepo_external (email);
