# SPDX-License-Identifier: LGPL-3.0-only
"""Metadata queries an application sends: the reflection of PHP-CRUD-API on SQLite, with its bound dummy
database name, the table listings of dashboards, and the sequence table that numbers worktable records."""
from .data import Data, meta_columns

TABLES = ('SELECT t.name as "TABLE_NAME", t.type as "TABLE_TYPE" FROM sqlite_master t WHERE t.type IN (\'table\', \'view\') '
          'AND \'\' IN (\'\', ?) ORDER BY "TABLE_NAME"')
COLUMNS = ('SELECT "name" AS "COLUMN_NAME", case when "notnull"==1 then \'no\' else \'yes\' end as "IS_NULLABLE", '
           'lower("type") AS "DATA_TYPE", 2147483647 AS "CHARACTER_MAXIMUM_LENGTH", 0 AS "NUMERIC_PRECISION", '
           '0 AS "NUMERIC_SCALE", \'\' AS "COLUMN_TYPE" FROM pragma_table_info(?) WHERE \'\' IN (\'\', ?) ORDER BY "cid"')
PRIMARY = 'SELECT "name" as "COLUMN_NAME" FROM pragma_table_info(?) WHERE "pk"=1 AND \'\' IN (\'\', ?)'
FOREIGN = ('SELECT "from" AS "COLUMN_NAME", "table" AS "REFERENCED_TABLE_NAME" FROM pragma_foreign_key_list(?) '
           'WHERE \'\' IN (\'\', ?)')
NAMES = ['app_worktable1', 'app_worktable2', 'Allegati', 'app_elenco', 'mancante']


def script(data: Data):
    steps = [
        f"CREATE TABLE app_worktable1 ({meta_columns()}, targa VARCHAR(250), data1 DATE, note TEXT, PRIMARY KEY (id))",
        'CREATE INDEX app_worktable1_uuid ON app_worktable1 (uuid)',
        'CREATE TABLE app_worktable2 (Id INTEGER PRIMARY KEY AUTOINCREMENT, Nome VARCHAR(50) NOT NULL UNIQUE, Peso NUMERIC(10,2) DEFAULT 1.5, '
        'Attivo BOOLEAN, Foto BLOB, Creato TIMESTAMP DEFAULT CURRENT_TIMESTAMP)',
        'CREATE TABLE Allegati (scheda INTEGER REFERENCES app_worktable2(Id), riga INTEGER, nome TEXT, PRIMARY KEY (scheda, riga))',
        'CREATE VIEW app_elenco AS SELECT id, targa FROM app_worktable1 WHERE is_deleted IS NULL',
    ]
    for database in ('main.db', ''):
        steps.append([TABLES, [database]])
        for name in NAMES:
            steps += [[COLUMNS, [name, database]], [PRIMARY, [name, database]], [FOREIGN, [name, database]]]
    steps += [f'PRAGMA table_info({name})' for name in NAMES]
    steps += [
        "SELECT name FROM sqlite_master WHERE type='table' AND name LIKE 'app_%' ORDER BY name",
        'INSERT INTO app_worktable1 (id, targa) VALUES (100000, \'AB001CD\')',
        'SELECT * FROM `app_worktable1`',
        # The id of a new worktable record, as the Camila API takes it.
        'CREATE TABLE IF NOT EXISTS app_worktableseq (id integer)',
    ]
    for _ in range(3):
        steps += ['SAVEPOINT camila_genid', 'UPDATE app_worktableseq SET id = id + 1',
                  'INSERT INTO app_worktableseq SELECT 100000 WHERE NOT EXISTS (SELECT 1 FROM app_worktableseq)',
                  'SELECT id FROM app_worktableseq', 'RELEASE camila_genid']
    return steps
