#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Python automatic compaction against PHP.

1. The Python policy functions choose the same slice as CompactionPolicy for random run-size lists.
2. A store written by Python with compact_threshold=8 keeps its run count bounded, holds every row, and passes
   PHP Integrity::check with the same report as Python's.

Usage: compaction_cross.py [--php PATH] [--php-arg ARG]...
"""
import argparse
import json
import random
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.sql import integrity  # noqa: E402
from grugletdb.sql.connection import Connection  # noqa: E402
from grugletdb.storage import writer  # noqa: E402


def php(args, *argv):
    r = subprocess.run([args.php, *args.php_arg, *map(str, argv)], capture_output=True, text=True)
    if r.returncode:
        raise SystemExit('PHP failed: ' + r.stderr[-400:])
    return json.loads(r.stdout.strip().splitlines()[-1])


def main():
    p = argparse.ArgumentParser()
    p.add_argument('--php', default='php')
    p.add_argument('--php-arg', action='append', default=[])
    args = p.parse_args()
    rng = random.Random(7)
    lists = [[rng.choice([1, 2, 3, 8, 50, 400, 3000]) for _ in range(rng.randint(2, 40))] for _ in range(300)]
    lists += [[5] * 9, [1, 1000, 1, 1000, 1, 1000, 1, 1000, 1], [1, 5, 25, 125, 625, 3125, 15625, 78125, 390625]]
    expected = php(args, str(HERE / 'compaction_php.php'), json.dumps(lists))
    for counts, want in zip(lists, expected):
        runs = [{'count': c} for c in counts]
        got = list(writer.compaction_select(runs))
        if got != want['select']:
            raise SystemExit('select %r: python %r php %r' % (counts, got, want['select']))
        if want['adaptive'] is not None and list(writer.compaction_select_adaptive(runs, 8)) != want['adaptive']:
            raise SystemExit('adaptive %r: python %r php %r' % (counts, writer.compaction_select_adaptive(runs, 8),
                                                                want['adaptive']))
    print('PASS policy: %d run lists' % len(lists))

    work = tempfile.mkdtemp(prefix='gdb-compaction-')
    try:
        path = work + '/db'
        db = writer.open_database(path, compact_threshold=8)
        c = Connection(db)
        c.execute(b'CREATE TABLE t(id INTEGER PRIMARY KEY, k TEXT, v INTEGER)')
        c.execute(b'CREATE INDEX tk ON t(k)')
        peak = 0
        for i in range(60):
            c.begin_transaction()
            for j in range(i * 5, i * 5 + 5):
                c.execute(b'INSERT INTO t VALUES(?,?,?)', [j, b'key%d' % j, j])
            if i % 7 == 0:
                c.execute(b'DELETE FROM t WHERE id=?', [i * 5])
            c.commit()
            peak = max(peak, len(db.state(db.store.head())['runs']))
        if db.maintenance_error:
            raise SystemExit('maintenance error: ' + db.maintenance_error)
        if peak > 10:
            raise SystemExit('run count not bounded: %d' % peak)
        deleted = sum(1 for i in range(60) if i % 7 == 0)
        rows = c.query(b'SELECT COUNT(*) FROM t').rows[0][0]
        if rows != 300 - deleted or c.query(b'SELECT v FROM t WHERE k=?', [b'key299']).rows != [[299]]:
            raise SystemExit('data mismatch after compaction')
        mine = integrity.check(db)
        mine.pop('seconds', None)
        theirs = php(args, str(HERE / 'integrity_php.php'), path)
        if not theirs.get('ok'):
            raise SystemExit('PHP rejected the compacted store: %r' % theirs)
        for key in ('tables', 'rows'):
            if key in mine and key in theirs and mine[key] != theirs[key]:
                raise SystemExit('integrity %s differs: %r vs %r' % (key, mine[key], theirs[key]))
        print('PASS store: peak runs %d, %d rows, PHP integrity ok' % (peak, rows))
    finally:
        shutil.rmtree(work, ignore_errors=True)


if __name__ == '__main__':
    main()
