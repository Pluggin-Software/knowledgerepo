-- Each person's Knowledge Repo settings (3.12.0): for now, which view of a
-- folder they last chose (list, icons, columns or stacks). No row = list.
create table mdsg_krepo_prefs
(
    user_id      int                                 not null
        primary key,
    view         varchar(16) default 'list'          not null comment 'list | icons | columns | stacks',
    date_updated datetime    default current_timestamp null on update current_timestamp
)
    engine = InnoDB
    charset = utf8mb4
    comment = 'knowledge repo per-person settings';
