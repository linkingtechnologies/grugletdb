#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Camila HTTP benchmark: actual routes, separate PHP workers, verified read/write results."""
import argparse
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
import platform
import signal
import socket
import subprocess
import tempfile
import threading
import time
import urllib.request
import urllib.error
from camila import summary

HERE=Path(__file__).resolve().parent
TEST=HERE.parent/'tests/adodb'
BASE='/api/records/app_worktable1'
P='include=id,label,qty,category,mod_num'

def execute(args,n,clients,backend):
    with tempfile.TemporaryDirectory(prefix='gdb-http-bench-') as tmp:
        env=dict(os.environ,GDB_BENCH_ROWS=str(n),GRUGLET_HTTP_TEST='1',
                 GDB_ADODB=args.adodb,GDB_CAMILA=args.camila,GDB_AUTOLOAD=args.autoload,
                 GDB_PROFILE=backend,GDB_DIR=tmp,PHP_CLI_SERVER_WORKERS=str(max(2,clients)))
        subprocess.run(['php',str(TEST/'camila_http_bootstrap.php'),args.adodb,args.camila,args.autoload,backend,tmp],
                       env=env,check=True,timeout=900)
        with socket.socket() as s:
            s.bind(('127.0.0.1',0))
            port=s.getsockname()[1]
        url=f'http://127.0.0.1:{port}'
        log=Path(tmp)/'server.log'
        def request(method,path,body=None):
            data=None if body is None else json.dumps(body).encode()
            req=urllib.request.Request(url+path,data=data,method=method,headers={'Content-Type':'application/json','Connection':'close'})
            t=time.perf_counter_ns()
            try:
                response=urllib.request.urlopen(req,timeout=60)
            except urllib.error.HTTPError as error:
                response=error
            with response as res:
                raw=res.read()
                elapsed=(time.perf_counter_ns()-t)/1e6
                if res.status!=200 or res.headers.get_content_type()!='application/json':
                    raise RuntimeError(f'{backend} rows={n} clients={clients} {method} {path}: HTTP {res.status} {raw[:2000]!r}')
            return elapsed,json.loads(raw)
        with log.open('wb') as f:
            proc=subprocess.Popen(['php','-S',f'127.0.0.1:{port}',str(TEST/'camila_http_router.php')],
                                  env=env,cwd=tmp,stdout=f,stderr=f,start_new_session=True)
            try:
                for _ in range(100):
                    if proc.poll() is not None: raise RuntimeError('server exited')
                    try:
                        with socket.create_connection(('127.0.0.1',port),timeout=.1): break
                    except OSError: time.sleep(.05)
                else: raise RuntimeError('server startup timeout')
                cases={
                    'pk':f'{BASE}/4?{P}',
                    'count_page':f'{BASE}?{P}&filter=category,eq,A&order=id,desc&page=1,20',
                    'sort_limit':f'{BASE}?{P}&order=qty,desc&order=id&page=1,20',
                    'distinct':f'{BASE}/distinct/category?include=category',
                }
                report={}
                expected={}
                for name,path in cases.items():
                    _,want=request('GET',path)
                    expected[name]=want
                    barrier=threading.Barrier(clients)
                    def reader(client):
                        barrier.wait(timeout=20)
                        samples=[]
                        for _ in range(args.repeat):
                            ms,got=request('GET',path)
                            if got!=want: raise RuntimeError(f'{name} unstable result')
                            samples.append(ms)
                        return samples
                    t=time.perf_counter()
                    with ThreadPoolExecutor(max_workers=clients) as pool:
                        samples=[x for batch in pool.map(reader,range(clients)) for x in batch]
                    wall=time.perf_counter()-t
                    report[name]={'ms':samples,'summary':summary(samples),'wall_seconds':wall,'throughput':len(samples)/wall}
                # Each client updates a distinct existing row; no intentional lost-update race.
                # All errors fail the run rather than being silently retried.
                barrier=threading.Barrier(clients)
                def writer(client):
                    row=4+client
                    barrier.wait(timeout=20)
                    samples=[]
                    for _ in range(args.repeat):
                        ms,got=request('PATCH',f'{BASE}/{row}',{'qty':1})
                        if got!=1: raise RuntimeError(f'update affected {got!r}')
                        samples.append(ms)
                    return samples
                t=time.perf_counter()
                with ThreadPoolExecutor(max_workers=clients) as pool:
                    samples=[x for batch in pool.map(writer,range(clients)) for x in batch]
                wall=time.perf_counter()-t
                report['increment']={'ms':samples,'summary':summary(samples),'wall_seconds':wall,'throughput':len(samples)/wall}
                final=[]
                for client in range(clients):
                    row=4+client
                    _,got=request('GET',f'{BASE}/{row}?{P}')
                    if got['qty']!=row%997+args.repeat: raise RuntimeError(f'lost update: {got!r}')
                    final.append(got)
                return {'rows':n,'clients':clients,'backend':backend,'cases':report,'expected':expected,'final':final}
            except Exception:
                print(log.read_text(errors='replace')[-10000:],flush=True)
                err=Path(tmp)/'cf-api-errors.log'
                if err.exists(): print(err.read_text(errors='replace')[-10000:],flush=True)
                raise
            finally:
                try: os.killpg(proc.pid,signal.SIGTERM)
                except ProcessLookupError: pass
                try: proc.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    os.killpg(proc.pid,signal.SIGKILL)
                    proc.wait()

def main():
    p=argparse.ArgumentParser()
    for name in ('adodb','camila','autoload','commit'): p.add_argument('--'+name,required=True)
    p.add_argument('--report',type=Path,required=True)
    p.add_argument('--rows',nargs='+',type=int,default=[1000,10000])
    p.add_argument('--clients',nargs='+',type=int,default=[1,4,16])
    p.add_argument('--repeat',type=int,default=10)
    args=p.parse_args()
    for k in ('adodb','camila','autoload'): setattr(args,k,str(Path(getattr(args,k)).resolve()))
    report={'schema':1,'commit':args.commit,'platform':platform.platform(),'status':'INCOMPLETE','runs':[]}
    def save():
        args.report.parent.mkdir(parents=True,exist_ok=True)
        tmp=args.report.with_suffix('.tmp')
        tmp.write_text(json.dumps(report,indent=2)+'\n')
        tmp.replace(args.report)
    save()
    for n in args.rows:
        for clients in args.clients:
            if not 1<=clients<=32 or n<clients+4 or args.repeat<5: raise ValueError('invalid workload')
            reference=None
            for backend in ('sqlite','local','o1'):
                print(f'Start {backend}: {n} rows, {clients} clients',flush=True)
                try:
                    data=execute(args,n,clients,backend)
                except Exception as error:
                    report['failure']={'backend':backend,'rows':n,'clients':clients,'error':str(error)}
                    save()
                    raise
                values=[data.pop('expected'),data.pop('final')]
                if reference is None: reference=values
                elif json.dumps(values,sort_keys=True)!=json.dumps(reference,sort_keys=True):
                    raise RuntimeError(f'HTTP result mismatch {n}/{clients}')
                report['runs'].append(data)
                save()
                print(f'{n} rows {clients} clients {backend}: '+json.dumps({k:{'p95_ms':round(v['summary']['p95_ms'],3),'rps':round(v['throughput'],2)} for k,v in data['cases'].items()}),flush=True)
    report['status']='PASS'
    save()

if __name__=='__main__': main()
