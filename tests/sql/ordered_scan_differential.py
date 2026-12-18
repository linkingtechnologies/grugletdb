#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Independent SQLite differential for the opt-in O1 ordered planner."""
import base64
import json
import os
from pathlib import Path
import random
import sqlite3
import struct
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[2]

def tag(v):
    if v is None:
        return ['n']
    if isinstance(v, int):
        return ['i', str(v)]
    if isinstance(v, float):
        return ['r', struct.pack('>d', v).hex()]
    if isinstance(v, str):
        return ['t', base64.b64encode(v.encode()).decode()]
    return ['b', base64.b64encode(v).decode()]

def main():
    rng = random.Random(54319)
    setup = [
        'CREATE TABLE t(id INTEGER PRIMARY KEY, v, label TEXT, active INTEGER)',
        'CREATE INDEX iv ON t(v)',
        'CREATE INDEX ic ON t(v,label)',
        'CREATE INDEX il ON t(label COLLATE NOCASE)',
    ]
    db = sqlite3.connect(':memory:')
    for sql in setup:
        db.execute(sql)
    values = [None, -2**63, 2**63-1, 2**53, 2**53+1, -2**53-1, 0, -0.5,
              0.5, 1, 2.25, '', 'a', 'A', 'a\0b', 'é', b'', b'\0', b'\xff']
    steps = list(setup)
    for i in range(-150, 151):
        v = rng.choice(values)
        row = [i,v,rng.choice(['a','A','b','a\0b','é','']),i%3]
        sql = 'INSERT INTO t VALUES(?,?,?,?)'
        db.execute(sql,row)
        steps.append({'sql':sql,'params':[{'blob':x.hex()} if isinstance(x,bytes) else x for x in row]})
    queries = []
    for direction in ('ASC','DESC'):
        for limit in ('LIMIT 1','LIMIT 19 OFFSET 4','LIMIT 400',''):
            for where in ('','WHERE active=1','WHERE v IS NOT NULL'):
                queries.extend([
                    f'SELECT id,v,label FROM t {where} ORDER BY v {direction},id {direction} {limit}',
                    f'SELECT id,v,label FROM t {where} ORDER BY v {direction},label {direction},id {direction} {limit}',
                    f'SELECT v FROM t {where} ORDER BY v {direction} {limit}',
                    f'SELECT v,label FROM t {where} ORDER BY v {direction},label {direction} {limit}',
                ])
        queries.append(f'SELECT id,v FROM t WHERE v=1 ORDER BY v {direction},id {direction} LIMIT 8')
        opposite = 'DESC' if direction == 'ASC' else 'ASC'
        for limit in ('LIMIT 1','LIMIT 19 OFFSET 4','LIMIT 400',''):
            queries.extend([
                f'SELECT id,v,label FROM t ORDER BY v {direction},id {opposite} {limit}',
                f'SELECT id,v,label FROM t WHERE active=1 ORDER BY v {direction},label {direction},id {opposite} {limit}',
                f'SELECT id,v,label FROM t WHERE v=1 ORDER BY label {direction},id {opposite} {limit}',
            ])
    # Project only ordered keys for partial orders: SQL does not specify which tied row wins.
    expected = [[list(map(tag,row)) for row in db.execute(q)] for q in queries]
    # SQLite and PHP can preserve different numeric storage classes among equal keys.
    def comparable(rows):
        return [[('number', int(x[1])) if x[0]=='i' else
                 ('number', struct.unpack('>d', bytes.fromhex(x[1]))[0]) if x[0]=='r' else tuple(x)
                 for x in row] for row in rows]
    request = json.dumps([{'id':'ordered','steps':steps+queries}])
    for profile in ('memory','local'):
        with tempfile.TemporaryDirectory() as tmp:
            args=['php','-n',str(ROOT/'tests/sql/case_runner.php')]
            if profile=='local':
                args.append(tmp)
            env=dict(os.environ,GRUGLETDB_TEST_ENGINE='lsm-o1')
            env.pop('GRUGLETDB_TEST_KEY_FILE',None)
            result=json.loads(subprocess.run(args,input=request,text=True,capture_output=True,check=True,env=env).stdout)[0]['steps']
            assert all(x['status']=='ok' for x in result[:len(steps)]), result[:len(steps)]
            for q,a,b in zip(queries,result[len(steps):],expected):
                assert a['status']=='ok', (q,a)
                assert comparable(a['rows'])==comparable(b), (q,a,b)
                assert 'ORDER O1' in a['plan'], (q,a['plan'])
            assert len(result)==len(steps)+len(queries)
            print(f'PASS O1 SQLite {sqlite3.sqlite_version}: {len(queries)} ordered queries ({profile})')

if __name__=='__main__':
    main()
