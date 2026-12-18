#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Compare exact index-only counts against SQLite, including transaction overlays."""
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
    add('CREATE TABLE t(id INTEGER PRIMARY KEY, a NUMERIC, b TEXT, payload TEXT)')
    add('CREATE TABLE empty(id INTEGER PRIMARY KEY, v TEXT)')
    add('CREATE INDEX ia ON t(a,b)')
    add('CREATE INDEX ib ON t(b)')
    for i in range(120):
        add('INSERT INTO t VALUES(?,?,?,?)',(i,None if i%7==0 else i%5,None if i%11==0 else str(i%3),'x'*1024))
    def check():
        for sql,params,fast in [
            ('SELECT COUNT(*) FROM t',(),True),
            ('SELECT COUNT(*) FROM empty',(),True),
            ('SELECT COUNT(id) FROM t',(),True),
            ('SELECT COUNT(a) FROM t',(),True),
            ('SELECT COUNT(b) FROM t',(),True),
            ('SELECT COUNT(*) FROM t WHERE a=?',(2,),True),
            ('SELECT COUNT(*) FROM t WHERE a=? AND b=?',(2,'1'),True),
            ('SELECT COUNT(b) FROM t WHERE a=?',(2,),True),
            ('SELECT COUNT(a) FROM t WHERE a=?',('2',),True),
            ('SELECT COUNT(*)+1 FROM t WHERE a=?',(2,),True),
            ('SELECT COUNT(*) FROM t LIMIT 0',(),True),
            ('SELECT COUNT(*) FROM t LIMIT 1 OFFSET 1',(),True),
            ('SELECT COUNT(*) FROM t WHERE a=? AND payload=?',(2,'wrong'),False),
            ('SELECT COUNT(*) FROM t WHERE a=? AND a=?',(2,3),False),
            ('SELECT COUNT(*) FROM t WHERE a=?',(None,),False),
            ('SELECT COUNT(*) FROM t WHERE a>2',(),False),
            ('SELECT COUNT(DISTINCT a) FROM t',(),True),
            ('SELECT COUNT(payload) FROM t',(),False),
            ('SELECT COUNT(*) FROM t WHERE b COLLATE NOCASE=?',('1',),False),
        ]:
            add(sql,params,fast)
    check()
    add('BEGIN')
    add('DELETE FROM t WHERE id=2')
    add("UPDATE t SET a=2,b=NULL WHERE id=3")
    add("INSERT INTO t VALUES(200,2,'1','new')")
    check()
    add('ROLLBACK')
    check()
    request=json.dumps([{'id':'counts','steps':steps}])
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
                assert a['rows']==[[['i',str(v)] for v in row] for row in rows],(step,a,rows)
                assert ('ONLY COUNT' in a['plan'])==fast,(step,a)
            print(f'PASS index-only count {profile}: {sum(f is not None for _,f in expected)} queries')
if __name__=='__main__': main()
