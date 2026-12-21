#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""One SQL workload on every storage profile and on SQLite WAL, with the results compared before the times.

Both sides commit durably: GrugletDB syncs files and directories, SQLite runs WAL with synchronous=FULL.
SQLite is driven from its Python binding and GrugletDB from PHP, except o1-python, which runs the Python port
with the settings of the PHP o1 profile. --source and --baseline apply to the PHP sources only.
"""
import argparse, hashlib, json, math, os, pathlib, platform, random, shutil, sqlite3, subprocess, sys, tempfile, time

ROOT = pathlib.Path(__file__).resolve().parents[1]
PROFILES = {
    'unpacked': 'historical unpacked engine (lsm-binary)',
    'packed': 'legacy packed profile (lsm-packed)',
    'o1-unpacked': 'ordered indexes without block packing',
    'o1-packed': 'ordered indexes with block packing',
    'o1-group': 'ordered, packed, group commit (fixed window, no byte budget)',
    'o1': 'default lsm-o1',
    'o1-python': 'default lsm-o1, Python port',
    'sqlite': 'SQLite WAL, synchronous=FULL',
}
SCHEMA = [
    'CREATE TABLE items(id INTEGER PRIMARY KEY, sku TEXT, status TEXT, owner INTEGER, category INTEGER, price INTEGER, note TEXT)',
    'CREATE UNIQUE INDEX items_sku ON items(sku)',
    'CREATE INDEX items_category_price ON items(category, price)',
    # Declared before the selective one: only statistics can prefer the second.
    'CREATE INDEX items_status ON items(status)',
    'CREATE INDEX items_owner ON items(owner)',
]
INSERT = 'INSERT INTO items VALUES(?,?,?,?,?,?,?)'


def plan(rows, reads, writes, workers, seed, inserts=320, levels=(4, 16)):
    r = random.Random(seed)
    categories, owners = 50, max(1, rows // 10)

    def row(i):
        return [i, f'sku-{i:08d}', 'closed' if i % 20 == 0 else 'open', r.randrange(owners),
                r.randrange(categories), r.randrange(10000), 'note %08d ' % i + 'x' * r.randrange(8, 64)]

    def some(n, make):
        return [make() for _ in range(n)]

    def identifier():
        return r.randrange(1, rows + 1)

    def select(name, sql, statements, ordered=False):
        return {'name': name, 'sql': sql, 'statements': statements, 'ordered': ordered, 'write': False}

    def change(name, sql, statements):
        return {'name': name, 'sql': sql, 'statements': statements, 'ordered': False, 'write': True}

    data = [row(i) for i in range(1, rows + 1)]
    low = lambda: r.randrange(9000)
    deleted = r.sample(range(1, rows + 1), min(writes, rows // 2))
    classes = [
        select('point by rowid', 'SELECT sku, price FROM items WHERE id=?', some(reads, lambda: [identifier()])),
        select('point by unique key', 'SELECT id, price FROM items WHERE sku=?',
               some(reads, lambda: [f'sku-{identifier():08d}'])),
        select('index range', 'SELECT id, price FROM items WHERE category=? AND price BETWEEN ? AND ?',
               some(reads, lambda: (lambda c, p: [c, p, p + 1000])(r.randrange(categories), low()))),
        select('order by limit', 'SELECT id, price FROM items WHERE category=? ORDER BY price, id LIMIT 10',
               some(reads, lambda: [r.randrange(categories)]), True),
        select('covering index', 'SELECT price FROM items WHERE category=?',
               some(reads, lambda: [r.randrange(categories)])),
        select('count', 'SELECT count(*) FROM items WHERE category=?',
               some(reads, lambda: [r.randrange(categories)])),
        select('distinct', 'SELECT DISTINCT category FROM items', some(max(3, reads // 10), lambda: [])),
        select('two indexes', 'SELECT id FROM items WHERE status=? AND owner=?',
               some(reads, lambda: ['open', r.randrange(owners)])),
        change('insert', INSERT, [row(rows + i) for i in range(1, writes + 1)]),
        change('update', 'UPDATE items SET price=? WHERE id=?', some(writes, lambda: [r.randrange(10000), identifier()])),
        change('delete', 'DELETE FROM items WHERE id=?', [[i] for i in deleted]),
    ]
    concurrent = []
    for w in range(workers):
        statements = []
        for i in range(writes * 2):
            if i % 5:
                statements.append(['SELECT price FROM items WHERE id=?', [identifier()]])
            else:
                # Every worker changes its own rows: the final state does not depend on the interleaving.
                target = rows + writes + 1 + w * writes * 2 + i
                statements.append([INSERT, [target] + row(target)[1:]])
        concurrent.append(statements)
    # Inserts only, the load under which writers can share a commit. Every level adds rows of its own.
    target, phases = rows + writes + 1 + workers * writes * 2, {}
    for level in levels:
        phases[f'inserts-{level}'] = []
        for _ in range(level):
            own = range(target, target + inserts // level)
            phases[f'inserts-{level}'].append([[INSERT, [i] + row(i)[1:]] for i in own])
            target += inserts // level
    return {**phases, 'insert_levels': list(levels), 'schema': SCHEMA, 'insert': INSERT, 'rows': data,
            'first': ['SELECT sku, price FROM items WHERE id=?', [rows // 2]],
            'classes': classes, 'concurrent': concurrent, 'verify': 'SELECT * FROM items ORDER BY id'}


def canonical(rows, ordered):
    lines = ['|'.join('~' if v is None else str(v) for v in r) for r in rows]
    if not ordered:
        lines.sort()
    return '\n'.join(lines) + '\n'


def peak_kib():
    try:
        for line in pathlib.Path('/proc/self/status').read_text().splitlines():
            if line.startswith('VmHWM:'):
                return int(line.split()[1])
    except OSError:
        return None


def sqlite_open(path):
    c = sqlite3.connect(path, timeout=60, isolation_level=None)
    c.execute('PRAGMA synchronous=FULL')
    return c


def sqlite_worker(action, directory, plan_path, extra):
    work = json.loads(pathlib.Path(plan_path).read_text())
    path = str(pathlib.Path(directory) / 'database.sqlite')
    if action == 'load':
        pathlib.Path(directory).mkdir(parents=True)
        c = sqlite_open(path)
        c.execute('PRAGMA journal_mode=WAL')
        for sql in work['schema']:
            c.execute(sql)
        start = time.perf_counter()
        for i in range(0, len(work['rows']), 100):
            c.execute('BEGIN IMMEDIATE')
            c.executemany(work['insert'], work['rows'][i:i + 100])
            c.execute('COMMIT')
        print(json.dumps({'seconds': time.perf_counter() - start, 'counters': None, 'peak_kib': peak_kib()}))
    elif action == 'run':
        start = time.perf_counter()
        c = sqlite_open(path)
        first = c.execute(*work['first']).fetchall()
        opened = (time.perf_counter() - start) * 1000
        classes = {}
        for item in work['classes']:
            latencies, digest = [], hashlib.sha256()
            for params in item['statements']:
                at = time.perf_counter()
                cursor = c.execute(item['sql'], params)
                rows = cursor.fetchall()
                latencies.append((time.perf_counter() - at) * 1000)
                digest.update((f'{cursor.rowcount}\n' if item['write'] else canonical(rows, item['ordered'])).encode())
            classes[item['name']] = {'latencies_ms': latencies, 'digest': digest.hexdigest(), 'counters': None}
        print(json.dumps({'first_query_ms': opened, 'classes': classes, 'peak_kib': peak_kib(),
                          'first_digest': hashlib.sha256(canonical(first, False).encode()).hexdigest()}))
    elif action == 'worker':
        barrier, worker = pathlib.Path(extra[0]), int(extra[1])
        c = sqlite_open(path)
        print('READY', flush=True)
        while not barrier.exists():
            time.sleep(.001)
        latencies, start = [], time.perf_counter()
        for sql, params in work[extra[2]][worker]:
            at = time.perf_counter()
            c.execute(sql, params).fetchall()
            latencies.append((time.perf_counter() - at) * 1000)
        print(json.dumps({'latencies_ms': latencies, 'seconds': time.perf_counter() - start,
                          'conflicts': None, 'peak_kib': peak_kib(), 'counters': None}))
    else:
        rows = sqlite_open(path).execute(work['verify']).fetchall()
        print(json.dumps({'digest': hashlib.sha256(canonical(rows, True).encode()).hexdigest()}))


def python_import():
    """Imports the port before any clock starts, as the PHP worker requires its sources first."""
    sys.path.insert(0, str(ROOT / 'python'))
    from grugletdb.sql.connection import Connection
    from grugletdb.storage import writer
    return Connection, writer


def python_open(directory):
    Connection, writer = python_import()
    # What PHP openDatabase('lsm-o1', $store, 32, 256, 64) does in the o1 profile; group commit is on in both.
    return Connection(writer.open_database(str(directory), compact_threshold=32, collect_every=256, retain=64))


def python_execute(c, sql, params=()):
    # TEXT is bytes in the Python port.
    return c.execute(sql.encode(), [v.encode() if isinstance(v, str) else v for v in params])


def python_rows(result):
    return [[v.decode() if isinstance(v, bytes) else v for v in row] for row in result.rows]


def python_worker(action, directory, plan_path, extra):
    work = json.loads(pathlib.Path(plan_path).read_text())
    python_import()
    if action == 'load':
        c = python_open(directory)
        for sql in work['schema']:
            python_execute(c, sql)
        insert = c.prepare(work['insert'].encode())
        start = time.perf_counter()
        for i in range(0, len(work['rows']), 100):
            python_execute(c, 'BEGIN')
            for row in work['rows'][i:i + 100]:
                insert.execute([v.encode() if isinstance(v, str) else v for v in row])
            python_execute(c, 'COMMIT')
        print(json.dumps({'seconds': time.perf_counter() - start, 'counters': None, 'peak_kib': peak_kib()}))
    elif action == 'run':
        start = time.perf_counter()
        c = python_open(directory)
        first = python_rows(python_execute(c, *work['first']))
        opened = (time.perf_counter() - start) * 1000
        classes = {}
        for item in work['classes']:
            latencies, digest = [], hashlib.sha256()
            for params in item['statements']:
                at = time.perf_counter()
                result = python_execute(c, item['sql'], params)
                latencies.append((time.perf_counter() - at) * 1000)
                digest.update((f'{c.changes()}\n' if item['write']
                               else canonical(python_rows(result), item['ordered'])).encode())
            classes[item['name']] = {'latencies_ms': latencies, 'digest': digest.hexdigest(), 'counters': None}
        print(json.dumps({'first_query_ms': opened, 'classes': classes, 'peak_kib': peak_kib(),
                          'first_digest': hashlib.sha256(canonical(first, False).encode()).hexdigest()}))
    elif action == 'worker':
        barrier, worker = pathlib.Path(extra[0]), int(extra[1])
        c = python_open(directory)
        print('READY', flush=True)
        while not barrier.exists():
            time.sleep(.001)
        latencies, start = [], time.perf_counter()
        for sql, params in work[extra[2]][worker]:
            at = time.perf_counter()
            python_execute(c, sql, params)
            latencies.append((time.perf_counter() - at) * 1000)
        print(json.dumps({'latencies_ms': latencies, 'seconds': time.perf_counter() - start,
                          'conflicts': None, 'peak_kib': peak_kib(), 'counters': None}))
    else:
        rows = python_rows(python_execute(python_open(directory), work['verify']))
        print(json.dumps({'digest': hashlib.sha256(canonical(rows, True).encode()).hexdigest()}))


def command(profile, action, directory, plan_path, *extra, source=None):
    if profile in ('sqlite', 'o1-python'):
        flag = '--sqlite-worker' if profile == 'sqlite' else '--python-worker'
        return [sys.executable, str(pathlib.Path(__file__).resolve()), flag, action,
                str(directory), str(plan_path), *map(str, extra)]
    return ['php', '-n', '-d', 'memory_limit=512M', str(ROOT / 'benchmarks/profiles_worker.php'), action, profile,
            str(directory), str(plan_path), *map(str, extra)]


def call(profile, action, directory, plan_path, source):
    environment = dict(os.environ, **({'GDB_SRC': str(source)} if source else {}))
    return json.loads(subprocess.check_output(command(profile, action, directory, plan_path),
                                              text=True, env=environment, timeout=1800))


def percentiles(values):
    ordered = sorted(values)
    at = lambda p: round(ordered[max(0, min(len(ordered) - 1, math.ceil(len(ordered) * p) - 1))], 3)
    return {'ops': len(values), 'ops_s': round(1000 * len(values) / sum(values), 1),
            'p50_ms': at(.5), 'p95_ms': at(.95), 'p99_ms': at(.99)}


def size(directory):
    files = [f for f in directory.rglob('*') if f.is_file()]
    objects = [f for f in files if 'objects' in f.relative_to(directory).parts]
    return {'bytes': sum(f.stat().st_size for f in files), 'files': len(files), 'objects': len(objects)}


def concurrent(profile, directory, plan_path, barrier, workers, source, phase):
    environment = dict(os.environ, **({'GDB_SRC': str(source)} if source else {}))
    processes = [subprocess.Popen(command(profile, 'worker', directory, plan_path, barrier, w, phase),
                                  stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True, env=environment)
                 for w in range(workers)]
    try:
        for process in processes:
            if process.stdout.readline().strip() != 'READY':
                raise RuntimeError(f'{profile}: worker did not start: {process.communicate(timeout=30)[1]}')
        start = time.perf_counter()
        barrier.touch()
        results = []
        for process in processes:
            out, err = process.communicate(timeout=1800)
            if process.returncode:
                raise RuntimeError(f'{profile}: {err}{out}')
            results.append(json.loads(out))
        wall = time.perf_counter() - start
    finally:
        for process in processes:
            if process.poll() is None:
                process.kill()
    latencies = [x for r in results for x in r['latencies_ms']]
    summary = percentiles(latencies)
    summary['ops_s'] = round(len(latencies) / wall, 1)
    counted = all(r['counters'] is not None for r in results)
    summary['conflicts'] = sum(r['conflicts'] for r in results) if counted else None
    summary['file_syncs'] = sum(r['counters']['file_syncs'] for r in results) if counted else None
    summary['directory_syncs'] = sum(r['counters']['directory_syncs'] for r in results) if counted else None
    return summary


def one(label, profile, work, plan_path, base, workers, source):
    directory = base / label
    loaded = call(profile, 'load', directory, plan_path, source)
    after_load = size(directory)
    ran = call(profile, 'run', directory, plan_path, source)
    shared = concurrent(profile, directory, plan_path, base / f'{label}.start', workers, source, 'concurrent')
    inserting = {str(n): concurrent(profile, directory, plan_path, base / f'{label}.{n}.start', n, source,
                                    f'inserts-{n}') for n in work['insert_levels']}
    verified = call(profile, 'verify', directory, plan_path, source)
    logical = sum(len(str(v)) for row in work['rows'] for v in row)
    classes = {}
    for name, item in ran['classes'].items():
        classes[name] = percentiles(item['latencies_ms'])
        classes[name]['digest'] = item['digest']
        classes[name]['counters'] = item['counters']
    counters = loaded['counters']
    return {
        'load_rows_s': round(len(work['rows']) / loaded['seconds'], 1),
        'load_counters': counters,
        'load_write_amplification': None if counters is None else round(counters['temp_bytes_written'] / logical, 2),
        'load_storage': after_load,
        'first_query_ms': round(ran['first_query_ms'], 3),
        'classes': classes,
        'concurrent': shared,
        'inserting': inserting,
        'peak_rss_kib': max(x for x in (loaded['peak_kib'], ran['peak_kib']) if x is not None)
        if loaded['peak_kib'] is not None else None,
        'storage': size(directory),
        'digests': {'first': ran['first_digest'], 'final': verified['digest'],
                    **{name: item['digest'] for name, item in ran['classes'].items()}},
    }


def median(values):
    ordered = sorted(values)
    return ordered[len(ordered) // 2]


def report(result):
    profiles = list(result['profiles'])
    trials = result['trials']
    pick = lambda p, f: median([f(t[p]) for t in trials])
    lines = [f"# Storage profile comparison", '',
             f"{result['rows']} rows, {result['reads']} reads and {result['writes']} writes per class, "
             f"{result['workers']} concurrent processes, {result['inserts']} concurrent inserts per level, "
             f"median of {len(trials)} trials. "
             f"PHP {result['php']}, Python {result['python']}, SQLite {result['sqlite']}, {result['platform']}.", '',
             'Every profile returned the same rows for every statement and the same final table.', '',
             *(f'- `{name}`: {text}' for name, text in result['profiles'].items()), '',
             'One machine, a virtual disk, short runs: the figures compare the profiles with each other and promise '
             'nothing elsewhere. SQLite and o1-python run in Python, the other profiles in PHP (without opcache). '
             '`-` is a figure the side does not expose.', '']

    def table(title, rows):
        lines.extend([f'## {title}', '', '| Measure | ' + ' | '.join(profiles) + ' |',
                      '| --- |' + ' ---: |' * len(profiles)])
        for label, getter in rows:
            cells = []
            for p in profiles:
                try:
                    cells.append(f'{pick(p, getter):g}')
                except TypeError:
                    cells.append('-')
            lines.append(f'| {label} | ' + ' | '.join(cells) + ' |')
        lines.append('')

    names = list(trials[0][profiles[0]]['classes'])
    table('Median latency, ms (one statement, autocommit)',
          [(n, lambda t, n=n: t['classes'][n]['p50_ms']) for n in names]
          + [('first query after opening', lambda t: t['first_query_ms'])])
    table('95th percentile, ms', [(n, lambda t, n=n: t['classes'][n]['p95_ms']) for n in names])
    table('99th percentile, ms', [(n, lambda t, n=n: t['classes'][n]['p99_ms']) for n in names])
    table('Throughput, statements per second', [(n, lambda t, n=n: t['classes'][n]['ops_s']) for n in names]
          + [('load, rows per second', lambda t: t['load_rows_s']),
             ('concurrent, statements per second', lambda t: t['concurrent']['ops_s'])])
    table('Concurrency', [('p95 ms', lambda t: t['concurrent']['p95_ms']),
                          ('p99 ms', lambda t: t['concurrent']['p99_ms']),
                          ('commit conflicts retried', lambda t: t['concurrent']['conflicts']),
                          ('file syncs', lambda t: t['concurrent']['file_syncs']),
                          ('directory syncs', lambda t: t['concurrent']['directory_syncs'])])
    table('Concurrent inserts (no reads)', [
        (f'{n} processes, {label}', lambda t, n=n, key=key: t['inserting'][n][key])
        for n in trials[0][profiles[0]]['inserting']
        for label, key in (('inserts per second', 'ops_s'), ('p50 ms', 'p50_ms'), ('p99 ms', 'p99_ms'),
                           ('file syncs', 'file_syncs'), ('directory syncs', 'directory_syncs'))])
    table('Resources', [
        ('bytes after load', lambda t: t['load_storage']['bytes']),
        ('files after load', lambda t: t['load_storage']['files']),
        ('objects after load', lambda t: t['load_storage']['objects']),
        ('bytes at the end', lambda t: t['storage']['bytes']),
        ('files at the end', lambda t: t['storage']['files']),
        ('write amplification of the load', lambda t: t['load_write_amplification']),
        ('file syncs of the load', lambda t: t['load_counters']['file_syncs']),
        ('directory syncs of the load', lambda t: t['load_counters']['directory_syncs']),
        ('compactions during the load', lambda t: t['load_counters']['published']),
        # Measured only with a byte budget.
        ('compaction input bytes during the load', lambda t: t['load_counters']['planned_input_bytes'] or None),
        ('block reads, point by rowid', lambda t: t['classes']['point by rowid']['counters']['block_reads']),
        ('cache hits, point by rowid', lambda t: t['classes']['point by rowid']['counters']['cache_hits']),
        ('peak resident KiB', lambda t: t['peak_rss_kib']),
    ])
    return '\n'.join(lines)


def main():
    if sys.argv[1:2] == ['--sqlite-worker']:
        return sqlite_worker(sys.argv[2], sys.argv[3], sys.argv[4], sys.argv[5:])
    if sys.argv[1:2] == ['--python-worker']:
        return python_worker(sys.argv[2], sys.argv[3], sys.argv[4], sys.argv[5:])
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--rows', type=int, default=5000)
    parser.add_argument('--reads', type=int, default=100)
    parser.add_argument('--writes', type=int, default=40)
    parser.add_argument('--workers', type=int, default=4)
    parser.add_argument('--inserts', type=int, default=320, help='inserts of each concurrent insert level')
    parser.add_argument('--write-workers', type=int, nargs='+', default=[4, 16])
    parser.add_argument('--repeat', type=int, default=3)
    parser.add_argument('--seed', type=int, default=1)
    parser.add_argument('--profiles', nargs='+', choices=list(PROFILES), default=list(PROFILES))
    parser.add_argument('--source', type=pathlib.Path, help='another src directory to measure instead')
    parser.add_argument('--baseline', type=pathlib.Path,
                        help='a second src directory: every PHP profile also runs on it, in the same trials')
    parser.add_argument('--output-dir', type=pathlib.Path, required=True)
    args = parser.parse_args()
    if min(args.rows // 2, args.reads, args.writes, args.workers, args.repeat, *args.write_workers,
           *(args.inserts // n for n in args.write_workers if n > 0)) < 1:
        parser.error('sizes must be positive')
    work = plan(args.rows, args.reads, args.writes, args.workers, args.seed, args.inserts, args.write_workers)
    args.output_dir.mkdir(parents=True, exist_ok=True)
    # One group per profile: its runs on the two sources are adjacent, so a slow spell of the machine hits both.
    groups = [[(p, p, args.source)] + ([(f'{p}@baseline', p, args.baseline)]
              if args.baseline and p not in ('sqlite', 'o1-python') else []) for p in args.profiles]
    result = {'rows': args.rows, 'reads': args.reads, 'writes': args.writes, 'workers': args.workers,
              'inserts': args.inserts,
              'seed': args.seed, 'platform': platform.platform(), 'sqlite': sqlite3.sqlite_version, 'python': platform.python_version(),
              'php': subprocess.check_output(['php', '-n', '-r', 'echo PHP_VERSION;'], text=True),
              'source': 'working tree' if args.source is None else 'other revision',
              'profiles': {label: PROFILES[p] + (', baseline source' if label != p else '')
                           for group in groups for label, p, _ in group}, 'trials': []}
    for trial in range(args.repeat):
        base = pathlib.Path(tempfile.mkdtemp(prefix='grugletdb-profiles-'))
        try:
            plan_path = base / 'plan.json'
            plan_path.write_text(json.dumps(work))
            # A different profile goes first in every trial, and the two sources take turns within a profile.
            turn = trial % len(groups)
            order = [entry for group in groups[turn:] + groups[:turn] for entry in (group[::-1] if trial % 2 else group)]
            rows = {}
            for label, profile, source in order:
                rows[label] = one(label, profile, work, plan_path, base, args.workers, source)
                print(f'trial {trial + 1} {label}: done', flush=True)
            first = order[0][0]
            for label, row in rows.items():
                wrong = [k for k, v in row['digests'].items() if v != rows[first]['digests'][k]]
                if wrong:
                    raise SystemExit(f'{label} and {first} disagree on: {", ".join(wrong)}; no times reported')
            result['trials'].append(rows)
        finally:
            shutil.rmtree(base, ignore_errors=True)
        (args.output_dir / 'profiles.json').write_text(json.dumps(result, indent=1) + '\n')
    (args.output_dir / 'profiles.md').write_text(report(result))
    print(args.output_dir / 'profiles.md')


if __name__ == '__main__':
    main()
