#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Cross-check of the Python SQL engine (python/grugletdb/sql) against the PHP engine.

Every tests/sql/cases/*.sql file is one script (one statement per line, `--` comments, a leading `@reference-only `
is stripped, as tests/sql/differential.py groups them). Each script runs on a fresh LocalStore in PHP
(tests/sql/case_runner.php, all scripts of a batch in one process) and on a fresh store through
grugletdb.sql.connection.Connection in Python. Compared: per step status, rows (tagged), affected and error message
(the plan is not compared); then the key/value pairs of the final manifest state, with the random table and
index ids replaced by placeholders derived from the catalog names.

Usage: sqlengine_cross.py [--php PATH] [--php-arg ARG]... [--limit N] [--only NAME] [--engine E] [--batch N]
       [--timeout SECONDS] [--keep]
"""
import argparse
import json
import os
import re
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'python'))
CASES = ROOT / 'tests' / 'sql' / 'cases'
RUNNER = ROOT / 'tests' / 'sql' / 'case_runner.php'
HEX_ID = re.compile(rb'(?<![0-9a-f])[0-9a-f]{32}(?![0-9a-f])')
CATALOG_PREFIX = b'sql:s:'

sys.setrecursionlimit(10000)


def statements(path):
    out = []
    for line in path.read_text(encoding='utf-8').splitlines():
        line = line.strip()
        if line.startswith('@reference-only '):
            line = line[len('@reference-only '):]
        if line and not line.startswith('--'):
            out.append(line)
    return out


def load_scripts(only=None, limit=None):
    scripts = []
    for path in sorted(CASES.glob('*.sql')):
        if only and only not in path.stem:
            continue
        scripts.append((path.stem, statements(path)))
    return scripts[:limit] if limit else scripts


def php_run(php, php_args, scripts, store_root, engine, timeout, batch):
    """Runs the scripts in PHP, `batch` scripts per process. Returns {id: [step results]}."""
    env = dict(os.environ, GRUGLETDB_TEST_ENGINE=engine)
    env.pop('GRUGLETDB_TEST_KEY_FILE', None)
    results = {}
    for i in range(0, len(scripts), batch):
        chunk = [{'id': name, 'steps': steps} for name, steps in scripts[i:i + batch]]
        done = subprocess.run([php, *php_args, str(RUNNER), str(store_root)], input=json.dumps(chunk).encode(),
                              capture_output=True, env=env, timeout=timeout)
        if done.returncode or not done.stdout.startswith(b'['):
            raise RuntimeError('PHP case_runner failed (scripts %s)\n%s%s' % (
                ','.join(c['id'] for c in chunk), done.stdout[:2000].decode('utf-8', 'replace'),
                done.stderr[:2000].decode('utf-8', 'replace')))
        for case in json.loads(done.stdout):
            results[case['id']] = case['steps']
    return results


def py_tag_rows(rows):
    from grugletdb.sql import values
    return [[values.tag(v) for v in row] for row in rows]


def py_finish(conn):
    """case_runner rolls an open transaction back at the end of a script."""
    from grugletdb.sql.values import SqlError
    try:
        conn.execute('ROLLBACK', [])
    except SqlError:
        pass


def py_step(conn, sql):
    from grugletdb.sql.values import SqlError
    try:
        r = conn.execute(sql, [])
        return {'status': 'ok', 'rows': py_tag_rows(r.rows), 'affected': r.affected}
    except SqlError as e:
        return {'status': 'error', 'message': str(e.args[0]) if e.args else str(e)}
    except Exception as e:  # noqa: BLE001 - an engine defect, reported as a mismatch
        return {'status': 'error', 'class': type(e).__name__, 'message': 'python exception %r' % (e,)}


def py_run(steps, directory):
    """Runs one script on a fresh store. Returns (step results, db)."""
    from grugletdb.storage import writer
    from grugletdb.sql.connection import Connection
    db = writer.open_database(str(directory), durable=False)
    conn = Connection(db)
    out = [py_step(conn, sql) for sql in steps]
    py_finish(conn)
    return out, db


def normalize(items):
    """{key: value} with table/index ids replaced by <T:table> / <I:table.index> placeholders (catalog names)."""
    ids = {}
    for k, v in items:
        if k.startswith(CATALOG_PREFIX):
            try:
                t = json.loads(v)
            except ValueError:
                continue
            ids[t['id'].encode()] = b'<T:' + t['table'].encode() + b'>'
            for ix in t.get('indexes', []):
                ids[ix['id'].encode()] = b'<I:' + t['table'].encode() + b'.' + ix['name'].encode() + b'>'

    def sub(b):
        return HEX_ID.sub(lambda m: ids.get(m.group(0), m.group(0)), b)
    out = {}
    for k, v in items:
        out[sub(k)] = sub(v) if k.startswith(CATALOG_PREFIX) else v
    return out


def php_items(directory):
    from grugletdb.storage import reader
    return list(reader.open_head(str(directory)).items())


def py_items(db):
    return [(k, v) for k, v in db.items() if v is not None]


def diff_store(want, got):
    """First differing key between two normalized dicts, or None."""
    for k in sorted(set(want) | set(got)):
        if k not in got:
            return 'key only in PHP: %r = %r' % (k, want[k][:200])
        if k not in want:
            return 'key only in Python: %r = %r' % (k, got[k][:200])
        if want[k] != got[k]:
            return 'value differs at %r:\n      php: %r\n      py:  %r' % (k, want[k][:300], got[k][:300])
    return None


def step_diff(want, got):
    if want['status'] != got['status']:
        return 'status php=%s py=%s' % (want['status'], got['status'])
    if want['status'] == 'error':
        if want['message'] != got['message']:
            return 'error message\n      php: %s: %s\n      py:  %s' % (want.get('class'), want['message'], got['message'])
        return None
    if want['affected'] != got['affected']:
        return 'affected php=%s py=%s' % (want['affected'], got['affected'])
    if want['rows'] != got['rows']:
        a, b = want['rows'], got['rows']
        for i in range(max(len(a), len(b))):
            if i >= len(a) or i >= len(b) or a[i] != b[i]:
                return 'rows differ (php %d rows, py %d rows) first at row %d\n      php: %s\n      py:  %s' % (
                    len(a), len(b), i, json.dumps(a[i] if i < len(a) else None)[:300],
                    json.dumps(b[i] if i < len(b) else None)[:300])
    return None


def compare_script(name, steps, want, directory_php, directory_py):
    """Returns a list of difference descriptions (empty = match)."""
    diffs = []
    got, db = py_run(steps, directory_py)
    if len(want) != len(got):
        return ['step count php=%d py=%d' % (len(want), len(got))]
    for n, (sql, w, g) in enumerate(zip(steps, want, got), 1):
        d = step_diff(w, g)
        if d:
            diffs.append('%s step %d: %s\n    sql: %s' % (name, n, d, sql[:300]))
    try:
        d = diff_store(normalize(php_items(directory_php)), normalize(py_items(db)))
    except Exception as e:  # noqa: BLE001
        d = 'store dump failed: %r' % (e,)
    if d:
        diffs.append('%s final store: %s' % (name, d))
    return diffs


def parse_args(argv, description):
    p = argparse.ArgumentParser(description=description)
    p.add_argument('--php', default=os.environ.get('PHP', 'php'))
    p.add_argument('--php-arg', action='append', default=[])
    p.add_argument('--limit', type=int)
    p.add_argument('--only')
    p.add_argument('--engine', default='lsm-o1', help='PHP engine (default: the openSql default)')
    p.add_argument('--batch', type=int, default=8, help='scripts per PHP process')
    p.add_argument('--timeout', type=int, default=900, help='seconds per PHP process')
    p.add_argument('--keep', action='store_true', help='keep the temporary stores')
    return p, p.parse_args(argv)


def main():
    _, a = parse_args(sys.argv[1:], __doc__)
    scripts = load_scripts(a.only, a.limit)
    if not scripts:
        print('FAIL: no scripts selected')
        return 1
    work = Path(tempfile.mkdtemp(prefix='gdb-sqlcross-'))
    try:
        try:
            want = php_run(a.php, a.php_arg, scripts, work / 'php', a.engine, a.timeout, a.batch)
        except (RuntimeError, subprocess.TimeoutExpired) as e:
            print('FAIL: ' + str(e))
            return 1
        bad, shown = 0, 0
        for name, steps in scripts:
            try:
                diffs = compare_script(name, steps, want[name], work / 'php' / name, work / 'py' / name)
            except Exception as e:  # noqa: BLE001 - e.g. the Python engine is missing or crashed
                diffs = ['%s: python side failed: %s: %s' % (name, type(e).__name__, e)]
            if diffs:
                bad += 1
                if bad <= 5:
                    print('MISMATCH script %s (%d difference(s)); first:\n  %s' % (name, len(diffs), diffs[0]))
                    shown += 1
        total = len(scripts)
        print(('FAIL' if bad else 'PASS') + (': %d/%d scripts match PHP' % (total - bad, total)))
        return 1 if bad else 0
    finally:
        if a.keep:
            print('stores kept in', work)
        else:
            import shutil
            shutil.rmtree(work, ignore_errors=True)


if __name__ == '__main__':
    sys.exit(main())
