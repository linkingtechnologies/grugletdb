#!/usr/bin/env python3
import hashlib, json, os, sqlite3, sys, time
act, path, *args = sys.argv[1:]
c=sqlite3.connect(path, timeout=0.1, isolation_level=None)
c.execute('PRAGMA synchronous=FULL')
c.execute('PRAGMA busy_timeout=100')
def key(i): return f'r{i:08d}'
if act=='init':
 n=int(args[0]); c.execute('PRAGMA journal_mode=WAL'); c.execute('CREATE TABLE kv(k TEXT PRIMARY KEY, v TEXT NOT NULL) WITHOUT ROWID');start=time.perf_counter()
 for i in range(0,n,100):
  c.execute('BEGIN IMMEDIATE');c.executemany('INSERT INTO kv VALUES (?,?)',[(key(j),'0') for j in range(i,min(i+100,n))]);c.execute('COMMIT')
 print(json.dumps({'seconds':time.perf_counter()-start,'rows':n}))
elif act=='worker':
 n,w,workers,ops=map(int,args[:4]); mode,barrier=args[4:]; print('READY',flush=True)
 while not os.path.exists(barrier):time.sleep(.001)
 lat=[];conflicts=0;reads=writes=0;start=time.perf_counter()
 for i in range(ops):
  k=key(0 if mode=='hot' else (w+i*workers)%n);write=mode!='mixed' or i%5==0;t0=time.perf_counter()
  for retry in range(501):
   try:
    if write:c.execute('BEGIN IMMEDIATE')
    v=c.execute('SELECT v FROM kv WHERE k=?',(k,)).fetchone()[0]
    if write:c.execute('UPDATE kv SET v=? WHERE k=?',(str(int(v)+1),k));c.execute('COMMIT');writes+=1
    else:reads+=1
    break
   except sqlite3.OperationalError as e:
    if c.in_transaction:c.execute('ROLLBACK')
    if 'locked' not in str(e) and 'busy' not in str(e):raise
    conflicts+=1
    if retry==500:raise
    time.sleep(min(.002,.00005*(retry+1)))
  lat.append((time.perf_counter()-t0)*1000)
 import resource
 print(json.dumps({'lat_ms':lat,'writes':writes,'reads':reads,'conflicts':conflicts,'cas_retries':0,'seconds':time.perf_counter()-start,'peak_bytes':None,'rss_kib':resource.getrusage(resource.RUSAGE_SELF).ru_maxrss}),flush=True)
elif act=='verify':
 n=int(args[0]);rows,total=c.execute('SELECT count(*),sum(CAST(v AS INTEGER)) FROM kv').fetchone();assert rows==n
 digest=hashlib.sha256()
 for k,v in c.execute('SELECT k,v FROM kv ORDER BY k'):digest.update(f'{k}={v}\n'.encode())
 print(json.dumps({'rows':rows,'sum':total,'hot':int(c.execute('SELECT v FROM kv WHERE k=?',(key(0),)).fetchone()[0]),'digest':digest.hexdigest()}))
c.close()
