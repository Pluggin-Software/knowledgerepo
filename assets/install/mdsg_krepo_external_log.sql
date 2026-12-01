-- Every outside view of a shared article or folder (3.16.0). Nothing UPDATEs
-- a row, so while a view stands it is the record of who opened what; the
-- nightly sweep (3.17.0, ExternalShares::prune()) is the one thing that
-- deletes from it, trimming every share's log to the last year and clearing
-- it along with a share dead more than 90 days.
create table mdsg_krepo_external_log
(
    mdsg_krepo_external_log_id int auto_increment
        primary key,
    external_id                int                                 not null comment 'mdsg_krepo_external_id of the share used',
    article_id                 int                                 null comment 'null for a folder list view',
    ip                         varchar(45)                         not null comment 'address the view came from (IPv6 fits)',
    user_agent                 varchar(255) default ''             not null comment 'truncated to 255',
    date_viewed                timestamp    default current_timestamp not null comment 'when it was opened'
)
    engine = InnoDB
    charset = utf8mb4
    comment = 'every outside view; trimmed nightly (ExternalShares::prune())';

create index krepo_external_log_share
    on mdsg_krepo_external_log (external_id, date_viewed);
