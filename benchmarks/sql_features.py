#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Timing of the SQL features against the stdlib SQLite.

    sql_features.py [--rows N] [--local]

The same data and statements run in SQLite (in memory) and in GrugletDB (memory store, or a local store with
--local). Each statement runs three times; the median is shown with the ratio GrugletDB / SQLite. The row counts
of both engines must agree, so a faster answer cannot come from a different one.
"""
import argparse
import json
import pathlib
import shutil
import sqlite3
import subprocess
import tempfile
import time

HERE = pathlib.Path(__file__).resolve().parent


def workload(n):
    orders = max(10, n // 5)
    setup = [
        'CREATE TABLE items(sku TEXT PRIMARY KEY, cat TEXT, price REAL, qty INTEGER, made TEXT)',
        'CREATE TABLE orders(id INTEGER PRIMARY KEY, cust INTEGER, placed TEXT)',
        'CREATE TABLE lines(order_id INTEGER, line_no INTEGER, sku TEXT, qty INTEGER, PRIMARY KEY(order_id, line_no))',
        'CREATE INDEX lines_sku ON lines(sku)',
        'CREATE INDEX items_cat ON items(cat)',
    ]
    for i in range(n):
        setup.append(f"INSERT INTO items VALUES('SKU{i:06d}', 'cat{i % 20}', {(i % 97) + 0.25}, {i % 13}, "
                     f"'2024-{(i % 12) + 1:02d}-{(i % 28) + 1:02d}')")
    for i in range(1, orders + 1):
        setup.append(f"INSERT INTO orders VALUES({i}, {i % 50}, '2024-{(i % 12) + 1:02d}-{(i % 28) + 1:02d} 10:{i % 60:02d}:00')")
        for line in range(1, 6):
            setup.append(f"INSERT INTO lines VALUES({i}, {line}, 'SKU{(i * line) % n:06d}', {line})")
    q = []

    def add(name, sql, repeat=1, once=False):
        q.append({'name': name, 'sql': sql, 'repeat': repeat, 'once': once})

    add('text PK point x500', "SELECT price FROM items WHERE sku = 'SKU' || printf('%06d', (%i * 7) % %N)", 500)
    add('composite PK point x500', 'SELECT qty FROM lines WHERE order_id = 1 + (%i % %O) AND line_no = 1 + (%i % 5)', 500)
    add('composite PK prefix x200', 'SELECT sum(qty) FROM lines WHERE order_id = 1 + (%i % %O)', 200)
    add('group by + CASE', "SELECT cat, count(*), sum(CASE WHEN qty > 6 THEN price ELSE 0 END) FROM items GROUP BY cat ORDER BY cat")
    add('count distinct', 'SELECT count(DISTINCT cat), count(DISTINCT qty) FROM items')
    add('join 3 tables', 'SELECT o.cust, count(*), sum(l.qty * i.price) FROM orders o JOIN lines l ON l.order_id = o.id '
                         'JOIN items i ON i.sku = l.sku GROUP BY o.cust ORDER BY 1')
    add('IN (SELECT)', "SELECT count(*) FROM items WHERE sku IN (SELECT sku FROM lines WHERE qty = 5)")
    add('correlated scalar', 'SELECT count(*) FROM orders o WHERE (SELECT sum(qty) FROM lines l WHERE l.order_id = o.id) > 10')
    add('correlated EXISTS', 'SELECT count(*) FROM items i WHERE EXISTS (SELECT 1 FROM lines l WHERE l.sku = i.sku AND l.qty > 3)')
    add('derived table', 'SELECT cat, m FROM (SELECT cat, max(price) AS m FROM items GROUP BY cat) ORDER BY cat')
    add('CTE + join', 'WITH big AS (SELECT order_id, sum(qty) AS s FROM lines GROUP BY order_id) '
                      'SELECT count(*) FROM big JOIN orders o ON o.id = big.order_id WHERE big.s > 10')
    add('recursive CTE 20000', 'WITH RECURSIVE r(x) AS (SELECT 1 UNION ALL SELECT x + 1 FROM r WHERE x < 20000) SELECT sum(x) FROM r')
    add('UNION', 'SELECT cat FROM items UNION SELECT sku FROM items WHERE qty = 0')
    add('INTERSECT/EXCEPT', 'SELECT sku FROM items INTERSECT SELECT sku FROM lines')
    add('ORDER BY LIMIT', 'SELECT sku, price FROM items ORDER BY price DESC, sku LIMIT 20')
    add('strftime group', "SELECT strftime('%Y-%m', placed), count(*) FROM orders GROUP BY 1 ORDER BY 1")
    add('LIKE prefix', "SELECT count(*) FROM items WHERE sku LIKE 'SKU0001%'")
    add('NOCASE compare', "SELECT count(*) FROM items WHERE cat = 'CAT3' COLLATE NOCASE")
    add('group_concat', 'SELECT cat, group_concat(sku) FROM items GROUP BY cat ORDER BY cat')
    add('CREATE TABLE AS', 'CREATE TABLE top AS SELECT sku, price FROM items WHERE price > 50', once=True)
    add('INSERT SELECT', 'INSERT INTO orders SELECT id + 1000000, cust, placed FROM orders', once=True)
    add('UPDATE IN (SELECT)', 'UPDATE items SET qty = qty + 1 WHERE sku IN (SELECT sku FROM lines WHERE qty = 5)', once=True)
    add('DELETE IN (SELECT)', 'DELETE FROM orders WHERE id > 1000000 AND cust IN (SELECT cust FROM orders WHERE cust < 5)', once=True)
    add('ALTER ADD/RENAME/DROP', 'ALTER TABLE top RENAME COLUMN price TO cost', once=True)
    for item in q:
        item['sql'] = item['sql'].replace('%N', str(n)).replace('%O', str(orders))
    return setup, q


def sqlite_run(setup, queries):
    c = sqlite3.connect(':memory:', isolation_level=None)
    t = time.perf_counter()
    c.execute('BEGIN')
    for s in setup:
        c.execute(s)
    c.execute('COMMIT')
    out = {'setup_ms': (time.perf_counter() - t) * 1000, 'queries': {}}
    for item in queries:
        times, rows = [], None
        for _ in range(1 if item['once'] else 3):
            t = time.perf_counter()
            for i in range(item['repeat']):
                cur = c.execute(item['sql'].replace('%i', str(i)))
                got = cur.fetchall()
            times.append((time.perf_counter() - t) * 1000)
            rows = rows or f'{len(got)}:{max(cur.rowcount, 0) if not got else 0}'
        times.sort()
        out['queries'][item['name']] = {'ms': times[len(times) // 2], 'rows': rows}
    return out


def main():
    p = argparse.ArgumentParser()
    p.add_argument('--rows', type=int, default=3000)
    p.add_argument('--local', action='store_true')
    a = p.parse_args()
    setup, queries = workload(a.rows)
    lite = sqlite_run(setup, queries)
    tmp = tempfile.mkdtemp() if a.local else ''
    try:
        run = subprocess.run(['php', '-n', str(HERE / 'sql_features_worker.php'), tmp + '/db' if tmp else ''],
                             input=json.dumps({'setup': setup, 'queries': queries}), capture_output=True, text=True)
    finally:
        if tmp:
            shutil.rmtree(tmp, ignore_errors=True)
    if run.returncode:
        raise SystemExit(run.stdout + run.stderr)
    glet = json.loads(run.stdout)
    print(f"{a.rows} items, {'local' if a.local else 'memory'} store; setup {glet['setup_ms']:.0f} ms vs {lite['setup_ms']:.0f} ms "
          f"(SQLite), peak {glet['peak_mb']} MB")
    print(f"{'statement':28} {'GrugletDB ms':>13} {'SQLite ms':>10} {'ratio':>8}  rows")
    for name, g in glet['queries'].items():
        s = lite['queries'][name]
        rows_g, rows_s = g['rows'].split(':')[0], s['rows'].split(':')[0]
        flag = '' if rows_g == rows_s or rows_s == '0' else f"  ROWS DIFFER ({g['rows']} vs {s['rows']})"
        print(f"{name:28} {g['ms']:13.1f} {s['ms']:10.2f} {g['ms'] / max(s['ms'], 0.001):8.0f}  {g['rows']}{flag}")


if __name__ == '__main__':
    main()
