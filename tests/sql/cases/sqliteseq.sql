-- sqlite_sequence: listed in sqlite_master from the first AUTOINCREMENT table on, readable, and set by INSERT/UPDATE/DELETE (a SQLite dump restores sequences this way).
create table a(x)
create table t(id integer primary key autoincrement, v)
create table b(y)
select * from sqlite_sequence
insert into t(v) values (1)
select * from sqlite_sequence
select name from sqlite_master where type='table' order by name
pragma table_info(sqlite_sequence)
drop table t
create table u(id integer primary key autoincrement, v unique)
insert into u(v) values ('a'),('b')
select * from sqlite_sequence order by name
delete from u where id=2
insert into u(v) values ('c')
select * from u
update sqlite_sequence set seq=100 where name='u'
insert into u(v) values ('d')
select id from u order by id
update sqlite_sequence set seq=seq+5
select name, seq from sqlite_sequence order by name
delete from sqlite_sequence
insert into sqlite_sequence values ('u', 500)
insert into u(v) values ('f')
select max(id) from u
select name, seq from sqlite_sequence order by name
insert into sqlite_sequence(name,seq) values ('t', 9)
insert into sqlite_sequence(seq,name) values (7, 'nonexistent')
select count(*) from sqlite_sequence where name='u'
select * from sqlite_sequence where seq > 1 and name like 'u%'
delete from sqlite_sequence where name='u'
select count(*) from sqlite_sequence where name='u'
insert into u(v) values ('g')
select id from u order by id
pragma table_info(sqlite_sequence)
drop table u
select name from sqlite_master order by name
DELETE FROM sqlite_sequence
CREATE TABLE w(id INTEGER PRIMARY KEY AUTOINCREMENT, v)
INSERT INTO "sqlite_sequence" VALUES('w',41)
INSERT INTO w(v) VALUES ('x')
SELECT id FROM w
SELECT name, seq FROM sqlite_sequence
