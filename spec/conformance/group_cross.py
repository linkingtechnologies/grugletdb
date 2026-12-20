#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""PHP and Python writers on one local store, through the local group queue (src/GroupCommit.php, groupcommit.py).

Queue scenarios (POSIX only; Windows has no group queue): a leader of one runtime is held before it collects, a writer of
the other runtime queues behind it, then the leader is released or killed at a stage. Both requests must be committed
by one manifest, or, if the leader dies, the survivor must take over, and every transaction id must appear in the
history exactly once if its writer acknowledged it. Stress: PHP and Python writers commit disjoint keys at the same
time, some of them killed; a transaction is in the history exactly when its key is readable, acknowledged ones always,
and PHP and Python read the same data.

Usage: group_cross.py [--php PATH] [--php-arg ARG]... [--php-workers N] [--py-workers N] [--ops N] [--rounds N] [--kill N]
"""
import argparse
import json
import os
import queue
import random
import shutil
import subprocess
import sys
import tempfile
import threading
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.storage import writer  # noqa: E402

WINDOWS = os.name == 'nt'


class Proc:
    """A worker process whose output lines are read with a timeout."""

    def __init__(self, args, env=None):
        self.p = subprocess.Popen(args, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True, bufsize=1,
                                  env=dict(os.environ, **(env or {})))
        self.lines = queue.Queue()
        self.seen = []
        threading.Thread(target=self._pump, daemon=True).start()

    def _pump(self):
        for line in self.p.stdout:
            self.lines.put(line.rstrip('\n'))
        self.lines.put(None)

    def line(self, timeout=30):
        try:
            x = self.lines.get(timeout=timeout)
        except queue.Empty:
            raise AssertionError('timeout waiting for a worker line; stderr: ' + self._err())
        if x is None:
            raise AssertionError('worker ended; stderr: ' + self._err())
        self.seen.append(x)
        return x

    def rest(self):
        out = []
        while True:
            x = self.lines.get()
            if x is None:
                return out
            out.append(x)

    def _err(self):
        if self.p.poll() is None:
            return '(still running)'
        return self.p.stderr.read()[-1500:]

    def kill(self):
        if self.p.poll() is None:
            self.p.kill()
        self.p.wait(timeout=15)


def history(path):
    """[(manifest id, [transaction ids])] from HEAD back to the first commit."""
    db = writer.open_database(path)
    out, head = [], db.store.head()
    while head is not None:
        m = json.loads(db.store.get(head))
        out.append((head, ([m['tx']] if m.get('tx') else []) + list(m.get('txs') or [])))
        head = m['parent']
    return out


def py_values(path, keys):
    db = writer.open_database(path)
    t = db.begin()
    try:
        return {k: (None if (v := t.get(k.encode())) is None else v.decode()) for k in keys}
    finally:
        t.rollback()


def php_values(php, path, keys):
    code = ("require %s; $db=\\GrugletDB\\openDatabase('lsm-o1',new \\GrugletDB\\LocalStore($argv[1]));$t=$db->begin();"
            "$o=[];foreach(array_slice($argv,2) as $k)$o[$k]=$t->get($k);echo json_encode($o);"
            % json.dumps(str(ROOT / 'src' / 'Database.php')))
    r = subprocess.run([*php, '-r', code, '--', path, *keys], capture_output=True, text=True)
    if r.returncode:
        raise RuntimeError('php read failed: %s%s' % (r.stdout[-500:], r.stderr[-1500:]))
    return json.loads(r.stdout)


def python_failpoint_worker(path, key, stage, gate):
    db = writer.open_database(path, compact_threshold=0)
    if stage != 'none':
        def hook(at):
            if at == 'before_group_collect':
                print('COLLECT', flush=True)
                while not os.path.exists(gate):
                    time.sleep(0.0005)
            if at == stage:
                print('PAUSED', flush=True)
                while True:
                    time.sleep(0.1)
        db.store.failpoint = hook
    t = db.begin()
    t.put(key.encode(), str(int(t.get(key.encode()) or 0) + 1).encode())
    print(t.id, flush=True)
    try:
        head = t.commit()
        print(json.dumps({'status': 'ok', 'head': head, 'id': t.id, 'committed': db.committed(t.id)}), flush=True)
    except writer.Conflict:
        print(json.dumps({'status': 'conflict', 'id': t.id}), flush=True)


def python_stress_worker(path, worker, ops, gate):
    db = writer.open_database(path)
    print('READY', flush=True)
    while not os.path.exists(gate):
        time.sleep(0.0005)
    for i in range(ops):
        key = 'k:py:%d:%d' % (worker, i)
        t = db.begin()
        t.put(key.encode(), ('v%d' % i).encode())
        print('TX %s %s' % (t.id, key), flush=True)
        t.commit()
        print('OK ' + t.id, flush=True)
    print('DONE', flush=True)


def start_failpoint(runtime, php, path, key, stage, gate):
    if runtime == 'php':
        return Proc([*php, str(ROOT / 'tests' / 'storage' / 'group_worker.php'), path, key, stage, gate],
                    {'GRUGLETDB_TEST_ENGINE': 'lsm-o1'})
    return Proc([sys.executable, __file__, '--failpoint-worker', path, key, stage, gate])


def scenario(php, leader, stage):
    follower = 'py' if leader == 'php' else 'php'
    with tempfile.TemporaryDirectory(prefix='gdb-group-') as td:
        path, gate = os.path.join(td, 'db'), os.path.join(td, 'go')
        db = writer.open_database(path)
        t = db.begin()
        t.put(b'r00000000', b'0')
        t.put(b'r00000001', b'0')
        t.commit()
        base = len(history(path))
        a = b = None
        p = q = None
        try:
            p = start_failpoint(leader, php, path, 'r00000000', stage, gate)
            pid = p.line()
            assert p.line() == 'COLLECT', 'leader did not reach the collection point'
            q = start_failpoint(follower, php, path, 'r00000001', 'none', gate)
            qid = q.line()
            limit = time.monotonic() + 15
            while len([n for n in os.listdir(os.path.join(path, 'group')) if n.startswith('request-')]) < 2:
                assert time.monotonic() < limit, 'both requests were not queued'
                time.sleep(0.001)
            Path(gate).touch()
            if stage == 'never':
                a = json.loads(p.line())
                b = json.loads(q.line())
            else:
                assert p.line() == 'PAUSED'
                if stage == 'after_group_notify':
                    b = json.loads(q.line())
                p.kill()
                if b is None:
                    b = json.loads(q.line())
            q.p.wait(timeout=30)
            assert q.p.returncode == 0, 'follower failed: ' + q._err()
        finally:
            for x in (p, q):
                if x is not None:
                    x.kill()
        h = history(path)[:-base]
        ids = [i for _, txs in h for i in txs]
        keys = ['r00000000', 'r00000001']
        if stage == 'before_group_collect':
            want = {'r00000000': '0', 'r00000001': '1'}
            assert pid not in ids and ids.count(qid) == 1, (ids, pid, qid)
        else:
            want = {'r00000000': '1', 'r00000001': '1'}
            assert ids.count(pid) == 1 and ids.count(qid) == 1, (ids, pid, qid)
        assert b['status'] == 'ok' and b['committed'], b
        if stage == 'never':
            assert a['status'] == 'ok' and a['head'] == b['head'], (a, b)
            assert len(h) == 1 and sorted(h[0][1]) == sorted([pid, qid]), h
        assert py_values(path, keys) == want
        assert php_values(php, path, keys) == want
        # A rerun with the same store and no queued request left behind by a living owner.
        names = os.listdir(os.path.join(path, 'group'))
        assert not [n for n in names if n.startswith('request-') and n != 'request-' + pid], names
        print('PASS queue: %s leads, %s follows, stage %s' % (leader, follower, stage), flush=True)


def stress(php, n_php, n_py, ops, kills):
    with tempfile.TemporaryDirectory(prefix='gdb-group-') as td:
        path, gate = os.path.join(td, 'db'), os.path.join(td, 'go')
        db = writer.open_database(path)
        t = db.begin()
        t.put(b'init', b'1')
        t.commit()
        procs = [('php', k + 1, Proc([*php, str(HERE / 'group_worker.php'), path, str(k + 1), str(ops), gate]))
                 for k in range(n_php)]
        procs += [('py', n_php + k + 1,
                   Proc([sys.executable, __file__, '--stress-worker', path, str(n_php + k + 1), str(ops), gate]))
                  for k in range(n_py)]
        try:
            for lang, w, p in procs:
                assert p.line(60) == 'READY', '%s worker %d did not start' % (lang, w)
            Path(gate).write_text('go')
            victims = set(random.sample(range(len(procs)), min(kills, len(procs) - 1)))
            if victims:
                time.sleep(random.uniform(0.3, 1.5))
                for k in victims:
                    procs[k][2].kill()
            done, planned, acked = {}, {}, set()
            for k, (lang, w, p) in enumerate(procs):
                if k in victims:
                    p.p.wait(timeout=15)
                else:
                    p.p.wait(timeout=600)
                lines = p.seen + p.rest()
                if k not in victims:
                    assert p.p.returncode == 0 and lines[-1] == 'DONE', '%s %d: %s' % (lang, w, lines[-3:] + [p._err()])
                for x in lines:
                    parts = x.split()
                    if parts[:1] == ['TX']:
                        planned[parts[1]] = parts[2]
                    elif parts[:1] == ['OK']:
                        acked.add(parts[1])
                done[k] = lines
        finally:
            for _, _, p in procs:
                p.kill()
        ids = [i for _, txs in history(path) for i in txs]
        assert len(ids) == len(set(ids)), 'a transaction appears twice in the history'
        keys = sorted(planned.values())
        py, ph = py_values(path, keys), php_values(php, path, keys)
        assert py == ph, 'python and php read different data'
        for tid, key in planned.items():
            assert (tid in ids) == (py[key] is not None), 'history and data disagree on %s' % key
            if tid in acked:
                assert tid in ids, 'acknowledged transaction %s lost' % key
        committed = sum(1 for tid in planned if tid in ids)
        return committed, len(procs) * ops


def main():
    if len(sys.argv) > 1 and sys.argv[1] == '--failpoint-worker':
        python_failpoint_worker(*sys.argv[2:6])
        return
    if len(sys.argv) > 1 and sys.argv[1] == '--stress-worker':
        python_stress_worker(sys.argv[2], int(sys.argv[3]), int(sys.argv[4]), sys.argv[5])
        return
    p = argparse.ArgumentParser()
    p.add_argument('--php', default=os.environ.get('PHP', 'php'))
    p.add_argument('--php-arg', action='append', default=[])
    p.add_argument('--php-workers', type=int, default=2)
    p.add_argument('--py-workers', type=int, default=2)
    p.add_argument('--ops', type=int, default=30)
    p.add_argument('--rounds', type=int, default=2)
    p.add_argument('--kill', type=int, default=1, help='workers killed mid-run per stress round')
    a = p.parse_args()
    php = [a.php, *(a.php_arg or ['-n', *([] if subprocess.Popen.__init__.__name__ == '_with_flags' else json.loads(os.environ.get('GRUGLETDB_PHP_FLAGS', '[]')))])]
    try:
        if WINDOWS:
            print('SKIP queue scenarios: Windows has no group queue (each writer publishes alone through plan_group)')
        else:
            for leader in ('php', 'py'):
                for stage in ('never', 'before_group_collect', 'after_group_publish', 'after_group_notify'):
                    scenario(php, leader, stage)
        for r in range(a.rounds):
            for kills in (0, a.kill):
                c, total = stress(php, a.php_workers, a.py_workers, a.ops, kills)
                print('stress %d ok: %d of %d transactions committed, %d workers killed' % (r, c, total, kills),
                      flush=True)
    except Exception as e:  # noqa: BLE001
        import traceback
        traceback.print_exc()
        print('FAIL', type(e).__name__, e)
        sys.exit(1)
    print('PASS group cross: %d PHP + %d Python writers, exactly-once, no lost acknowledgement' % (a.php_workers, a.py_workers))


if __name__ == '__main__':
    main()
