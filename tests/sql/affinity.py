#!/usr/bin/env python3
"""Directly recovered SQLite regression SQL plus generated indexed/unindexed probes."""
import json, pathlib, re, subprocess, sys, tempfile
ROOT=pathlib.Path(__file__).resolve().parents[2]
sys.path.insert(0,str(ROOT/'tests/sql'))
from oracle import PyOracle, equal_rows
source=(ROOT/'reference/sqlite/test/affinity2.test').read_text()
parts=dict(re.findall(r'do_execsql_test affinity2-(\d+)\s*\{(.*?)\}\s*\{[^}]*\}',source,re.S))
steps=[x.strip() for x in parts['100'].split(';') if x.strip()]
steps += [parts[str(i)].strip() for i in (110,120,130,140,150,200,210,220,300)]
cases=[{'id':'sqlite-affinity2-100-300','steps':steps}]
for typ in ('TEXT','INTEGER','REAL','NUMERIC','BLOB'):
    setup=[f'CREATE TABLE t(id INTEGER PRIMARY KEY, v {typ})',"INSERT INTO t VALUES (1,'01'),(2,'1'),(3,1),(4,1.0),(5,'1.0'),(6,'x'),(7,NULL),(8,x'31'),(9,-1),(10,0)"]
    queries=[f'SELECT id FROM t WHERE {lhs}={rhs} ORDER BY id' for lhs,rhs in [('v',x) for x in ('1',"'01'",'1.0',"CAST(1 AS INTEGER)","CAST('01' AS TEXT)","CAST(1 AS REAL)","CAST(1 AS BLOB)","CAST('1' AS NUMERIC)","+1","NULL")] + [('CAST(1 AS INTEGER)','v')]]
    cases.append({'id':typ.lower(),'steps':setup+queries+['CREATE INDEX idx ON t(v)']+queries})
ref=PyOracle();out=[];total=0
for backend in ('memory','local'):
    with tempfile.TemporaryDirectory() as td:
        cmd=['php','-n',str(ROOT/'tests/sql/case_runner.php')]+([] if backend=='memory' else [td])
        data=json.loads(subprocess.check_output(cmd,input=json.dumps(cases),text=True,timeout=60))
    for case,got in zip(cases,data):
        for sql,a,b in zip(case['steps'],got['steps'],ref.execute_case(case)):
            ok=a['status']==b['status']=='ok' and a['affected']==b['affected'] and equal_rows(a['rows'],b['rows'])
            out.append({'backend':backend,'case':case['id'],'sql':sql,'ok':ok,'plan':a.get('plan'),'actual':a if not ok else None,'expected':b if not ok else None});total+=ok
print(f'SQLite {ref.version}: {total}/{len(out)} comparisons PASS; original affinity2 SQL included')
for x in out:
    if not x['ok']:print(x)
assert total==len(out)
