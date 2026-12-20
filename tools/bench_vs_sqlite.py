"""SQLite side of tools/bench_vs_sqlite.php: the same workload on an in-memory database."""
import sqlite3
import sys
import time

n = int(sys.argv[1]) if len(sys.argv) > 1 else 20000
db = sqlite3.connect(':memory:', isolation_level=None)
db.execute('CREATE TABLE a(id INTEGER PRIMARY KEY, k INTEGER, v TEXT, x REAL)')
db.execute('CREATE TABLE b(id INTEGER PRIMARY KEY, a_id INTEGER, w INTEGER)')


def t(name, f):
    best = float('inf')
    for _ in range(3):
        s = time.perf_counter()
        f()
        best = min(best, time.perf_counter() - s)
    print('%-22s %8.4fs' % (name, best))


def q(sql, *p):
    return db.execute(sql, p).fetchall()


s = time.perf_counter()
db.execute('BEGIN')
for i in range(1, n + 1):
    db.execute('INSERT INTO a VALUES (?,?,?,?)', (i, i % 100, 'name%d' % i, i / 3))
    db.execute('INSERT INTO b VALUES (?,?,?)', (i, (i * 7) % n + 1, i % 10))
db.execute('COMMIT')
print('%-22s %8.4fs' % ('insert 2 tables', time.perf_counter() - s))
s = time.perf_counter()
db.execute('CREATE INDEX ia ON a(k)')
db.execute('CREATE INDEX ib ON b(a_id)')
print('%-22s %8.4fs' % ('create indexes', time.perf_counter() - s))
t('point select pk', lambda: [q('SELECT v FROM a WHERE id = ?', (i * 37) % n + 1) for i in range(1, 2001)])
t('indexed lookup', lambda: [q('SELECT id FROM a WHERE k = ?', i % 100) for i in range(200)])
t('full scan filter', lambda: q('SELECT COUNT(*) FROM a WHERE x > 100.5 AND v LIKE ?', '%9'))
t('group by', lambda: q('SELECT k, COUNT(*), AVG(x) FROM a GROUP BY k'))
t('order by limit', lambda: q('SELECT id FROM a ORDER BY x DESC LIMIT 100'))
t('join indexed', lambda: q('SELECT COUNT(*) FROM a JOIN b ON b.a_id = a.id WHERE b.w = 3'))
t('join + group', lambda: q('SELECT a.k, SUM(b.w) FROM a JOIN b ON b.a_id = a.id GROUP BY a.k'))


def upd():
    db.execute('BEGIN')
    for i in range(1, 2001):
        db.execute('UPDATE a SET x = ? WHERE id = ?', (i, (i * 13) % n + 1))
    db.execute('COMMIT')


t('update by pk', upd)
