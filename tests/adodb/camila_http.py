#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Actual loopback HTTP, fresh PHP request and DB connection, same REST corpus."""
import argparse
import json
import os
from pathlib import Path
import socket
import subprocess
import sys
import tempfile
import time
import urllib.request
import urllib.error

HERE = Path(__file__).resolve().parent
BASE = '/records/app_worktable1'
P = 'include=id,label,qty,category,mod_num'
CASES = [
    ('GET', f'{BASE}?{P}&order=id', None, 200),
    ('GET', f'{BASE}/2?{P}', None, 200),
    ('GET', f'{BASE}?{P}&filter=category,eq,A&order=id,desc&page=1,1', None, 200),
    ('GET', f'{BASE}?{P}&filter=label,cs,alp&order=id', None, 200),
    ('GET', f'{BASE}/distinct/category?include=category', None, 200),
    ('GET', f'{BASE}/999', None, 404),
    ('GET', '/records/private_fixture', None, 404),
    ('POST', BASE, {'label':'delta','qty':10,'category':'B'}, 200),
    ('GET', f'{BASE}/100000?{P}', None, 200),
    ('PUT', f'{BASE}/100000', {'label':'changed'}, 200),
    ('PATCH', f'{BASE}/100000', {'qty':2}, 200),
    ('GET', f'{BASE}/100000?{P}', None, 200),
    ('POST', BASE, [{'label':'batch1','qty':1},{'label':'batch2','qty':2}], 200),
    ('DELETE', f'{BASE}/100002', None, 200),
    ('POST', BASE, [{'label':'rollback','qty':1},{'label':'alpha','qty':2}], 424),
    ('GET', f'{BASE}?{P}&filter=label,eq,rollback', None, 200),
    ('POST', BASE, {'label':'alpha','qty':1}, 409),
    ('GET', f'{BASE}?{P}&order=id', None, 200),
]
def canon(x):
    return json.dumps(x, sort_keys=True, ensure_ascii=False)

def execute(args, profile):
    with tempfile.TemporaryDirectory(prefix='gdb-http-') as tmp:
        params = [args.adodb,args.camila,args.autoload,profile,tmp]
        subprocess.run(['php',str(HERE/'camila_http_bootstrap.php'),*params],check=True,timeout=30)
        env = dict(os.environ,GRUGLET_HTTP_TEST='1',GDB_ADODB=args.adodb,GDB_CAMILA=args.camila,GDB_AUTOLOAD=args.autoload,GDB_PROFILE=profile,GDB_DIR=tmp)
        env.pop('PHP_CLI_SERVER_WORKERS',None)
        with socket.socket() as sock:
            sock.bind(('127.0.0.1',0))
            port = sock.getsockname()[1]
        url = f'http://127.0.0.1:{port}/api'
        log = Path(tmp)/'server.log'
        def start():
            proc = subprocess.Popen(['php','-S',f'127.0.0.1:{port}',str(HERE/'camila_http_router.php')],cwd=tmp,env=env,stdout=logfile,stderr=logfile)
            for _ in range(100):
                if proc.poll() is not None:
                    raise RuntimeError('server exited')
                try:
                    with socket.create_connection(('127.0.0.1',port),timeout=.1):
                        return proc
                except OSError:
                    time.sleep(.05)
            stop(proc)
            raise RuntimeError('server startup timeout')
        def stop(proc):
            proc.terminate()
            try:
                proc.wait(timeout=5)
            except subprocess.TimeoutExpired:
                proc.kill()
                proc.wait()
        def request(case):
            method,path,body,status = case
            req = urllib.request.Request(url+path,method=method,data=None if body is None else json.dumps(body).encode(),headers={'Content-Type':'application/json','Connection':'close'})
            try:
                response = urllib.request.urlopen(req,timeout=15)
            except urllib.error.HTTPError as error:
                response = error
            with response:
                raw = response.read()
                if response.status != status or response.headers.get_content_type() != 'application/json':
                    raise RuntimeError(f'{profile} {method} {path}: expected {status}, got {response.status}: {raw[:1000]!r}')
                return {'method':method,'path':path,'status':status,'body':json.loads(raw)}
        proc = None
        with log.open('wb') as logfile:
            try:
                proc = start()
                results = [request(case) for case in CASES]
                stop(proc)
                proc = None
                proc = start()
                final = request(('GET',f'{BASE}?{P}&order=id',None,200))
                if canon(final['body']) != canon(results[-1]['body']):
                    raise RuntimeError(f'{profile}: state changed across server restart')
                return results
            except Exception:
                print(log.read_text(errors='replace')[-12000:],file=sys.stderr)
                err = Path(tmp)/'cf-api-errors.log'
                if err.exists():
                    print(err.read_text(errors='replace')[-12000:],file=sys.stderr)
                raise
            finally:
                if proc is not None:
                    stop(proc)

def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('adodb')
    parser.add_argument('camila')
    parser.add_argument('autoload')
    parser.add_argument('reference_dir',type=Path)
    args = parser.parse_args()
    for profile in ('sqlite','local','encrypted'):
        expected = json.loads((args.reference_dir/f'camila-rest-{profile}'/'result.json').read_text())['requests']
        actual = execute(args,profile)
        if len(expected)!=len(CASES) or len(actual)!=len(CASES):
            raise RuntimeError('incomplete corpus')
        for i,(want,got) in enumerate(zip(expected,actual,strict=True)):
            if canon(want)!=canon(got):
                raise RuntimeError(f'{profile} request {i+1}: {want!r} != {got!r}')
        print(f'{profile}: {len(actual)} HTTP responses match PSR-7 baseline; restart state matches',flush=True)

if __name__ == '__main__':
    main()
