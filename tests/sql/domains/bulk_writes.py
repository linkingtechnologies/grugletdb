# SPDX-License-Identifier: LGPL-3.0-only
"""Bulk writes and synchronisation: imports of 200 rows, upserts, affected rows, keys and rollbacks."""
from .data import Data

INSERT = 'INSERT INTO inv(id, code, name, qty, note) VALUES(?, ?, ?, ?, ?)'
UPSERT = ('INSERT INTO inv(code, name, qty, note) VALUES(?, ?, ?, ?) ON CONFLICT(code) DO UPDATE SET '
          'name = excluded.name, qty = excluded.qty, note = excluded.note')
CHANGES = 'SELECT changes(), last_insert_rowid()'
TOTALS = 'SELECT COUNT(*), SUM(qty), MAX(id) FROM inv'


def script(data: Data):
    def row(i):
        return [f'C{i:04d}', data.pick(['tenda', 'brandina', "lampada dell'area", 'gruppo città']), data.rng.randrange(50),
                data.pick([None, '', ' ', 'ok'])]

    steps = [
        'CREATE TABLE inv(id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE, name TEXT, qty INTEGER NOT NULL DEFAULT 0 CHECK(qty >= 0), note TEXT)',
        'CREATE INDEX inv_name ON inv(name)',
        'CREATE TABLE log(id INTEGER PRIMARY KEY, inv_id INTEGER NOT NULL REFERENCES inv(id), delta INTEGER)',
        'PRAGMA foreign_keys = ON',
    ]
    # A batch of 200 repeated prepared inserts, with the keys chosen by the source system.
    imported = [[1000 + i] + row(i) for i in range(200)]
    steps += ['BEGIN'] + [[INSERT, r] for r in imported] + ['COMMIT', CHANGES,
              # AUTOINCREMENT continues after the largest explicit key, also once that row is gone.
              ['INSERT INTO inv(code) VALUES(?)', ['next']], CHANGES, 'DELETE FROM inv WHERE code = \'next\'',
              "INSERT INTO inv(code) VALUES('after')", CHANGES, 'SELECT name, seq FROM sqlite_sequence ORDER BY name']
    # Partial updates that touch zero, one and many rows.
    steps += [['UPDATE inv SET qty = ? WHERE code = ?', [7, 'missing']], CHANGES,
              ['UPDATE inv SET qty = ? WHERE code = ?', [7, 'C0001']], CHANGES,
              ['UPDATE inv SET note = ? WHERE qty < ?', ['poche', 10]], CHANGES,
              'UPDATE inv SET qty = qty WHERE 1', CHANGES]
    steps += ['BEGIN'] + [['UPDATE inv SET qty = qty + ?, note = ? WHERE id = ?', [data.rng.randrange(3), data.pick([None, '']), 1000 + i]]
                          for i in range(200)] + ['COMMIT', CHANGES,
              "SELECT COUNT(*), SUM(note IS NULL), SUM(note = '') FROM inv"]
    # Duplicate keys during synchronisation: rejected, ignored, replaced, merged.
    steps += [[INSERT, [1000, 'C9999', 'x', 1, None]], [INSERT, [9000, 'C0000', 'x', 1, None]],
              ['INSERT OR IGNORE INTO inv(code, qty) VALUES(?, ?)', ['C0000', 3]], CHANGES,
              ['INSERT OR REPLACE INTO inv(id, code, qty) VALUES(?, ?, ?)', [1000, 'C0000', 3]], CHANGES,
              ['INSERT OR REPLACE INTO inv(id, code, qty) VALUES(?, ?, ?)', [1001, 'C0002', 4]], CHANGES,
              ['INSERT INTO inv(code) VALUES(?) ON CONFLICT(code) DO NOTHING', ['C0003']], CHANGES,
              [UPSERT, ['C0003', 'aggiornata', 11, '']], CHANGES]
    # The same data sent twice leaves the same state.
    batch = [row(i) for i in range(100, 300)]
    for _ in range(2):
        steps += ['BEGIN'] + [[UPSERT, r] for r in batch] + ['COMMIT', CHANGES,
                  'SELECT code, name, qty, note FROM inv ORDER BY code']
    # Multi-row statements, and one that fails halfway: none of its rows remain.
    values = ', '.join(f"('M{i:03d}', {i % 5})" for i in range(200))
    steps += [f'INSERT INTO inv(code, qty) VALUES {values}', CHANGES,
              "INSERT INTO inv(code, qty) VALUES ('Z1', 1), ('Z2', 1), ('C0100', 1), ('Z3', 1)", CHANGES,
              "INSERT INTO inv(code, qty) VALUES ('Z4', 1), ('Z5', -1)", CHANGES,
              'UPDATE inv SET qty = qty - 1', CHANGES,
              'INSERT INTO log(inv_id, delta) VALUES (1, 1)', 'DELETE FROM inv WHERE code LIKE \'M%\'', CHANGES,
              'INSERT INTO log(inv_id, delta) VALUES (1001, 1)', 'DELETE FROM inv WHERE id = 1001', CHANGES]
    # A failure inside a transaction: the statement is undone, the transaction goes on until it is rolled back.
    steps += ['BEGIN', "INSERT INTO inv(code, qty) VALUES('T1', 1)", "INSERT INTO inv(code, qty) VALUES('T1', 2)",
              "INSERT INTO inv(code, qty) VALUES('T2', 2)", CHANGES, 'ROLLBACK', CHANGES,
              'BEGIN', "INSERT INTO inv(code, qty) VALUES('T3', 1)",
              "INSERT INTO inv(code, qty) VALUES('T3', 2)", CHANGES, 'COMMIT']
    # Violations name the table and columns as declared, and a CHECK by its name or its text.
    steps += ['CREATE TABLE Items(Id INTEGER PRIMARY KEY, Code TEXT NOT NULL UNIQUE, Qty INTEGER CONSTRAINT Positive CHECK(Qty > 0), '
              'Top INTEGER, CHECK ( Top  >=  Qty ), UNIQUE(Top, Qty))',
              "INSERT INTO Items VALUES(1, 'a', 1, 5)",
              "INSERT INTO Items VALUES(1, 'b', 1, 6)", "INSERT INTO Items VALUES(2, 'a', 1, 7)",
              "INSERT INTO Items VALUES(3, 'c', 1, 5)", 'INSERT INTO Items(Id) VALUES(4)',
              "INSERT INTO Items VALUES(5, 'e', 0, 8)", "INSERT INTO Items VALUES(6, 'f', 9, 8)",
              'ALTER TABLE Items RENAME COLUMN Top TO Ceiling', "INSERT INTO Items VALUES(7, 'g', 9, 8)",
              'UPDATE Items SET Code = NULL', 'INSERT OR IGNORE INTO Items VALUES(8, NULL, 1, 9)', CHANGES]
    # The table totals follow every look at the counters.
    return [s for step in steps for s in ([step, TOTALS] if step == CHANGES else [step])]
