#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Application-shaped queries at growing sizes and with concurrent clients, against the stdlib SQLite.

    application.py [--rows 1000,10000,50000,100000] [--clients 1,4,8,16] [--budget SECONDS] [--json FILE]

Synthetic worktable data: volunteers (--rows of them), as many movements, one vehicle in ten volunteers. GrugletDB
uses a durable local store, SQLite a WAL file with synchronous=FULL. Each query runs up to --repeat times or until
its share of the budget is spent; a query that fails (engine limits) is reported with its message, and one slower
than a third of the budget is not repeated at larger sizes. Both engines must return the same rows. The concurrent part runs
each number of client processes for --seconds on the smallest size of at least 10,000 rows (or the largest given):
indexed lookups, a page of a list, a dashboard count and, one time in five, a transaction that registers a
movement. Peak memory is memory_get_peak_usage() of the PHP process.
"""
import argparse
import datetime
import hashlib
import json
import math
import pathlib
import random
import shutil
import sqlite3
import subprocess
import sys
import tempfile
import time

HERE = pathlib.Path(__file__).resolve().parent
WORKER = HERE / 'application_worker.php'
PHP = [shutil.which('php') or 'php', '-n', '-d', 'memory_limit=2G']

SCHEMA = [
    'CREATE TABLE volontari(id INTEGER PRIMARY KEY, codicefiscale VARCHAR(16), cognome VARCHAR(250), nome VARCHAR(250), '
    'organizzazione VARCHAR(250), provincia VARCHAR(250), servizio VARCHAR(250), datainizioattestato DATE, '
    'datafineattestato DATE, turno VARCHAR(250), numggbenlegge INTEGER)',
    'CREATE TABLE mezzi(id INTEGER PRIMARY KEY, targa VARCHAR(250), organizzazione VARCHAR(250))',
    'CREATE TABLE movimenti(id INTEGER PRIMARY KEY, risorsa VARCHAR(250), a VARCHAR(250), dataora DATETIME)',
]
INDEXES = [
    'CREATE INDEX volontari_cf ON volontari(codicefiscale)',
    'CREATE INDEX volontari_org ON volontari(organizzazione)',
    'CREATE INDEX movimenti_risorsa ON movimenti(risorsa)',
    'CREATE INDEX movimenti_dataora ON movimenti(dataora)',
]
SERVICES = ['IN ATTESA DI SERVIZIO', 'CUCINA', 'SEGRETERIA', 'SALA RADIO', 'USCITA DEFINITIVA']


def dataset(n, seed=1):
    rng = random.Random(seed)
    base = datetime.date(2024, 3, 1)
    codes = [f'CF{i:07d}' for i in range(max(1, n * 2 // 3))]
    orgs = [f'Organizzazione {i:03d}' for i in range(max(5, n // 500))]
    volunteers = []
    for i in range(1, n + 1):
        start = base + datetime.timedelta(days=rng.randrange(10))
        end = start + datetime.timedelta(days=rng.randrange(3))
        volunteers.append([i, rng.choice(codes), f'Cognome{i % 997}', f'Nome{i % 89}', rng.choice(orgs),
                           rng.choice(['MI', 'PV', 'CR', 'BG', 'LO', None]), rng.choice(SERVICES), start.isoformat(),
                           end.isoformat(), f'T{rng.randrange(30):02d}', rng.choice([None, 0, 1, 2])])
    vehicles = [[i, f'AB{i:06d}', rng.choice(orgs)] for i in range(1, n // 10 + 2)]
    movements = []
    for i in range(1, n + 1):
        v = volunteers[rng.randrange(n)]
        movements.append([i, f'{v[2]} {v[3]}', rng.choice(SERVICES),
                          f'{base + datetime.timedelta(days=rng.randrange(10))} {rng.randrange(24):02d}:{rng.randrange(60):02d}:00'])
    return {'volontari': volunteers, 'mezzi': vehicles, 'movimenti': movements}


def queries(n):
    pivot = ''.join(f", MAX(CASE WHEN turno = 'T{i:02d}' THEN servizio ELSE '' END) AS `T{i:02d}`" for i in range(30))
    calendar = ('WITH RECURSIVE calendario(giorno) AS (SELECT MIN(DATE(datainizioattestato)) FROM volontari UNION ALL '
                "SELECT DATE(giorno, '+1 day') FROM calendario WHERE giorno < (SELECT MAX(DATE(datafineattestato)) FROM volontari)) "
                "SELECT strftime('%d/%m', giorno), COUNT(*), COUNT(DISTINCT codicefiscale) FROM calendario JOIN volontari "
                'ON DATE(datainizioattestato) <= giorno AND DATE(datafineattestato) >= giorno GROUP BY giorno ORDER BY giorno')
    return [
        ('point lookup by index', "SELECT id, cognome FROM volontari WHERE codicefiscale = 'CF0000042' ORDER BY id"),
        ('filtered page', "SELECT id, cognome, nome FROM volontari WHERE provincia = 'MI' AND servizio <> 'CUCINA' "
                          'ORDER BY cognome, nome, id LIMIT 20 OFFSET 40'),
        ('filtered count', "SELECT COUNT(*) FROM volontari WHERE provincia = 'MI' AND servizio <> 'CUCINA'"),
        ('deep pagination', f'SELECT id, cognome FROM volontari ORDER BY cognome, id LIMIT 20 OFFSET {n - 40}'),
        ('latest record', 'SELECT a FROM movimenti ORDER BY dataora DESC, id DESC LIMIT 1'),
        ('count distinct', 'SELECT provincia, COUNT(DISTINCT codicefiscale), COUNT(DISTINCT organizzazione) FROM volontari GROUP BY provincia ORDER BY 1'),
        ('large group by', 'SELECT codicefiscale, datainizioattestato, COUNT(*) FROM volontari GROUP BY codicefiscale, datainizioattestato HAVING COUNT(*) > 1'),
        ('anti-join NOT IN', 'SELECT COUNT(*) FROM mezzi WHERE organizzazione NOT IN (SELECT DISTINCT organizzazione FROM volontari)'),
        ('correlated EXISTS', 'SELECT SUM(CASE WHEN EXISTS (SELECT 1 FROM volontari v WHERE v.organizzazione = mezzi.organizzazione) THEN 1 ELSE 0 END) FROM mezzi'),
        ('join on concatenation', "SELECT COUNT(*) FROM movimenti m JOIN volontari v ON v.cognome || ' ' || v.nome = m.risorsa WHERE m.id <= 1000"),
        ('pivot 30 columns', f'SELECT organizzazione, codicefiscale{pivot} FROM volontari GROUP BY organizzazione, codicefiscale'),
        ('calendar range join', calendar),
    ]


def quantiles(values):
    ordered = sorted(values)
    return {f'p{p}': ordered[max(0, math.ceil(len(ordered) * p / 100) - 1)] for p in (50, 95, 99)}


def digest(rows):
    # One JSON text per row, in byte order: the worker computes the same.
    lines = sorted(json.dumps(r, ensure_ascii=False, separators=(',', ':')) for r in rows)
    return hashlib.sha256('\n'.join(lines).encode()).hexdigest()


def php(job, timeout):
    run = subprocess.run(PHP + [str(WORKER)], input=json.dumps(job), capture_output=True, text=True, encoding='utf-8',
                         timeout=timeout)
    if run.returncode or not run.stdout.startswith('{'):
        sys.exit('worker failed: ' + run.stdout[-1500:] + run.stderr[-1500:])
    return json.loads(run.stdout)


def open_sqlite(path):
    lite = sqlite3.connect(path, isolation_level=None, timeout=60)
    lite.execute('PRAGMA synchronous=FULL')
    return lite


def load_sqlite(path, data):
    lite = open_sqlite(path)
    lite.execute('PRAGMA journal_mode=WAL')
    start = time.perf_counter()
    for sql in SCHEMA:
        lite.execute(sql)
    for table, rows in data.items():
        for i in range(0, len(rows), 1000):
            lite.execute('BEGIN')
            lite.executemany(f'INSERT INTO {table} VALUES({",".join("?" * len(rows[0]))})', rows[i:i + 1000])
            lite.execute('COMMIT')
    for sql in INDEXES:
        lite.execute(sql)
    lite.close()
    return time.perf_counter() - start


def time_sqlite(path, sql, repeat, seconds):
    lite = open_sqlite(path)
    times, rows, spent = [], None, time.perf_counter()
    while len(times) < repeat and (not times or time.perf_counter() - spent < seconds):
        t = time.perf_counter()
        rows = [list(r) for r in lite.execute(sql)]
        times.append((time.perf_counter() - t) * 1000)
    lite.close()
    return times, rows


def bulk(n):
    """200 inserts and 200 updates, each batch in one transaction."""
    inserts = [[10_000_000 + i, f'Cognome{i} Nome', 'CUCINA', '2024-03-12 08:00:00'] for i in range(200)]
    updates = [[SERVICES[i % 5], 1 + i * 7 % n] for i in range(200)]
    return [('200 prepared inserts', 'INSERT INTO movimenti VALUES(?, ?, ?, ?)', inserts),
            ('200 prepared updates', 'UPDATE volontari SET servizio = ? WHERE id = ?', updates)]


def scale(args, directory, n, skip):
    data = dataset(n)
    lite, store = directory + '/lite.db', directory + '/gruglet'
    rows_file = directory + '/rows.jsonl'
    with open(rows_file, 'w', encoding='utf-8') as handle:
        for table, rows in data.items():
            for row in rows:
                handle.write(json.dumps([table, row]) + '\n')
    lite_load = load_sqlite(lite, data)
    loaded = php({'action': 'load', 'store': store, 'schema': SCHEMA, 'indexes': INDEXES, 'rows': rows_file}, 7200)
    size = sum(f.stat().st_size for f in pathlib.Path(store).rglob('*') if f.is_file())
    out = {'rows': n, 'load_s': {'gruglet': loaded['seconds'], 'sqlite': lite_load}, 'load_peak_mb': loaded['peak_mb'],
           'syncs': loaded['syncs'], 'store_mb': size / 1048576, 'queries': {}}
    print(f"\n{n} rows: load {loaded['seconds']:.1f} s (SQLite {lite_load:.2f} s), peak {loaded['peak_mb']:.0f} MB, "
          f"{loaded['syncs']} syncs, {size / 1048576:.0f} MB on disk", flush=True)
    print(f"  {'query':24} {'runs':>4} {'p50 ms':>10} {'p95 ms':>10} {'p99 ms':>10} {'SQLite p50':>11} {'peak MB':>8}  plan")
    for name, sql in queries(n):
        if name in skip:
            print(f'  {name:24} skipped: over the budget at {skip[name]} rows')
            continue
        got = php({'action': 'query', 'store': store, 'sql': sql, 'repeat': args.repeat, 'seconds': args.budget}, 3600)
        times, expected = time_sqlite(lite, sql, args.repeat, args.budget)
        if 'error' in got:
            out['queries'][name] = {'error': got['error']}
            print(f"  {name:24} refused: {got['error']}", flush=True)
            continue
        if got['digest'] != digest(expected):
            sys.exit(f'FAIL {n} rows, {name}: the rows differ from SQLite ({got["count"]} against {len(expected)})')
        q, s = quantiles(got['ms']), quantiles(times)
        out['queries'][name] = {'runs': len(got['ms']), 'ms': q, 'sqlite_ms': s, 'peak_mb': got['peak_mb'],
                                'plan': got['plan'], 'rows': got['count']}
        print(f"  {name:24} {len(got['ms']):4} {q['p50']:10.1f} {q['p95']:10.1f} {q['p99']:10.1f} {s['p50']:11.2f} "
              f"{got['peak_mb']:8.0f}  {got['plan']}", flush=True)
        if q['p50'] > args.budget * 1000 / 3:
            skip[name] = n
    for name, sql, params in bulk(n):
        got = php({'action': 'write', 'store': store, 'sql': sql, 'params': params}, 3600)
        connection = open_sqlite(lite)
        start = time.perf_counter()
        connection.execute('BEGIN')
        connection.executemany(sql, params)
        connection.execute('COMMIT')
        reference = (time.perf_counter() - start) * 1000
        connection.close()
        out['queries'][name] = {'ms': got['ms'], 'sqlite_ms': reference, 'syncs': got['syncs']}
        print(f"  {name:24} {'1':>4} {got['ms']:10.1f} {'':>10} {'':>10} {reference:11.2f} {got['peak_mb']:8.0f}  "
              f"{got['syncs']} syncs", flush=True)
    return out, store, lite


def concurrency(args, n, store, lite):
    out = []
    print(f"\nconcurrent clients, {n} rows, {args.seconds} s each (one operation in five writes)")
    print(f"  {'engine':8} {'clients':>7} {'ops/s':>8} {'p50 ms':>8} {'p95 ms':>8} {'p99 ms':>8} {'conflicts':>9} {'peak MB':>8}")
    for clients in args.clients:
        for engine, target in (('gruglet', store), ('sqlite', lite)):
            barrier = f'{target}.start-{clients}'
            job = {'action': 'client', 'store': target, 'barrier': barrier, 'seconds': args.seconds, 'rows': n}
            command = (PHP + [str(WORKER)] if engine == 'gruglet' else [sys.executable, str(pathlib.Path(__file__)), '--client'])
            processes = []
            for k in range(clients):
                p = subprocess.Popen(command, stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
                p.stdin.write(json.dumps(dict(job, client=k + clients * 1000)))
                p.stdin.close()
                p.stdin = None
                processes.append(p)
            time.sleep(1.5)
            pathlib.Path(barrier).touch()
            results = []
            for p in processes:
                stdout, stderr = p.communicate(timeout=args.seconds + 600)
                if p.returncode:
                    sys.exit(f'client failed: {(stdout + stderr)[-1500:]}')
                results.append(json.loads(stdout))
            latencies = [x for r in results for x in r['ms']]
            q = quantiles(latencies)
            one = {'engine': engine, 'clients': clients, 'ops_s': len(latencies) / args.seconds, 'ms': q,
                   'conflicts': sum(r['conflicts'] for r in results), 'peak_mb': max(r['peak_mb'] for r in results)}
            out.append(one)
            peak = f"{one['peak_mb']:8.0f}" if engine == 'gruglet' else f"{'-':>8}"
            print(f"  {engine:8} {clients:7} {one['ops_s']:8.0f} {q['p50']:8.1f} {q['p95']:8.1f} {q['p99']:8.1f} "
                  f"{one['conflicts']:9} {peak}", flush=True)
    return out


def operation(rng, n, client, sequence):
    """The statements of one request: a read, or (one time in five) a transaction that registers a movement."""
    kind = rng.randrange(10)
    if kind < 2:
        code = rng.randrange(1, n + 1)
        return True, [('INSERT INTO movimenti VALUES(?, ?, ?, ?)',
                       [20_000_000 + client * 1_000_000 + sequence, f'client {client}', 'CUCINA', '2024-03-12 09:00:00']),
                      ('UPDATE volontari SET servizio = ? WHERE id = ?', ['CUCINA', code])]
    if kind < 6:
        return False, [('SELECT id, cognome, nome FROM volontari WHERE codicefiscale = ?', [f'CF{rng.randrange(max(1, n * 2 // 3)):07d}'])]
    if kind < 8:
        return False, [('SELECT id, risorsa, a FROM movimenti ORDER BY dataora DESC, id DESC LIMIT 20', [])]
    return False, [('SELECT COUNT(*) FROM volontari WHERE organizzazione = ?', [f'Organizzazione {rng.randrange(max(5, n // 500)):03d}'])]


def sqlite_client():
    job = json.loads(sys.stdin.read())
    lite, rng = open_sqlite(job['store']), random.Random(job['client'])
    while not pathlib.Path(job['barrier']).exists():
        time.sleep(0.005)
    end, times, sequence = time.perf_counter() + job['seconds'], [], 0
    while time.perf_counter() < end:
        sequence += 1
        write, statements = operation(rng, job['rows'], job['client'], sequence)
        start = time.perf_counter()
        if write:
            lite.execute('BEGIN IMMEDIATE')
        for sql, params in statements:
            lite.execute(sql, params).fetchall()
        if write:
            lite.execute('COMMIT')
        times.append((time.perf_counter() - start) * 1000)
    print(json.dumps({'ms': times, 'conflicts': 0, 'peak_mb': 0}))


def main():
    if sys.argv[1:] == ['--client']:
        sqlite_client()
        return
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    numbers = lambda text: [int(x) for x in text.split(',') if x]
    parser.add_argument('--rows', type=numbers, default=[1000, 10000, 50000, 100000])
    parser.add_argument('--clients', type=numbers, default=[1, 4, 8, 16])
    parser.add_argument('--repeat', type=int, default=20)
    parser.add_argument('--budget', type=float, default=15, help='seconds per query and size')
    parser.add_argument('--seconds', type=int, default=20, help='length of each concurrent run')
    parser.add_argument('--json', help='also write the measurements to this file')
    args = parser.parse_args()
    if any(n < 100 for n in args.rows):
        parser.error('--rows must be at least 100')
    report = {'sqlite': sqlite3.sqlite_version, 'sizes': []}
    skip = {}
    concurrent_at = next((n for n in sorted(args.rows) if n >= 10000), max(args.rows))
    for n in sorted(args.rows):
        with tempfile.TemporaryDirectory(prefix='grugletdb-app-', ignore_cleanup_errors=True) as directory:
            out, store, lite = scale(args, directory, n, skip)
            report['sizes'].append(out)
            if n == concurrent_at and args.clients:
                report['concurrency'] = {'rows': n, 'runs': concurrency(args, n, store, lite)}
        if args.json:
            pathlib.Path(args.json).write_text(json.dumps(report, indent=1), encoding='utf-8')
    print(f'\nSQLite {sqlite3.sqlite_version}; every query that ran returned the same rows in both engines.')


if __name__ == '__main__':
    main()
