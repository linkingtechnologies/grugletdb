# SPDX-License-Identifier: LGPL-3.0-only
"""Multi-statement workflows on one connection: what a transaction covers, and what it does not.

A workflow served by one HTTP request per statement has no transaction, so a failure leaves the earlier
statements in place; the same statements inside BEGIN ... COMMIT leave nothing. Both are run.
Concurrent workflows are in tests/sql/application_concurrency.py.
"""
from .data import Data

STATE = 'SELECT code, kind, status, team, updated FROM resources ORDER BY code'
HISTORY = 'SELECT resource, from_status, to_status, at FROM history ORDER BY id'


def script(data: Data):
    steps = [
        'CREATE TABLE resources(code TEXT PRIMARY KEY, kind TEXT NOT NULL, status TEXT NOT NULL, team TEXT, updated TEXT)',
        'CREATE TABLE history(id INTEGER PRIMARY KEY AUTOINCREMENT, resource TEXT NOT NULL, from_status TEXT, to_status TEXT NOT NULL, at TEXT NOT NULL)',
        'CREATE TABLE services(name TEXT PRIMARY KEY, places INTEGER NOT NULL CHECK(places >= 0))',
        'CREATE TABLE messages(number TEXT, channel TEXT, text TEXT, UNIQUE(number, channel))',
        "INSERT INTO services VALUES ('CUCINA', 3), ('SALA RADIO', 1)",
    ]
    kinds = ['VOLONTARIO', 'MEZZO', 'ATTREZZATURA']

    def move(code, status, at):
        return [['INSERT INTO history(resource, from_status, to_status, at) SELECT code, status, ?, ? FROM resources WHERE code = ?',
                 [status, at, code]],
                ['UPDATE resources SET status = ?, updated = ? WHERE code = ?', [status, at, code]]]

    # Registration followed by its first movement.
    for i in range(12):
        code, at = f'R{i:02d}', data.stamp()
        steps += ['BEGIN', ['INSERT INTO resources VALUES(?, ?, ?, ?, ?)', [code, kinds[i % 3], 'IN ATTESA', f'S{i % 4}', at]],
                  ['INSERT INTO history(resource, to_status, at) VALUES(?, ?, ?)', [code, 'IN ATTESA', at]], 'COMMIT']
    steps += [STATE, HISTORY]
    # Checkout: status and timestamp change together.
    for code in ('R00', 'R01', 'nessuno'):
        steps += ['BEGIN', *move(code, 'USCITA DEFINITIVA', '2024-03-02 18:00:00'), 'SELECT changes()', 'COMMIT']
    steps += [STATE, HISTORY]
    # Several resources to a service with limited places: the second assignment does not fit and is undone as a whole.
    for team, service in (('S2', 'CUCINA'), ('S3', 'SALA RADIO')):
        steps += ['BEGIN', 'SAVEPOINT assegna',
                  ['UPDATE resources SET status = ?, updated = ? WHERE team = ?', [service, '2024-03-02 19:00:00', team]],
                  ['UPDATE services SET places = places - (SELECT COUNT(*) FROM resources WHERE team = ?) WHERE name = ?', [team, service]],
                  'ROLLBACK', STATE, 'SELECT name, places FROM services ORDER BY name']
    # The same without a transaction: the first statement stays when the second fails.
    steps += [['UPDATE resources SET status = ? WHERE team = ?', ['SALA RADIO', 'S3']],
              ['UPDATE services SET places = places - ? WHERE name = ?', [3, 'SALA RADIO']],
              STATE, 'SELECT name, places FROM services ORDER BY name']
    # A team of people, vehicles and equipment moves together.
    steps += ['BEGIN',
              "INSERT INTO history(resource, from_status, to_status, at) SELECT code, status, 'CUCINA', '2024-03-03 07:00:00' FROM resources WHERE team = 'S2' AND status <> 'CUCINA'",
              "UPDATE resources SET status = 'CUCINA', updated = '2024-03-03 07:00:00' WHERE team = 'S2'",
              'SELECT changes()', 'COMMIT', STATE, HISTORY]
    # A message that arrives twice: look for it, then insert or update.
    for number, channel, text in (('1', 'Radio', 'primo'), ('2', 'Radio', 'secondo'), ('1', 'Radio', 'primo corretto'),
                                  ('1', 'Digitale', 'altro canale')):
        steps += ['BEGIN', ['SELECT COUNT(*) FROM messages WHERE number = ? AND channel = ?', [number, channel]],
                  ['UPDATE messages SET text = ? WHERE number = ? AND channel = ?', [text, number, channel]],
                  ['INSERT INTO messages SELECT ?, ?, ? WHERE NOT EXISTS (SELECT 1 FROM messages WHERE number = ? AND channel = ?)',
                   [number, channel, text, number, channel]], 'COMMIT']
    steps += ['SELECT number, channel, text FROM messages ORDER BY number, channel',
              'SELECT resource, COUNT(*), MAX(at) FROM history GROUP BY resource ORDER BY resource',
              'SELECT r.code, r.status, (SELECT to_status FROM history h WHERE h.resource = r.code ORDER BY h.at DESC, h.id DESC LIMIT 1) FROM resources r ORDER BY r.code']
    return steps
