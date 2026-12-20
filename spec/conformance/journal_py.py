#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Runs a JSON SQL script on a local store (DeterministicClock) with an optional journal: mirror of journal_php.php.

Usage: journal_py.py STORE_DIR JOURNAL_DIR|- SCRIPT.json [sync]
script: list of SQL strings, or {"journal": false|true} to detach/re-attach the journal handle.
"""
import json
import os
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / 'python'))
from grugletdb.sql.connection import Connection  # noqa: E402
from grugletdb.storage.writer import BinaryLsm, Database, DeterministicClock, LocalStore, SystemClock  # noqa: E402


class SkewedClock(SystemClock):
    """Random transaction ids and real sleeps, but times restarting at a fixed value in every process."""

    def __init__(self):
        self.t = 1700000000000000

    def now_micros(self):
        self.t += 1000
        return self.t


def make_clock():
    # GDB_CLOCK=real | skewed; default deterministic (repeats transaction ids across processes: single-process runs only).
    mode = os.environ.get('GDB_CLOCK', '')
    return SystemClock() if mode == 'real' else SkewedClock() if mode == 'skewed' else DeterministicClock()


def main(argv):
    store_dir, jdir, script = argv[1:4]
    store = LocalStore(store_dir)
    db = Database(store, BinaryLsm(store, 16384, 262144), make_clock(), 0, 64, group_commit=True,
                  compact_threshold=32)
    journal = None if jdir == '-' else db.attach_journal(jdir, len(argv) > 4 and argv[4] == 'sync')
    conn = Connection(db)
    for step in json.loads(Path(script).read_text(encoding='utf-8')):
        if isinstance(step, dict):
            db.journal = journal if step['journal'] else None
            continue
        try:
            conn.execute(step)
        except Exception as e:
            sys.stderr.write('ERR %s: %s\n' % (step, e))
    if journal is not None:
        sys.stdout.write(json.dumps(journal.stats(), separators=(',', ':')) + '\n')
    elif 'grugletdb.journal' in sys.modules:
        sys.stdout.write('journal module loaded\n')


if __name__ == '__main__':
    main(sys.argv)
