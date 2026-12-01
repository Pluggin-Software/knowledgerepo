-- An article can sit under more than one category, so the two are joined
-- through this table rather than a column on the article. Same shape as
-- core_tasks_cats_lu.
create table mdsg_krepo_cats_lu
(
    mdsg_krepo_cats_lu_id int auto_increment
        primary key,
    mdsg_krepo_id         int not null,
    mdsg_krepo_cats_id    int not null,
    constraint krepo_cat_pair
        unique (mdsg_krepo_id, mdsg_krepo_cats_id)
)
    engine = InnoDB
    charset = utf8mb4;

create index krepo_lu_cat
    on mdsg_krepo_cats_lu (mdsg_krepo_cats_id);
