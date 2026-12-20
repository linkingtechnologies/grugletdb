#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""export, import and salvage: the PHP and Python CLIs must give the same exit code, JSON line and files.

Stores are written by both runtimes (plain and encrypted). Checks: export is byte-identical across runtimes and
verifiable; import of an export gives a store that passes integrity_check and re-exports to the same schema and CSV
files; salvage falls back to the newest fully readable snapshot (missing block, deleted HEAD, garbage manifest),
reports a partial recovery with exit 4 when every snapshot is damaged, and distinguishes a wrong key.

Usage: exportsalvage_cross.py [--php PATH] [--php-arg ARG]...
"""
import argparse
import json
import os
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.sql.connection import Connection  # noqa: E402
from grugletdb.storage import keyenvelope, writer  # noqa: E402

SQL = [
    "CREATE TABLE parent(id INTEGER PRIMARY KEY, name TEXT UNIQUE, note)",
    "CREATE TABLE child(id INTEGER PRIMARY KEY, p INTEGER REFERENCES parent(id), data BLOB, r REAL, t TEXT)",
    "CREATE INDEX child_t ON child(t, r)",
    "CREATE TABLE logs(id INTEGER PRIMARY KEY AUTOINCREMENT, msg TEXT)",
    "CREATE TABLE plain(a, b)",
    "CREATE VIEW v AS SELECT c.id AS id, p.name AS name FROM child c JOIN parent p ON p.id = c.p",
    "INSERT INTO parent VALUES(1,'one',NULL),(2,'two','x, \"y\"'),(3,'',' pad ')",
    "INSERT INTO child VALUES(1,1,x'00ff10',1.5,'1'),(2,2,x'',1e25,'x''00'''),(3,NULL,NULL,5e-324,'line\nbreak'),(4,3,x'ab',-0.0,'')",
    "INSERT INTO logs(msg) VALUES('a'),('b'),('c')",
    "DELETE FROM logs WHERE id=3",
    "INSERT INTO plain(rowid,a,b) VALUES(-5,'é€',0.1),(77,9223372036854775807,-9223372036854775808)",
    "PRAGMA user_version=7",
    "INSERT INTO child VALUES(5,1,x'beef',2.0,'last')",
]


def tree(path):
    return {p.relative_to(path).as_posix(): p.read_bytes() for p in sorted(Path(path).rglob('*')) if p.is_file()}


class Runner:
    def __init__(self, php, env):
        self.php = php
        self.env = env

    def run(self, runtime, *args, env=None):
        e = {**os.environ, **self.env, **(env or {})}
        e = {k: v for k, v in e.items() if v is not None}
        if runtime == 'php':
            cmd = [*self.php, str(ROOT / 'bin' / 'grugletdb.php'), *args]
        else:
            cmd = [sys.executable, '-m', 'grugletdb', *args]
            e['PYTHONPATH'] = str(ROOT / 'python')
        p = subprocess.run(cmd, capture_output=True, text=True, encoding='utf-8', env=e)
        out = p.stdout.strip().splitlines()
        try:
            js = json.loads(p.stdout)
        except ValueError:
            try:
                js = json.loads(out[-1])
            except (ValueError, IndexError):
                js = None
        return p.returncode, js, p.stderr

    def dual(self, cmd, src, out, *extra, env=None):
        """Runs the command in both runtimes into OUT-php and OUT-py; they must agree on code, JSON and files."""
        res = []
        for rt in ('php', 'py'):
            o = str(out) + '-' + rt
            code, js, err = self.run(rt, cmd, str(src), o, *extra, env=env)
            res.append((code, js, tree(o) if Path(o).is_dir() else None))
        if res[0] != res[1]:
            raise AssertionError('%s %s: php %s != python %s' % (cmd, src, res[0][:2], res[1][:2]))
        return res[0]

    def both(self, *args, env=None):
        a, b = self.run('php', *args, env=env), self.run('py', *args, env=env)
        if a[:2] != b[:2]:
            raise AssertionError('%s: php %s != python %s (%s / %s)' % (args, a[:2], b[:2], a[2], b[2]))
        return a[0], a[1]


def write_py(path, env):
    old = {k: os.environ.get(k) for k in env}
    os.environ.update(env)
    try:
        db = writer.open_database(path, compact_threshold=0, encryption=keyenvelope.from_environment(path))
        c = Connection(db)
        for s in SQL:
            c.execute(s.encode())
    finally:
        for k, v in old.items():
            os.environ.pop(k, None) if v is None else os.environ.__setitem__(k, v)


def write_php(php, path, env, work):
    f = Path(work) / 'sql.json'
    f.write_text(json.dumps(SQL))
    subprocess.run([*php, str(HERE / 'exportfix_php.php'), path, str(f)], check=True, env={**os.environ, **env})


def head(path):
    return (Path(path) / 'HEAD').read_text().strip()


def manifest(path, oid):
    return json.loads((Path(path) / 'objects' / oid).read_bytes())


def main():
    p = argparse.ArgumentParser()
    p.add_argument('--php', default=os.environ.get('PHP', 'php'))
    p.add_argument('--php-arg', action='append', default=[])
    a = p.parse_args()
    php = [a.php, *(a.php_arg or ['-n', *json.loads(os.environ.get('GRUGLETDB_PHP_FLAGS', '[]'))])]
    work = tempfile.mkdtemp(prefix='gdb-expsal-')
    try:
        key = Path(work) / 'key'
        key.write_bytes(bytes(range(32)))
        os.chmod(key, 0o600)
        other = Path(work) / 'other'
        other.write_bytes(bytes(range(1, 33)))
        os.chmod(other, 0o600)
        kenv = {'GRUGLETDB_KEY_FILE': str(key)}
        r = Runner(php, {})
        n = 0

        def store(name, writer_name, env):
            path = str(Path(work) / name)
            (write_php(php, path, env, work) if writer_name == 'php' else write_py(path, env))
            return path

        encrypted = os.name != 'nt'  # key files need POSIX permissions, as in the other encryption tests
        if not encrypted:
            print('SKIP encrypted stores: key files are not supported on Windows')
        for enc, env in (('plain', {}), ('encrypted', kenv)):
            if enc == 'encrypted' and not encrypted:
                continue
            run = Runner(php, env)
            for w in ('php', 'py'):
                db = store('%s-%s' % (enc, w), w, env)
                base = '%s-%s' % (enc, w)
                code, out, data = run.dual('export', db, Path(work) / (base + '-exp'))
                assert code == 0 and out['status'] == 'ok' and out['tables'] == 4 and out['views'] == 1, out
                assert b'x\'00ff10\'' in data['data/child.csv'] and data['data/child.csv'].startswith(b'_rowid,id,p,data,r,t\n')
                print('PASS export %s store written by %s: byte-identical across runtimes (%d files)' % (enc, w, len(data)))
                n += 1
                # import with both runtimes, check integrity and re-export
                for rt in ('php', 'py'):
                    dest = str(Path(work) / ('%s-imp-%s' % (base, rt)))
                    code, out, err = run.run(rt, 'import', str(Path(work) / (base + '-exp-py')), dest)
                    assert code == 0 and out['status'] == 'ok', (out, err)
                    for chk in ('php', 'py'):
                        assert run.run(chk, 'quick_check', dest)[0] == 0 and run.run(chk, 'integrity_check', dest)[0] == 0, (rt, chk)
                    re_exp = str(Path(work) / ('%s-reexp-%s' % (base, rt)))
                    assert run.run('py', 'export', dest, re_exp)[0] == 0
                    again, orig = tree(re_exp), data
                    for k in orig:
                        if k != 'grugletdb-export.json':
                            assert again[k] == orig[k], (rt, k)
                    j1, j2 = json.loads(again['grugletdb-export.json']), json.loads(orig['grugletdb-export.json'])
                    assert j1['tables'] == j2['tables'] and j1['sequences'] == j2['sequences'], rt
                    n += 1
                print('PASS import %s store written by %s: integrity ok, re-export identical (both runtimes)' % (enc, w))
                # point in time export
                chain = []
                oid = head(db)
                while oid:
                    m = manifest(db, oid) if not enc == 'encrypted' else None
                    if m is None:
                        break
                    chain.append(m)
                    oid = m['parent']
                if enc == 'plain':
                    code, out, files = run.dual('export', db, Path(work) / (base + '-old'), '--snapshot=' + chain[0]['parent'])
                    assert code == 0 and out['snapshot'] == chain[0]['parent'], out
                    assert files['data/child.csv'].count(b'\n') < data['data/child.csv'].count(b'\n')
                    code, out, files = run.dual('export', db, Path(work) / (base + '-at'), '--at=1970-01-01T00:00:00Z')
                    assert code == 1, out

        for w in ('php', 'py'):
            for enc, env in (('plain', {}), ('encrypted', kenv)):
                if enc == 'encrypted' and not encrypted:
                    continue
                run = Runner(php, env)
                base = Path(work) / ('%s-%s' % (enc, w))
                orig = str(base)
                before = tree(orig)
                good = tree(Path(work) / ('%s-%s-exp-py' % (enc, w)))
                tag = '%s/%s' % (enc, w)

                def damaged(name):
                    d = str(Path(work) / ('sv-%s-%s-%s' % (name, enc, w)))
                    shutil.copytree(orig, d)
                    return d

                def salvage(d, name, e=None):
                    out = Path(work) / ('out-%s-%s-%s' % (name, enc, w))
                    res = []
                    for rt in ('php', 'py'):
                        o = str(out) + '-' + rt
                        code, js, err = run.run(rt, 'salvage', d, o, env=e)
                        res.append((code, js, tree(o) if Path(o).is_dir() else None))
                    assert res[0] == res[1], (name, tag, res[0][:2], res[1][:2])
                    return res[0]

                def read_report(files):
                    return json.loads(files['report.json'])

                # healthy store
                code, js, files = salvage(damaged('ok'), 'ok')
                assert code == 0 and js['status'] == 'full' and files['data/child.csv'] == good['data/child.csv'], (tag, js)

                # a block of the newest snapshot is missing: fall back to the previous snapshot
                d = damaged('block')
                m = manifest(d, head(d)) if enc == 'plain' else None
                if enc == 'plain':
                    desc = json.loads((Path(d) / 'objects' / m['state']['run_refs'][0]).read_bytes())
                    (Path(d) / 'objects' / desc['run']['blocks'][0]['id']).unlink()
                    code, js, files = salvage(d, 'block')
                    rep = read_report(files)
                    assert code == 0 and js['status'] == 'full' and js['chosen_snapshot'] == m['parent'], (tag, js)
                    assert rep['skipped_snapshots'][0]['snapshot'] == head(d) and rep['unreadable_objects'], rep
                    assert files['data/child.csv'].count(b'\n') < good['data/child.csv'].count(b'\n')
                    print('PASS salvage %s: missing block, older snapshot chosen, listed in report' % tag)

                    # HEAD deleted: manifests found by scanning
                    d = damaged('nohead')
                    (Path(d) / 'HEAD').unlink()
                    code, js, files = salvage(d, 'nohead')
                    assert code == 0 and js['status'] == 'full' and js['chosen_snapshot'] == head(orig), js
                    assert files['data/child.csv'] == good['data/child.csv']
                    print('PASS salvage %s: HEAD deleted, newest snapshot recovered by scanning' % tag)

                    # HEAD manifest replaced by garbage
                    d = damaged('garbage')
                    (Path(d) / 'objects' / head(d)).write_bytes(b'{"format":4,garbage')
                    code, js, files = salvage(d, 'garbage')
                    assert code == 0 and js['chosen_snapshot'] == m['parent'], js
                    print('PASS salvage %s: garbage manifest skipped' % tag)

                    # the oldest run is in every snapshot: all of them are damaged, partial recovery
                    d = damaged('partial')
                    desc = json.loads((Path(d) / 'objects' / m['state']['run_refs'][-1]).read_bytes())
                    (Path(d) / 'objects' / desc['run']['blocks'][0]['id']).write_bytes(b'garbage')
                    code, js, files = salvage(d, 'partial')
                    rep = read_report(files)
                    assert code == 4 and js['partial'] is True and js['status'] == 'partial', js
                    assert rep['partial'] and rep['warnings'] and json.loads(files['grugletdb-export.json'])['partial'] is True
                    print('PASS salvage %s: every snapshot damaged, partial export, exit 4' % tag)
                    assert tree(orig) == before, 'source modified'
                else:
                    code, js, files = salvage(damaged('ok2'), 'ok2')
                    assert code == 0
                    wrong = {'GRUGLETDB_KEY_FILE': str(other)}
                    code, js, files = salvage(orig, 'wrong', wrong)
                    assert code == 1 and js['status'] == 'wrong_key', js
                    code, js, files = salvage(orig, 'nokey', {'GRUGLETDB_KEY_FILE': None})
                    assert code == 1 and js['status'] == 'key_required', js
                    print('PASS salvage %s: wrong key and missing key reported as such' % tag)
                n += 1
        if encrypted:
            orig = str(Path(work) / 'plain-py')
            code, js, files = Runner(php, kenv).dual('salvage', orig, Path(work) / 'plainkey')
            assert code == 1 and js['status'] == 'wrong_key', js
            print('PASS salvage: key given for a plaintext store is a wrong key')
        print('PASS export/import/salvage cross: php and python agree (%d checks)' % n)
    except Exception as e:  # noqa: BLE001
        import traceback
        traceback.print_exc()
        print('FAIL', type(e).__name__, e)
        sys.exit(1)
    finally:
        shutil.rmtree(work, ignore_errors=True)


if __name__ == '__main__':
    main()
