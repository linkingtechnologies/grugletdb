#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""EXPERIMENTAL S3 backend: Python and PHP on one bucket prefix (storage mode v9), against a loopback endpoint.

The endpoint is experimental/tests/mock_s3.py, which verifies every SigV4 signature independently with botocore
(`pip install botocore`). Checks, plain, encrypted and encrypted with framed range packs:
  * PHP creates a prefix; Python reads it, writes to it, and PHP reads everything back; the reverse;
  * 2 PHP + 2 Python processes commit concurrently to one prefix (HEAD arbitrated by If-Match); no commit is lost;
  * SQL: a table created by PHP is extended by Python and read by PHP (and the reverse);
  * Python commits, PHP runs a full GC cycle (object generation 2), and Python keeps committing, also from a handle opened before the GC;
  * writer and reader registrations are all released afterwards; a checkpoint pinned by Python is seen by PHP;
  * a wrong encryption mode, an older (v8) prefix, a missing HEAD and a tampered object are refused;
  * the server saw no bad signature.

Usage: s3_cross.py [--php PATH] [--php-arg=ARG]... [--commits N]
"""
import argparse
import hashlib
import json
import os
import subprocess
import sys
import tempfile
import threading
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(ROOT / 'python'))
sys.path.insert(0, str(ROOT / 'experimental' / 'tests'))
from grugletdb.storage import writer  # noqa: E402
from grugletdb.storage.encryption import Aes256Gcm  # noqa: E402
from grugletdb.storage.s3 import S3HttpTransport, S3Signer, S3Store, open_s3_database  # noqa: E402

BUCKET = 'test-bucket'


def transport(endpoint):
    return S3HttpTransport(S3Signer('TESTACCESS', 'test-secret-not-a-real-key', None if os.environ.get('GRUGLETDB_S3_NO_TOKEN') else 'test-session', 'us-east-1'),
                           endpoint, BUCKET, 10, True)


def fail(msg):
    raise SystemExit('FAIL ' + msg)


def snapshot(db):
    return {k.hex(): hashlib.md5(v).hexdigest() for k, v in db.items()}


class Php:
    def __init__(self, cmd, endpoint):
        self.cmd, self.env = cmd, dict(os.environ, GRUGLETDB_M7_ENDPOINT=endpoint)

    def run(self, *args, check=True):
        r = subprocess.run([*self.cmd, str(HERE / 's3_php.php'), *map(str, args)], env=self.env, capture_output=True,
                           text=True, timeout=300)
        if check and r.returncode:
            raise RuntimeError('s3_php %s failed: %s%s' % (args[:2], r.stdout[-500:], r.stderr[-1500:]))
        return r

    def out(self, *args):
        return self.run(*args).stdout.strip().splitlines()[-1]

    def popen(self, *args):
        return subprocess.Popen([*self.cmd, str(HERE / 's3_php.php'), *map(str, args)], env=self.env,
                                stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)


def py_worker(endpoint, prefix, key, worker, n, framed):
    db = open_s3_database(transport(endpoint), prefix, Aes256Gcm.from_key_file(key) if key != '-' else None,
                          range_packs=framed == '1', group_commit=worker.endswith('1'))
    for i in range(n):
        t = db.begin()
        t.put(b'w%s:%d' % (worker.encode(), i), b'1')
        t.commit()


def main():
    if len(sys.argv) > 1 and sys.argv[1] == '--py-worker':
        return py_worker(*sys.argv[2:6], int(sys.argv[6]), sys.argv[7])
    ap = argparse.ArgumentParser()
    ap.add_argument('--php', default='php')
    ap.add_argument('--php-arg', action='append', default=[])
    ap.add_argument('--commits', type=int, default=12)
    ap.add_argument('--moto', action='store_true', help='use moto instead of the botocore-verifying mock')
    ap.add_argument('--port', type=int, help='use the S3 server already listening on this loopback port (implies --moto)')
    args = ap.parse_args()
    if args.moto or args.port:
        sys.path.insert(0, str(HERE))
        from moto_shim import make_server
        server = make_server(BUCKET, args.port)
    else:
        from mock_s3 import Server
        server = Server()
        threading.Thread(target=server.serve_forever, daemon=True).start()
    endpoint = 'http://127.0.0.1:%d' % server.server_port
    php = Php([args.php, *args.php_arg], endpoint)
    tmp = tempfile.mkdtemp(prefix='gdbs3')
    try:
        key = os.path.join(tmp, 'key')
        Path(key).write_bytes(os.urandom(32))
        os.chmod(key, 0o600)
        for mode, keyarg, framed in (('plain', '-', False), ('encrypted', key, False), ('framed', key, True)):
            enc = None if keyarg == '-' else Aes256Gcm.from_key_file(key)
            php.env['GRUGLETDB_S3_FRAMED'] = '1' if framed else ''
            opts = {'range_packs': framed}
            http = transport(endpoint)
            # PHP first
            p1 = mode + '/php-first'
            php.run('init', p1, keyarg)
            db = open_s3_database(http, p1, enc, **opts)
            if snapshot(db) != json.loads(php.out('verify', p1, keyarg)):
                fail(mode + ': Python reads other data than PHP')
            for i in range(args.commits):
                t = db.begin()
                t.put(b'py:%d' % i, b'v' * (i * 40))
                t.commit()
            db.compact()
            php.run('add', p1, keyarg, 'p', 3)
            if snapshot(open_s3_database(http, p1, enc, **opts)) != json.loads(php.out('verify', p1, keyarg)):
                fail(mode + ': PHP reads other data than Python after extension')
            # Python first
            p2 = mode + '/py-first'
            db = open_s3_database(http, p2, enc, create=True, **opts)
            for i in range(args.commits):
                t = db.begin()
                t.put(b'k%03d' % i, b'x' * 100)
                t.commit()
            if snapshot(db) != json.loads(php.out('verify', p2, keyarg)):
                fail(mode + ': PHP reads other data than Python in a Python-created prefix')
            php.run('add', p2, keyarg, 'p', 3)
            if snapshot(open_s3_database(http, p2, enc, **opts)) != json.loads(php.out('verify', p2, keyarg)):
                fail(mode + ': Python and PHP disagree after PHP extended a Python prefix')
            print('ok %s: PHP-created and Python-created prefixes read, extended and compacted by both' % mode)

            # concurrency: 2 PHP + 2 Python
            p3 = mode + '/race'
            php.run('init', p3, keyarg)
            procs = [php.popen('add', p3, keyarg, 'php%d' % i, args.commits) for i in range(2)]
            procs += [subprocess.Popen([sys.executable, __file__, '--py-worker', endpoint, p3, keyarg, 'py%d' % i,
                                        str(args.commits), '1' if framed else '0'], stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
                      for i in range(2)]
            for p in procs:
                out, err = p.communicate(timeout=300)
                if p.returncode:
                    fail('%s: worker failed: %s%s' % (mode, out[-300:], err[-1500:]))
            seen = json.loads(php.out('verify', p3, keyarg))
            want = {('w%s%d:%d' % (n, i, j)).encode().hex() for n in ('php', 'py') for i in range(2) for j in range(args.commits)}
            if not want <= set(seen) or snapshot(open_s3_database(http, p3, enc, **opts)) != seen:
                fail('%s: a concurrent commit was lost (%d of %d)' % (mode, len(want & set(seen)), len(want)))
            ctl = json.loads(php.out('control', p3, keyarg))
            if ctl['writers'] or ctl['readers'] or ctl['owner'] is not None:
                fail('%s: registrations left behind: %s' % (mode, ctl))
            print('ok %s: 2 PHP + 2 Python writers, %d commits, none lost, no registration left' % (mode, 4 * args.commits))

            # checkpoint pinned by Python is seen (and removed) by PHP
            store = S3Store(http, p3, enc, range_packs=framed)
            pinned = store.pin('cp1')
            if json.loads(php.out('control', p3, keyarg))['pins']['cp:cp1']['manifest_id'] != pinned:
                fail(mode + ': PHP does not see the Python checkpoint')
            ctl = store.control()
            store.unpin('cp1', pinned, ctl['revision'])

            # a transaction pins its snapshot while it reads; a GC barrier keeps Python out
            db3 = open_s3_database(http, p3, enc, **opts)
            t = db3.begin()
            if len(json.loads(php.out('control', p3, keyarg))['readers']) != 1:
                fail(mode + ': open transaction is not pinned')
            t.rollback()
            if json.loads(php.out('control', p3, keyarg))['readers']:
                fail(mode + ': reader pin not released')
            if mode == 'plain':
                gc_token = os.urandom(16).hex()
                gc_epoch = php.out('barrier', p3, keyarg, gc_token)
                try:
                    db3.begin()
                    fail('Python entered under a GC barrier')
                except writer.Conflict:
                    pass
                php.run('barrier-release', p3, keyarg, gc_epoch, gc_token)
                t = db3.begin()
                t.put(b'after-barrier', b'1')
                t.commit()
                if b'after-barrier'.hex() not in json.loads(php.out('verify', p3, keyarg)):
                    fail('commit after the barrier is not visible to PHP')
            print('ok %s: reader pins, checkpoint and GC barrier interplay' % mode)

            # Python commits, PHP runs a full GC cycle (new object generation), Python carries on
            p5 = mode + '/gc'
            php.run('init', p5, keyarg)
            db5 = open_s3_database(http, p5, enc, **opts)
            for i in range(4):
                t = db5.begin()
                t.put(b'pre%d' % i, b'a' * 64)
                t.commit()
            store5 = S3Store(http, p5, enc, range_packs=framed)
            pin5 = store5.pin('keep')
            gc = json.loads(php.out('gc', p5, keyarg))
            ctl = json.loads(php.out('control', p5, keyarg))
            if gc['deleted'] != 1 or ctl['object_generation'] != 2 or ctl['gc_intent'] is not None or ctl['gc_barrier'] is not None:
                fail('%s: unexpected GC outcome %s %s' % (mode, gc, ctl))
            if 'keep' not in json.dumps(ctl['pins']):
                fail(mode + ': GC dropped the Python checkpoint')
            for label, handle in (('reopened', open_s3_database(http, p5, enc, **opts)), ('open across GC', db5)):
                t = handle.begin()
                t.put(b'post-' + label.encode(), b'b' * 64)
                t.commit()
            handle.compact()
            seen = json.loads(php.out('verify', p5, keyarg))
            if snapshot(open_s3_database(http, p5, enc, **opts)) != seen or b'post-reopened'.hex() not in seen or b'post-open across GC'.hex() not in seen:
                fail(mode + ': Python commits after PHP GC are not shared')
            # Python-side GC: same plan as PHP, PHP accepts a Python plan, Python sweeps and finishes
            gcs = S3Store(http, p5, enc, range_packs=framed)
            for rnd, who in ((3, 'php-begins'), (4, 'python-all')):
                with gcs.writer():
                    orphan = gcs.put(b'py-orphan-%d-%s' % (rnd, mode.encode()))
                token = os.urandom(16).hex()
                epoch = gcs.acquire_gc_barrier(token)
                inv = [orphan, gcs.head()]
                plan = gcs.gc_plan(inv, epoch, token)
                if json.loads(php.out('gc-plan', p5, keyarg, epoch, token, json.dumps(inv))) != plan:
                    fail('%s: Python and PHP GC plans differ' % mode)
                if [c['id'] for c in plan['candidates']] != [orphan]:
                    fail(mode + ': unexpected GC candidates')
                if who == 'php-begins':
                    planfile = os.path.join(tmp, 'plan.json')
                    Path(planfile).write_text(json.dumps(plan))
                    php.run('gc-begin', p5, keyarg, epoch, token, planfile)
                else:
                    gcs.begin_gc_intent(plan, epoch, token, plan['digest'])
                try:
                    gcs.get(orphan, True)
                    fail(mode + ': read of an object scheduled for GC accepted')
                except writer.StorageError as e:
                    if 'scheduled for online GC' not in str(e):
                        fail(mode + ': scheduled-object read gave: ' + str(e))
                if gcs.control()['object_generation'] != rnd:
                    fail('%s: object generation after round %d' % (mode, rnd))
                if gcs.sweep_gc_target(epoch, token, plan['digest'], orphan) != 'deleted':
                    fail(mode + ': orphan not deleted')
                if gcs.sweep_gc_target(epoch, token, plan['digest'], orphan) != 'already_absent':
                    fail(mode + ': second sweep was not a no-op')
                gcs.finish_gc_intent(epoch, token, plan['digest'])
                ctl = gcs.control()
                if ctl['gc_intent'] is not None or ctl['gc_barrier'] is not None or ctl['owner'] is not None:
                    fail('%s: GC not closed: %s' % (mode, ctl))
                t = db5.begin()
                t.put(b'round-%d' % rnd, b'c' * 64)
                t.commit()
                if snapshot(open_s3_database(http, p5, enc, **opts)) != json.loads(php.out('verify', p5, keyarg)):
                    fail(mode + ': stores differ after Python GC')
            print('ok %s: Python GC plan equals PHP plan; PHP-begun and Python-run cycles (generation 4)' % mode)
            with gcs.writer():
                orphan = gcs.put(b'refusals-' + mode.encode())
            lease = gcs.protect()
            try:
                gcs.acquire_gc_barrier(os.urandom(16).hex())
                fail(mode + ': GC barrier granted with a reader registered')
            except writer.Conflict:
                pass
            lease.release()
            token = os.urandom(16).hex()
            epoch = gcs.acquire_gc_barrier(token)
            try:
                gcs.gc_plan([orphan], epoch, os.urandom(16).hex())
                fail(mode + ': plan accepted with a foreign token')
            except writer.Conflict:
                pass
            plan = gcs.gc_plan([orphan], epoch, token)
            bad = dict(plan, inventory=[gcs.head()])
            try:
                gcs.begin_gc_intent(bad, epoch, token, plan['digest'])
                fail(mode + ': altered plan accepted')
            except writer.Conflict:
                pass
            try:
                gcs.sweep_gc_target(epoch, token, plan['digest'], orphan)
                fail(mode + ': sweep without intent accepted')
            except writer.Conflict:
                pass
            gcs.release_gc_barrier(epoch, token)
            print('ok %s: GC refusals (reader registered, foreign token, altered plan, sweep without intent)' % mode)

            # lifecycle recovery after a client "died" holding a reader pin: reports and plan equal PHP's, either runtime applies
            from grugletdb.storage.canonical_json import encode_bytes as canon
            p6 = mode + '/lifecycle'
            php.run('init', p6, keyarg)
            lcs = S3Store(http, p6, enc, range_packs=framed)
            head = json.loads(lcs.get(lcs.head()))
            known = head.get('tx') or (head.get('txs') or [None])[0]
            for rnd, applier in (('python-applies', 'py'), ('php-applies', 'php')):
                leaked = lcs.protect()  # never released: the client is gone
                same = lambda name, mine, *a: canon(mine) == canon(json.loads(php.out(name, p6, keyarg, *a))) or fail(
                    '%s %s: %s differs between PHP and Python' % (mode, rnd, name))
                same('lifecycle-status', lcs.lifecycle_status())
                same('lifecycle-inventory', lcs.lifecycle_inventory())
                same('lifecycle-tx', lcs.lifecycle_transaction_status('0' * 32), '0' * 32)
                if known:
                    same('lifecycle-tx', lcs.lifecycle_transaction_status(known), known)
                    if lcs.lifecycle_transaction_status(known)['status'] != 'committed':
                        fail(mode + ': committed transaction not found in history')
                if php.run('lifecycle-prometheus', p6, keyarg).stdout != lcs.lifecycle_prometheus():
                    fail(mode + ': Prometheus text differs')
                plan = lcs.lifecycle_recovery_plan()
                same('lifecycle-plan', plan)
                if lcs.lifecycle_status()['barrier_ready_at_observation']:
                    fail(mode + ': leaked reader not reported as blocker')
                planfile = os.path.join(tmp, 'lplan.json')
                Path(planfile).write_text(json.dumps(plan))
                if applier == 'py':
                    try:
                        lcs.apply_lifecycle_recovery(plan, plan['digest'], False)
                        fail(mode + ': recovery applied without external quiescence')
                    except writer.StorageError:
                        pass
                    res = lcs.apply_lifecycle_recovery(plan, plan['digest'], True)
                    seen = json.loads(php.out('lifecycle-reconcile', p6, keyarg, planfile))
                else:
                    res = json.loads(php.out('lifecycle-apply', p6, keyarg, planfile))
                    seen = lcs.reconcile_lifecycle_recovery(plan, plan['digest'])
                if res['status'] != 'applied' or res['removed_readers'] != 1 or seen['status'] != 'expected_state_observed':
                    fail('%s %s: recovery outcome %s / %s' % (mode, rnd, res, seen['status']))
                if not lcs.lifecycle_status()['barrier_ready_at_observation']:
                    fail(mode + ': store not clean after recovery')
                try:
                    lcs.apply_lifecycle_recovery(plan, plan['digest'], True)
                    fail(mode + ': stale recovery plan accepted')
                except writer.Conflict:
                    pass
            print('ok %s: lifecycle reports and recovery plan equal PHP; each runtime applies the other\'s plan' % mode)

            store5 = S3Store(http, p5, enc, range_packs=framed)
            store5.unpin('keep', pin5, store5.control()['revision'])
            print('ok %s: Python commits, PHP GC (generation 2), Python commits and compacts again' % mode)

            # portable backup: captures made by PHP and Python are identical, each runtime verifies and restores the other's
            from grugletdb.storage.portable import PortableBackup, RecoveryWitness
            p7 = mode + '/backup'
            php.run('init', p7, keyarg)
            db7 = open_s3_database(http, p7, enc, **opts)
            for i in range(5):
                t = db7.begin()
                t.put(b'bk%d' % i, b'z' * (30 + i))
                t.commit()
                if i == 1:
                    S3Store(http, p7, enc, range_packs=framed).pin('mark')
            src_rows = snapshot(open_s3_database(http, p7, enc, **opts))
            bstore = S3Store(http, p7, enc, range_packs=framed)
            btoken = os.urandom(16).hex()
            bepoch = bstore.acquire_gc_barrier(btoken)
            dirs = {k: os.path.join(tmp, '%s-arc-%s' % (mode, k)) for k in ('py', 'php', 'py-short', 'php-short')}
            arc = lambda k: writer.LocalStore(dirs[k], True, enc)
            py_cap = PortableBackup(arc('py')).capture(db7, bepoch, btoken)
            php_cap = json.loads(php.out('backup-capture', p7, keyarg, dirs['php'], bepoch, btoken))
            if py_cap['catalog'] != php_cap['catalog'] or py_cap['snapshots'] != php_cap['snapshots'] or py_cap['snapshots'] != 6:
                fail('%s: Python and PHP archives differ: %s / %s' % (mode, py_cap['catalog'], php_cap['catalog']))
            short = PortableBackup(arc('py-short')).capture(db7, bepoch, btoken, 3)
            if json.loads(php.out('backup-capture', p7, keyarg, dirs['php-short'], bepoch, btoken, 3))['catalog'] != short['catalog']:
                fail(mode + ': truncated archives differ')
            try:
                PortableBackup(arc('py')).capture(db7, bepoch, btoken)
                fail(mode + ': second capture into a published archive accepted')
            except writer.Conflict:
                pass
            if enc is not None:
                try:
                    PortableBackup(writer.LocalStore(os.path.join(tmp, mode + '-arc-x'), True, None)).capture(db7, bepoch, btoken)
                    fail(mode + ': encrypted source captured into a plaintext archive')
                except writer.StorageError:
                    pass
            bstore.release_gc_barrier(bepoch, btoken)
            php_cat = json.loads(php.out('backup-verify', p7, keyarg, dirs['py']))
            if canon(php_cat) != canon(PortableBackup(arc('py')).verify()):
                fail(mode + ': PHP verifies the Python archive differently')
            if canon(json.loads(php.out('backup-verify', p7, keyarg, dirs['php']))) != canon(PortableBackup(arc('php')).verify()):
                fail(mode + ': Python verifies the PHP archive differently')
            # Python restores the PHP archive, PHP restores the Python archive
            d1, d2 = mode + '/backup-restored-py', mode + '/backup-restored-php'
            dest1 = S3Store(http, d1, enc, create=True, range_packs=framed)
            r1 = PortableBackup(arc('php')).restore(dest1, php_cap['catalog'], True)
            r2 = json.loads(php.out('backup-restore', d2, keyarg, dirs['py'], py_cap['catalog']))
            if r1['source_to_destination'] != r2['source_to_destination'] or r1['pins'] != r2['pins'] or r1['head'] != r2['head']:
                fail(mode + ': restores differ between runtimes')
            for d in (d1, d2):
                if snapshot(open_s3_database(http, d, enc, **opts)) != src_rows or json.loads(php.out('verify', d, keyarg)) != src_rows:
                    fail('%s: restored rows differ (%s)' % (mode, d))
                if 'cp:mark' not in S3Store(http, d, enc, range_packs=framed).control()['pins']:
                    fail(mode + ': restored checkpoint missing')
            # reconcile each restore with the other runtime; a used destination is refused
            seen = json.loads(php.out('backup-reconcile', d1, keyarg, dirs['php'], php_cap['catalog']))
            mine = PortableBackup(arc('py')).reconcile(S3Store(http, d2, enc, range_packs=framed), py_cap['catalog'])
            if seen['status'] != 'published_verified' or mine['status'] != 'published_verified':
                fail('%s: reconcile %s / %s' % (mode, seen, mine))
            if PortableBackup(arc('py')).reconcile(S3Store(http, mode + '/backup-unseen', enc, create=True, range_packs=framed),
                                                   py_cap['catalog'])['status'] != 'not_observed':
                fail(mode + ': empty destination not reported as not_observed')
            try:
                PortableBackup(arc('py')).restore(dest1, py_cap['catalog'], True)
                fail(mode + ': restore into a used destination accepted')
            except writer.Conflict:
                pass
            try:
                PortableBackup(arc('py')).restore(S3Store(http, mode + '/backup-unseen', enc, range_packs=framed), py_cap['catalog'], False)
                fail(mode + ': restore without external isolation accepted')
            except writer.StorageError:
                pass
            # truncated archive restores with a history boundary
            short_cat = PortableBackup(arc('py-short')).verify()
            if not short_cat['history_truncated'] or short_cat['omitted'] != 2 or len(short_cat['snapshots']) != 4:
                fail('%s: unexpected truncated catalog %s' % (mode, short_cat))
            # recovery witness: either runtime verifies the other's
            wdb = open_s3_database(http, d1, enc, **opts)
            wit = RecoveryWitness.capture(wdb, True)
            if wit != json.loads(php.out('witness-capture', d1, keyarg)):
                fail(mode + ': recovery witness differs between runtimes')
            wfile = os.path.join(tmp, 'witness.json')
            Path(wfile).write_text(json.dumps(wit))
            digest = hashlib.sha256(canon(wit)).hexdigest()
            if json.loads(php.out('witness-verify', d1, keyarg, wfile, digest))['status'] != 'exact_frozen_state_verified':
                fail(mode + ': PHP rejects the Python witness')
            if RecoveryWitness.verify(wdb, wit, digest, True)['status'] != 'exact_frozen_state_verified':
                fail(mode + ': Python rejects the witness')
            try:
                RecoveryWitness.verify(wdb, wit, digest, False)
                fail(mode + ': witness verified without external quiescence')
            except writer.StorageError:
                pass
            print('ok %s: portable archives identical in PHP and Python, cross verified, restored, reconciled; witness equal' % mode)

            # group-commit queue: byte-identical requests, either runtime leads a batch, conflicts, replay
            pq = mode + '/queue'
            php.run('init', pq, keyarg)
            qdb = open_s3_database(http, pq, enc, group_commit=True, **opts)
            qs = qdb.store
            tx = qdb.begin()
            tx.put(b'qa', b'v1')
            tx.id = os.urandom(16).hex()
            req = tx.batch_request()
            with qs.writer():
                qs.enqueue(req)
            tx.rollback()
            if php.out('q-stage', pq, keyarg, 'qa', 'v1', tx.id) != tx.id:
                fail(mode + ': PHP does not accept the Python request as identical')
            if not php.run('q-stage', pq, keyarg, 'qa', 'other', tx.id, check=False).returncode:
                fail(mode + ': a reused transaction ID with another payload was accepted')
            if qdb.committed(tx.id) is not None or qs.queue_result(tx.id) != {'status': 'pending'}:
                fail(mode + ': a pending request must read as unresolved')
            if php.out('q-drain', pq, keyarg) != '1':
                fail(mode + ': PHP did not drain the Python request')
            receipt = qs.queue_result(tx.id)
            if receipt['status'] != 'ok' or qdb.committed(tx.id) is not True or qs.head() != receipt['head']:
                fail('%s: unexpected receipt %s' % (mode, receipt))
            if json.loads(php.out('q-result', pq, keyarg, tx.id)) != receipt:
                fail(mode + ': PHP reads another receipt')
            if b'qa'.hex() not in json.loads(php.out('verify', pq, keyarg)):
                fail(mode + ': drained write not visible to PHP')
            qs.acknowledge(tx.id, receipt['object'])
            if qs.queue_result(tx.id) is not None:
                fail(mode + ': receipt not acknowledged')
            # PHP queues, Python leads: two PHP requests and one Python request; the Python one conflicts with the overlay
            stale = qdb.begin()
            stale.put(b'qc', b'py')
            stale_req = stale.batch_request()
            stale.rollback()
            ids = [php.out('q-stage', pq, keyarg, 'qb', 'php1'), php.out('q-stage', pq, keyarg, 'qc', 'php2')]
            with qs.writer():
                qs.enqueue(stale_req)
            if qs.drain_queue(qdb.plan_group) != 3:
                fail(mode + ': Python did not drain the batch')
            results = [qs.queue_result(i) for i in ids + [stale.id]]
            if [r['status'] for r in results] != ['ok', 'ok', 'conflict'] or results[0]['head'] != results[1]['head']:
                fail('%s: unexpected batch results %s' % (mode, results))
            if qdb.committed(ids[0]) is not True or qdb.committed(stale.id) is not None:
                fail(mode + ': committed() disagrees with the receipts')
            for i, r in zip(ids + [stale.id], results):
                qs.acknowledge(i, r['object'])
            seen = json.loads(php.out('verify', pq, keyarg))
            if snapshot(open_s3_database(http, pq, enc, **opts)) != seen or b'qb'.hex() not in seen or seen[b'qc'.hex()] != hashlib.md5(b'php2').hexdigest():
                fail(mode + ': rows after the Python-led batch')
            # a Python transaction through the queue conflicts with a concurrent direct commit
            loser = qdb.begin()
            loser.get(b'qd')
            loser.put(b'qd', b'late')
            winner = open_s3_database(http, pq, enc, **opts).begin()
            winner.put(b'qd', b'first')
            winner.commit()
            try:
                loser.commit()
                fail(mode + ': queued stale write accepted')
            except writer.Conflict:
                pass
            ok = qdb.begin()
            ok.put(b'qe', b'1')
            qid = ok.id
            ok.commit()
            if qdb.committed(qid) is not True:
                fail(mode + ': queued Python commit not found in history')
            ctl = json.loads(php.out('control', pq, keyarg))
            if ctl['queue'] or ctl['receipts'] or ctl['writers'] or ctl['readers'] or ctl['owner'] is not None:
                fail('%s: queue state left behind: %s' % (mode, ctl))
            print('ok %s: group-commit queue: identical requests, PHP and Python leaders, replay, conflicts, receipts' % mode)

            # SQL
            from grugletdb.sql.connection import Connection
            p4 = mode + '/sql'
            php.run('sql-init', p4, keyarg)
            cx = Connection(open_s3_database(http, p4, enc, **opts))
            cx.execute(b'INSERT INTO t VALUES(?,?)', [2, b'from-python'])
            php.run('sql-add', p4, keyarg, 3)
            rows = json.loads(php.out('sql-verify', p4, keyarg))
            if rows != [[1, 'from-php'], [2, 'from-python'], [3, 'php-3']]:
                fail('%s: SQL rows %s' % (mode, rows))
            if [list(r) for r in Connection(open_s3_database(http, p4, enc, **opts)).query(b'SELECT id FROM t ORDER BY id').rows] != [[1], [2], [3]]:
                fail(mode + ': Python SQL read differs')
            print('ok %s: SQL table shared between PHP and Python' % mode)

        # refusals
        for label, prefix, enc_arg in (('plain prefix opened encrypted', 'plain/php-first', Aes256Gcm.from_key_file(key)),
                                       ('encrypted prefix opened plain', 'encrypted/php-first', None),
                                       ('framed prefix opened classic', 'framed/php-first', Aes256Gcm.from_key_file(key))):
            try:
                S3Store(transport(endpoint), prefix, enc_arg)
                fail(label + ' accepted')
            except writer.StorageError:
                pass
        if not php.run('open', 'plain/php-first', key, check=False).returncode:
            fail('PHP accepted an encrypted open of a plain prefix')
        marker = '/%s/older/STORAGE_MODE' % BUCKET
        server.objects[marker] = (b'GrugletDB-s3-v8\nplain-sha256\nclassic\n', '"x"')
        try:
            S3Store(transport(endpoint), 'older')
            fail('v8 prefix accepted')
        except writer.StorageError:
            pass
        del server.objects['/%s/plain/py-first/HEAD' % BUCKET]
        try:
            S3Store(transport(endpoint), 'plain/py-first')
            fail('missing HEAD accepted')
        except writer.StorageError as e:
            if 'Control HEAD read failed' not in str(e):
                fail('missing HEAD gave: ' + str(e))
        for mode in ('plain', 'encrypted'):
            enc = None if mode == 'plain' else Aes256Gcm.from_key_file(key)
            head = S3Store(transport(endpoint), mode + '/php-first', enc).head()
            k = '/%s/%s/php-first/objects/%s' % (BUCKET, mode, head)
            data, tag = server.objects[k]
            server.objects[k] = (data[:-1] + bytes([data[-1] ^ 1]), tag)
            try:
                db = open_s3_database(transport(endpoint), mode + '/php-first', enc)
                db.items()
                fail(mode + ': tampered object accepted')
            except writer.StorageError:
                pass
        for k, (data, tag) in server.objects.items():
            if k.startswith('/%s/encrypted/' % BUCKET) and b'from-python' in data:
                fail('plaintext in an encrypted prefix: ' + k)
        if server.stats['bad_signatures']:
            fail('the endpoint rejected %d signatures' % server.stats['bad_signatures'])
        print('ok refusals: wrong mode, v8 prefix, missing HEAD, tampered object; no plaintext leaked')
        print('PASS s3 cross: Python and PHP share an S3 prefix (SigV4 verified by botocore); ' + json.dumps(server.stats))
    finally:
        server.shutdown()
        server.server_close()
        import shutil
        shutil.rmtree(tmp, ignore_errors=True)


if __name__ == '__main__':
    main()
