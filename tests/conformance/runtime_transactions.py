#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Portable seeded transaction differential over the shared adapter protocol."""
import argparse,json,pathlib,random,shlex,sqlite3,sys
from sql_corpus import compare,SQL
from adapter_contract import typed,require
from stream_adapter import Stream

def scenario(seed):
    rng=random.Random(seed)
    q=['CREATE TABLE t(id INTEGER PRIMARY KEY,v INTEGER NOT NULL CHECK(v>=0))',
       'CREATE INDEX ix ON t(v)']
    for i in range(8):q.append(['INSERT INTO t VALUES(?,?)',[i,i]])
    for _ in range(12):
        q+=['BEGIN','SAVEPOINT s']
        for _ in range(4):
            q.append(['UPDATE t SET v=v+? WHERE id=?',[rng.randrange(-3,5),rng.randrange(8)]])
        q+=['ROLLBACK TO s' if rng.randrange(2) else 'SELECT id,v FROM t ORDER BY id',
            'RELEASE s',rng.choice(['COMMIT','ROLLBACK']),'SELECT id,v FROM t ORDER BY id']
    return q

def oracle(q):
    with sqlite3.connect(':memory:',isolation_level=None) as db:
        out=[]
        for s in q:
            sql,args=s if isinstance(s,list) else (s,[])
            try:
                cur=db.execute(sql,args)
                out.append({'columns':[c[0] for c in cur.description] if cur.description else [],
                            'rows':[list(r) for r in cur.fetchall()]})
            except sqlite3.Error:out.append({'error':True})
        return out

def verify(want,got):
    require(isinstance(got,dict) and not got.get('internal'),'internal outcome')
    if 'error' in want:
        require(isinstance(got.get('error'),str) and bool(got['error']),'missing SQL error')
    else:
        require('error' not in got and got['columns']==want['columns'],'columns/error mismatch')
        require([[typed(v) for v in r] for r in got['rows']]==
                [[typed(v) for v in r] for r in want['rows']],'row mismatch')

def main():
    p=argparse.ArgumentParser(description=__doc__)
    p.add_argument('--adapter',default='php-original')
    p.add_argument('--batch',default='php -n '+shlex.quote(str(SQL/'runner.php')))
    p.add_argument('--stream',default='php -n '+shlex.quote(str(SQL/'runner.php'))+' --stream')
    p.add_argument('--commit',required=True)
    p.add_argument('--report',type=pathlib.Path,required=True)
    a=p.parse_args()
    report={'schema':1,'adapter':a.adapter,'commit':a.commit,'sqlite':sqlite3.sqlite_version,'status':'FAIL','cases':[]}
    try:
        require(sqlite3.sqlite_version=='3.40.1','wrong oracle version')
        for seed in (1,17,2026):
            q=scenario(seed);want=oracle(q)
            for w,g in zip(want,compare(shlex.split(a.batch),q),strict=True):verify(w,g)
            with Stream(shlex.split(a.stream),15,120) as adapter:
                for s,w in zip(q,want,strict=True):verify(w,adapter.execute(s)[0])
            report['cases'].append({'seed':seed,'batch':len(q),'stream':len(q)})
        report['status']='PASS'
    except Exception as e:report['error']=str(e)
    a.report.parent.mkdir(parents=True,exist_ok=True)
    a.report.write_text(json.dumps(report,indent=2)+'\n')
    print(json.dumps(report))
    return int(report['status']!='PASS')
if __name__=='__main__':sys.exit(main())
