#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
import json
import os
from pathlib import Path
import sqlite3
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[2]

def main():
    db = sqlite3.connect(':memory:', isolation_level=None)
    steps, expected = [], []
    def add(sql, params=(), fast=None):
        rows = db.execute(sql,params).fetchall()
        steps.append({'sql':sql,'params':list(params)})
        expected.append((rows,fast))
    add('CREATE TABLE t(id INTEGER PRIMARY KEY, a INTEGER, b TEXT, payload TEXT)')
    add('CREATE INDEX ia ON t(a,b)')
    add('CREATE INDEX ib ON t(b)')
    add('CREATE TABLE empty(v INTEGER)')
    add('CREATE INDEX ie ON empty(v)')
    for i in range(120):
        add('INSERT INTO t VALUES(?,?,?,?)',(i,None if i%7==0 else i%5,None if i%11==0 else str(i%3),'x'*1024))
    def check():
        for sql,fast in [
            ('SELECT DISTINCT a FROM t ORDER BY a',True),
            ('SELECT DISTINCT b FROM t WHERE a=2 ORDER BY b',True),
            ('SELECT DISTINCT b FROM t WHERE a=2 ORDER BY b DESC LIMIT 2 OFFSET 1',True),
            ('SELECT DISTINCT a,b FROM t WHERE a=2 ORDER BY a,b',True),
            ('SELECT DISTINCT b FROM t WHERE a=999 ORDER BY b',True),
            ('SELECT DISTINCT b FROM t WHERE a=2 AND payload=\'missing\' ORDER BY b',False),
            ('SELECT DISTINCT b FROM t WHERE a=NULL ORDER BY b',False),
            ('SELECT a FROM t UNION SELECT a FROM t ORDER BY 1',False),
            ('SELECT DISTINCT a FROM t UNION ALL SELECT DISTINCT a FROM t ORDER BY 1',False),
            ('SELECT a FROM t INTERSECT SELECT a FROM t WHERE a=2 ORDER BY 1',False),
            ('SELECT a FROM t EXCEPT SELECT a FROM t WHERE a=2 ORDER BY 1',False),
            ('SELECT DISTINCT a,b FROM t ORDER BY a,b',True),
            ('SELECT DISTINCT a,b FROM t ORDER BY a DESC,b DESC LIMIT 8 OFFSET 2',True),
            ('SELECT DISTINCT b FROM t ORDER BY b LIMIT 2',True),
            ('SELECT DISTINCT v FROM empty ORDER BY v',True),
            ('SELECT COUNT(DISTINCT a) FROM t',True),
            ('SELECT COUNT(DISTINCT b) FROM t WHERE a=2',True),
            ('SELECT COUNT(DISTINCT a) FROM t WHERE a=2',True),
            ('SELECT COUNT(DISTINCT v) FROM empty',True),
            ('SELECT COUNT(DISTINCT a) FROM t WHERE a=999',True),
            ('SELECT DISTINCT a FROM t WHERE id>5 ORDER BY a',False),
            ('SELECT DISTINCT a,b FROM t ORDER BY a DESC,b ASC',False),
            ('SELECT DISTINCT b COLLATE NOCASE FROM t ORDER BY 1',False),
            ('SELECT COUNT(DISTINCT a) FROM t WHERE payload=\'missing\'',False),
            ('SELECT COUNT(DISTINCT payload) FROM t',False),
        ]: add(sql,fast=fast)
    check()
    add('BEGIN')
    add('DELETE FROM t WHERE a=2')
    add("INSERT INTO t VALUES(200,88,'new','p')")
    check()
    add('ROLLBACK')
    check()
    request=json.dumps([{'id':'distinct','steps':steps}])
    def tag(v):
        import base64
        if v is None: return ['n']
        if isinstance(v,int): return ['i',str(v)]
        return ['t',base64.b64encode(v.encode()).decode()]
    for profile in ('memory','local'):
        with tempfile.TemporaryDirectory() as tmp:
            args=['php','-n',str(ROOT/'tests/sql/case_runner.php')]
            if profile=='local': args.append(tmp)
            env=dict(os.environ,GRUGLETDB_TEST_ENGINE='lsm-o1')
            env.pop('GRUGLETDB_TEST_KEY_FILE',None)
            result=json.loads(subprocess.run(args,input=request,text=True,capture_output=True,check=True,env=env).stdout)[0]['steps']
            assert len(result)==len(expected)
            for step,a,(rows,fast) in zip(steps,result,expected):
                assert a['status']=='ok',(step,a)
                if fast is None: continue
                assert a['rows']==[[tag(v) for v in row] for row in rows],(step,a,rows)
                assert ('INDEX DISTINCT' in a['plan'] or 'INDEX ONLY COUNT DISTINCT' in a['plan'])==fast,(step,a)
            print(f'PASS index distinct {profile}: {sum(f is not None for _,f in expected)} queries')
if __name__=='__main__': main()
