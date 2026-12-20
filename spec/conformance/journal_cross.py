#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Incremental CSV journal (docs/JOURNAL.md): PHP and Python write the same journal and read each other's.

Checks: a scripted workload (INSERT/UPDATE/DELETE, DDL, ALTER, rolled-back and multi-statement transactions, BLOB/NULL/''
values, unicode, foreign keys) gives byte-identical journals in both runtimes (snapshot ids are replaced by their line
number: SQL table ids are random, so manifests differ); journal-verify output is identical; journal-replay rebuilds a
database equal to the source in both runtimes (also to an earlier --to-seq); torn tails are ignored and repaired by the
next writer; a commit made with the journal off is a gap with a baseline; PHP and Python writers share one journal
(alternating and concurrent); a disabled journal loads no journal code; a journal inside the store is refused.

Usage: journal_cross.py [--php PATH] [--php-arg ARG]...
"""
import argparse
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
HERE = Path(__file__).resolve().parent

BIG = 'INSERT INTO big VALUES ' + ', '.join("(%d, 'row %d', X'%02x')" % (i, i, i % 256) for i in range(1, 1101))

SETUP = [
    "CREATE TABLE t(id INTEGER PRIMARY KEY, name TEXT, b BLOB, n REAL)",
    "INSERT INTO t VALUES(1,'a',X'00ff',1.5)",
    "INSERT INTO t VALUES(2,'',NULL,2)",
    "UPDATE t SET name='h\u00e9llo, \"q\" \u20ac \U0001f600' WHERE id=1",
    "DELETE FROM t WHERE id=2",
    "BEGIN",
    "INSERT INTO t VALUES(3,'x',X'',3)",
    "INSERT INTO t VALUES(4,'y',X'41',4)",
    "UPDATE t SET n=n+1 WHERE id=3",
    "COMMIT",
    "BEGIN",
    "INSERT INTO t VALUES(9,'rolled back',NULL,0)",
    "ROLLBACK",
    "INSERT INTO t VALUES(1,'duplicate key',NULL,0)",
    "INSERT INTO t VALUES(5,'1',X'78',0.1)",
    "INSERT INTO t VALUES(6,' lead',NULL,NULL)",
    "INSERT OR REPLACE INTO t VALUES(5,'replaced',X'0001',9.25)",
    "CREATE TABLE u(a TEXT, b INTEGER)",
    "CREATE INDEX ub ON u(b)",
    "INSERT INTO u VALUES('p',1)",
    "INSERT INTO u VALUES('p',1)",
    "ALTER TABLE u ADD COLUMN c TEXT DEFAULT 'z'",
    "INSERT INTO u VALUES('q',2,'w')",
    "CREATE VIEW vv AS SELECT a, c FROM u",
    "CREATE TABLE s(id INTEGER PRIMARY KEY AUTOINCREMENT, v TEXT)",
    "INSERT INTO s(v) VALUES('one')",
    "INSERT INTO s(v) VALUES('two')",
    "DELETE FROM s WHERE id=2",
    "CREATE TABLE zparent(id INTEGER PRIMARY KEY, label TEXT)",
    "CREATE TABLE achild(id INTEGER PRIMARY KEY, parent INTEGER REFERENCES zparent(id), note TEXT)",
    "BEGIN",
    "INSERT INTO zparent VALUES(1,'p1')",
    "INSERT INTO achild VALUES(1,1,'c1')",
    "INSERT INTO achild VALUES(2,1,'c2')",
    "COMMIT",
    "BEGIN",
    "CREATE TABLE mixed(k TEXT, v INTEGER)",
    "INSERT INTO mixed VALUES('same commit',1)",
    "COMMIT",
    "CREATE TABLE big(id INTEGER PRIMARY KEY, s TEXT, b BLOB)",
    BIG,
    "UPDATE big SET s = 'bulk' WHERE id <= 3",
    "PRAGMA user_version = 7",
]
LATE = [
    "DROP VIEW vv",
    "DROP INDEX ub",
    "ALTER TABLE u RENAME COLUMN a TO alpha",
    "ALTER TABLE u DROP COLUMN b",
    "ALTER TABLE mixed RENAME TO mixed2",
    "CREATE UNIQUE INDEX tn ON t(name)",
    "INSERT INTO mixed2 VALUES('after rename',2)",
    "DELETE FROM achild",
    "DROP TABLE achild",
    "CREATE VIEW v2 AS SELECT id FROM s",
    "DROP TABLE t",
    "INSERT INTO s(v) VALUES('three')",
]


def sh(cmd, **kw):
    return subprocess.run(cmd, capture_output=True, **kw)


class Ctx:
    def __init__(self, php):
        self.php = php
        self.tmp = Path(tempfile.mkdtemp(prefix='scratch-journal-', dir=os.environ.get('GDB_TMP') or ROOT))
        self.n = 0
        self.env = dict(os.environ, PYTHONUTF8='1', PYTHONPATH=str(ROOT / 'python'))
        self.clock = ''

    def path(self, name):
        self.n += 1
        return self.tmp / ('%02d-%s' % (self.n, name))

    def script(self, steps):
        p = self.path('script.json')
        p.write_text(json.dumps(steps), encoding='utf-8')
        return p

    def run(self, rt, store, journal, steps, sync=False, wait=True):
        s = self.script(steps) if isinstance(steps, list) else steps
        extra = ['sync'] if sync else []
        j = '-' if journal is None else str(journal)
        if rt == 'php':
            cmd = [*self.php, str(HERE / 'journal_php.php'), str(store), j, str(s), *extra]
        else:
            cmd = [sys.executable, str(HERE / 'journal_py.py'), str(store), j, str(s), *extra]
        env = dict(self.env, GDB_CLOCK=self.clock) if self.clock else self.env
        if not wait:
            return subprocess.Popen(cmd, stdout=subprocess.PIPE, stderr=subprocess.PIPE, env=env)
        r = sh(cmd, env=env)
        expected_errors = r.stderr.decode(errors='replace')
        return r.returncode, r.stdout.decode().strip(), expected_errors

    def cli(self, rt, *args):
        if rt == 'php':
            cmd = [*self.php, str(ROOT / 'bin' / 'grugletdb.php'), *map(str, args)]
        else:
            cmd = [sys.executable, '-m', 'grugletdb', *map(str, args)]
        r = sh(cmd, env=self.env)
        out = r.stdout.decode().strip()
        return r.returncode, (json.loads(out.splitlines()[-1]) if out else None), r.stderr.decode(errors='replace')


def normalized(journal):
    """Every journal file with snapshot ids replaced by their commits.csv line number."""
    journal = Path(journal)
    text = (journal / 'commits.csv').read_text(encoding='utf-8')
    ids = {}
    for line in text.splitlines()[1:]:
        f = line.replace('"', '').split(',')
        ids.setdefault(f[1], 'S' + f[0])
    files = {}
    for p in sorted(journal.rglob('*')):
        if not p.is_file() or p.name == 'journal.lock':
            continue
        data = p.read_bytes()
        data = re.sub(rb'"?[0-9a-f]{64}"?', lambda m: ids.get(m.group().decode().strip('"'), 'M').encode(), data)
        files[p.relative_to(journal).as_posix()] = data
    return files


def check(cond, msg):
    if not cond:
        raise AssertionError(msg)


def count_lines(journal):
    return len((Path(journal) / 'commits.csv').read_text(encoding='utf-8').splitlines()) - 1


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--php', default='php')
    ap.add_argument('--php-arg', action='append', default=['-n'])
    a = ap.parse_args()
    c = Ctx([a.php, *a.php_arg, '-d', 'memory_limit=2G'])
    try:
        run(c)
    finally:
        shutil.rmtree(c.tmp, ignore_errors=True)
    print('journal_cross: ok')


def run(c):
    # 1. the same workload, both runtimes
    stores, journals = {}, {}
    for rt in ('php', 'py'):
        stores[rt], journals[rt] = c.path(rt + '-store'), c.path(rt + '-journal')
        code, out, err = c.run(rt, stores[rt], journals[rt], SETUP + LATE)
        check(code == 0, rt + ' run failed: ' + err)
        st = json.loads(out)
        check(st['errors'] == 0 and st['baselines'] == 0 and st['commits'] > 30, rt + ' stats ' + out)
        check(err.count('ERR') == 1 and 'duplicate key' in err, rt + ' expected exactly one failing statement: ' + err)
    n1, n2 = normalized(journals['php']), normalized(journals['py'])
    check(sorted(n1) == sorted(n2), 'file lists differ %s %s' % (sorted(n1), sorted(n2)))
    for name in n1:
        check(n1[name] == n2[name], 'journal file differs between runtimes: ' + name)
    check((journals['php'] / 'journal.lock').exists() and oct((journals['php'] / 'commits.csv').stat().st_mode & 0o777) != '', 'files')
    print('  byte-identical journals (%d files, %d lines)' % (len(n1), count_lines(journals['php'])))

    # 2. verify and replay, all four reader/writer pairs
    for wr in ('php', 'py'):
        reports = []
        for rd in ('php', 'py'):
            code, rep, err = c.cli(rd, 'journal-verify', journals[wr], stores[wr])
            check(code == 0 and rep['status'] == 'ok' and rep['db_status'] == 'equal' and rep['problems'] == [], 'verify %s/%s %s %s' % (wr, rd, rep, err))
            check(rep['unjournaled_commits'] == 0 and rep['gaps'] == 0 and not rep['torn_tail'], 'verify fields %s' % rep)
            reports.append(rep)
            out = c.path('replay')
            code, r, err = c.cli(rd, 'journal-replay', journals[wr], out, '--source=' + str(stores[wr]))
            check(code == 0 and r['status'] == 'ok' and r['equal'] is True and r['integrity'] == 'ok', 'replay %s/%s %s %s' % (wr, rd, r, err))
            check(r['seq'] == rep['head_seq'] and r['rows'] >= 1100, 'replay report %s' % r)
            reports.append(r)
        check(reports[0] == reports[2] and reports[1] == reports[3], 'php and python reports differ for ' + wr)
    print('  verify and replay agree in both runtimes')

    # 3. replay to an earlier point and by time
    out = c.path('replay-early')
    code, r, err = c.cli('py', 'journal-replay', journals['php'], out, '--to-seq=9', '--source=' + str(stores['php']))
    check(code == 0 and r['seq'] == 9 and r['equal'] is True, 'to-seq %s %s' % (r, err))
    out2 = c.path('replay-early')
    code, r2, err = c.cli('php', 'journal-replay', journals['py'], out2, '--to-seq=9', '--source=' + str(stores['py']))
    check(code == 0 and {k: v for k, v in r2.items() if k != 'snapshot'} == {k: v for k, v in r.items() if k != 'snapshot'}, 'to-seq differs %s %s' % (r, r2))
    out3 = c.path('replay-at')
    code, r3, err = c.cli('php', 'journal-replay', journals['php'], out3, '--at=2023-11-14T22:13:20.003Z')
    check(code == 0 and r3['seq'] == 4 and r3['equal'] is None, 'at %s %s' % (r3, err))
    code, bad, err = c.cli('php', 'journal-replay', journals['php'], c.path('replay-none'), '--at=2000-01-01T00:00:00Z')
    code2, bad2, _ = c.cli('py', 'journal-replay', journals['php'], c.path('replay-none'), '--at=2000-01-01T00:00:00Z')
    check(code == 1 and code2 == 1 and bad == bad2 and bad['status'] == 'error', 'at before the journal %s %s' % (bad, bad2))
    print('  --to-seq and --at replay')

    # 4. torn tails: a partial marker and stray table bytes are ignored; the next writer repairs them
    for rd in ('php', 'py'):
        for wr in ('php', 'py'):
            store, journal = c.path('torn-store'), c.path('torn-journal')
            check(c.run(wr, store, journal, SETUP[:12])[0] == 0, 'torn setup')
            with open(journal / 'commits.csv', 'ab') as f:
                f.write(b'99,"abc')
            with open(journal / 'tables' / 't.csv', 'ab') as f:
                f.write(b'99,I,7,7,stray,,\n')
            code, rep, err = c.cli(rd, 'journal-verify', journal, store)
            check(code == 0 and rep['torn_tail'] is True and rep['status'] == 'ok' and rep['db_status'] == 'equal', 'torn verify %s' % rep)
            out = c.path('torn-replay')
            code, r, err = c.cli(rd, 'journal-replay', journal, out, '--source=' + str(store))
            check(code == 0 and r['equal'] is True, 'torn replay %s %s' % (r, err))
            check(c.run(wr, store, journal, ["INSERT INTO t VALUES(20,'after torn',NULL,1)"])[0] == 0, 'torn writer')
            code, rep, err = c.cli(rd, 'journal-verify', journal, store)
            check(code == 0 and rep['torn_tail'] is False and rep['gaps'] == 0 and rep['db_status'] == 'equal', 'torn repaired %s %s' % (rep, err))
            out = c.path('torn-replay')
            code, r, err = c.cli(rd, 'journal-replay', journal, out, '--source=' + str(store))
            check(code == 0 and r['equal'] is True, 'repaired replay %s' % r)
    # a marker cut in half: the store is ahead of the journal, the next commit starts a baseline
    store, journal = c.path('cut-store'), c.path('cut-journal')
    check(c.run('php', store, journal, SETUP[:12])[0] == 0, 'cut setup')
    raw = (journal / 'commits.csv').read_bytes()
    (journal / 'commits.csv').write_bytes(raw[:raw.rstrip(b'\n').rfind(b'\n') + 20])
    for rd in ('php', 'py'):
        code, rep, err = c.cli(rd, 'journal-verify', journal, store)
        check(code == 0 and rep['db_status'] == 'behind' and rep['behind'] == 1 and rep['torn_tail'], 'cut verify %s' % rep)
    check(c.run('py', store, journal, ["INSERT INTO t VALUES(21,'after cut',NULL,1)"])[0] == 0, 'cut writer')
    for rd in ('php', 'py'):
        code, rep, err = c.cli(rd, 'journal-verify', journal, store)
        check(code == 4 and rep['status'] == 'gaps' and rep['gaps'] == 1 and rep['unjournaled_commits'] == 1 and rep['db_status'] == 'equal', 'cut gap %s' % rep)
        out = c.path('cut-replay')
        code, r, err = c.cli(rd, 'journal-replay', journal, out, '--source=' + str(store))
        check(code == 0 and r['equal'] is True and r['baseline_seq'] > 0, 'cut replay %s %s' % (r, err))
    print('  torn tails')

    # 5. a commit made with the journal off is a gap with a baseline, in both runtimes, identically
    gap = SETUP[:5] + [{'journal': False}, "INSERT INTO t VALUES(30,'unjournaled',NULL,1)", {'journal': True},
                       "INSERT INTO t VALUES(31,'journaled',NULL,1)", "UPDATE t SET name='x' WHERE id=30"]
    g = {}
    for rt in ('php', 'py'):
        store, g[rt] = c.path('gap-store'), c.path('gap-journal')
        code, out, err = c.run(rt, store, g[rt], gap)
        check(code == 0 and json.loads(out)['baselines'] == 1, 'gap stats %s %s' % (out, err))
        for rd in ('php', 'py'):
            code, rep, err = c.cli(rd, 'journal-verify', g[rt], store)
            check(code == 4 and rep['gaps'] == 1 and rep['unjournaled_commits'] == 1 and rep['problems'] == [], 'gap verify %s' % rep)
            out = c.path('gap-replay')
            code, r, err = c.cli(rd, 'journal-replay', g[rt], out, '--source=' + str(store))
            check(code == 0 and r['equal'] is True, 'gap replay %s %s' % (r, err))
    n1, n2 = normalized(g['php']), normalized(g['py'])
    check(n1 == n2, 'gap journals differ between runtimes')
    check(any(k.startswith('baseline-') for k in n1), 'baseline directory missing')
    print('  gap detection and baseline')

    # 6. one journal, alternating writers and concurrent writers
    store, journal = c.path('mix-store'), c.path('mix-journal')
    parts = [SETUP[:6], SETUP[6:17], SETUP[17:30], SETUP[30:38]]
    for i, p in enumerate(parts):
        check(c.run('php' if i % 2 == 0 else 'py', store, journal, p)[0] == 0, 'mixed writer')
    for rd in ('php', 'py'):
        code, rep, err = c.cli(rd, 'journal-verify', journal, store)
        check(code == 0 and rep['gaps'] == 0 and rep['db_status'] == 'equal', 'mixed verify %s' % rep)
        out = c.path('mix-replay')
        code, r, err = c.cli(rd, 'journal-replay', journal, out, '--source=' + str(store))
        check(code == 0 and r['equal'] is True, 'mixed replay %s' % r)
    # Concurrent writers, repeated with other worker mixes and with real and skewed clocks. Guarantee: the journal replays
    # equal to the database, and a missed commit shows as a gap (verify exit 4) healed by a baseline, never silently.
    gaps = lines = 0
    mixes = [('php', 'py'), ('php', 'py', 'php', 'py'), ('py', 'py', 'php'), ('php', 'php', 'py', 'py', 'php', 'py')]
    for n, (clock, mix) in enumerate((k, m) for k in ('real', 'skewed') for m in mixes):
        c.clock = clock
        store, journal = c.path('conc-store'), c.path('conc-journal')
        check(c.run('php', store, journal, ["CREATE TABLE k(id INTEGER PRIMARY KEY, who TEXT, v TEXT)"])[0] == 0, 'conc setup')
        procs = []
        for rt in mix:
            steps = ["INSERT INTO k(who, v) VALUES('%s%d', 'v%d')" % (rt, len(procs), i) for i in range(25)]
            procs.append(c.run(rt, store, journal, steps, wait=False))
        for p in procs:
            out, err = p.communicate()
            check(p.returncode == 0 and json.loads(out.decode())['errors'] == 0, 'concurrent writer ' + err.decode(errors='replace')[:300])
        c.clock = ''
        for rd in ('php', 'py'):
            code, rep, err = c.cli(rd, 'journal-verify', journal, store)
            what = '%s %s %s' % (clock, mix, rep)
            check(rep['problems'] == [] and rep['db_status'] in ('equal', 'behind') and rep['behind'] == 0 and code == (4 if rep['gaps'] else 0), 'concurrent verify ' + what)
            check(rep['gaps'] == 0 or any(p.name.startswith('baseline-') for p in journal.iterdir()), 'gap without baseline ' + what)
            out = c.path('conc-replay')
            code, r, err = c.cli(rd, 'journal-replay', journal, out, '--source=' + str(store))
            check(code == 0 and r['equal'] is True and r['rows'] >= 25, 'concurrent replay %s %s' % (what, r))
        gaps += rep['gaps']
        lines += rep['lines']
    print('  mixed and concurrent writers (%d runs, %d lines, %d gaps healed)' % (n + 1, lines, gaps))
    # 7. disabled: no journal code is loaded; sync mode writes the same bytes
    for rt in ('php', 'py'):
        code, out, err = c.run(rt, c.path('off-store'), None, SETUP[:6])
        check(code == 0 and out == '', 'journal code loaded while disabled: %r' % out)
    sj = {}
    for rt in ('php', 'py'):
        store, sj[rt] = c.path('sync-store'), c.path('sync-journal')
        check(c.run(rt, store, sj[rt], SETUP[:12], sync=True)[0] == 0, 'sync run')
    check(normalized(sj['php']) == normalized(sj['py']), 'sync journals differ')
    # a journal inside the store is refused (the script then fails to start)
    for rt in ('php', 'py'):
        inner = c.path('inner-store')
        code, out, err = c.run(rt, inner, inner / 'journal', SETUP[:1])
        check(code != 0 and not (inner / 'journal').exists(), 'journal inside the store accepted by ' + rt)
    print('  disabled, sync, location checks')


if __name__ == '__main__':
    try:
        main()
    except AssertionError as e:
        print('FAIL:', e)
        sys.exit(1)
