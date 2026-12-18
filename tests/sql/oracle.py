#!/usr/bin/env python3
"""Differential SQL tests: exact SQLite C API from pinned source, or Python fallback.
Development-only dependencies: Python, optional locally built SQLite shared library.
"""
import argparse, base64, ctypes as C, json, math, pathlib, re, sqlite3, struct, subprocess, tempfile

ROOT=pathlib.Path(__file__).resolve().parents[2]

def tag(v):
    if v is None:return ['n']
    if isinstance(v,int):return ['i',str(v)]
    if isinstance(v,float):return ['r',struct.pack('>d',v).hex()]
    if isinstance(v,bytes):return ['b',base64.b64encode(v).decode()]
    return ['t',base64.b64encode(v.encode()).decode()]

def decode(v):return bytes.fromhex(v['blob']) if isinstance(v,dict) and 'blob' in v else v

def dml(sql):return re.match(r'^\s*(INSERT|UPDATE|DELETE)\b',sql,re.I) is not None

class Oracle:
    def __init__(self,path):
        self.lib=C.CDLL(path)
        def f(n,args,ret=C.c_int):
            fn=getattr(self.lib,'sqlite3_'+n);fn.argtypes=args;fn.restype=ret;setattr(self,n,fn)
        P=C.c_void_p;I=C.c_int;S=C.c_char_p
        f('libversion',[],S);f('open',[S,C.POINTER(P)]);f('close',[P]);f('errmsg',[P],S)
        f('prepare_v2',[P,S,I,C.POINTER(P),C.POINTER(S)]);f('finalize',[P]);f('step',[P]);f('changes',[P])
        f('bind_parameter_count',[P]);f('bind_parameter_index',[P,S]);f('bind_null',[P,I]);f('bind_int64',[P,I,C.c_int64]);f('bind_double',[P,I,C.c_double]);f('bind_text',[P,I,P,I,P]);f('bind_blob',[P,I,P,I,P]);
        f('column_count',[P]);f('column_type',[P,I]);f('column_int64',[P,I],C.c_int64);f('column_double',[P,I],C.c_double);f('column_text',[P,I],P);f('column_blob',[P,I],P);f('column_bytes',[P,I]);
        self.version=self.libversion().decode()
    def execute_case(self,case):
        db=C.c_void_p();assert self.open(b':memory:',C.byref(db))==0
        results=[]
        try:
            for step in case['steps']:
                if isinstance(step,str):step={'sql':step}
                st=C.c_void_p();sql=step['sql'].encode();tail=C.c_char_p()
                try:
                    if self.prepare_v2(db,sql,len(sql),C.byref(st),C.byref(tail))!=0:raise ValueError(self.errmsg(db).decode())
                    if not st:raise ValueError('Empty SQL')
                    params=step.get('params',[])
                    pairs=enumerate(params,1) if isinstance(params,list) else params.items()
                    for k,v in pairs:
                        if not isinstance(k,int):
                            if k.isdecimal():k=int(k)
                            else:
                                slot=self.bind_parameter_index(st,k.encode())
                                if not slot:
                                    slots={self.bind_parameter_index(st,(prefix+k).encode()) for prefix in (':','@','$')}-{0}
                                    if len(slots)!=1:raise ValueError('Unknown bind')
                                    slot=next(iter(slots))
                                k=slot
                        v=decode(v)
                        if v is None:rc=self.bind_null(st,k)
                        elif isinstance(v,int):rc=self.bind_int64(st,k,v)
                        elif isinstance(v,float):rc=self.bind_double(st,k,v)
                        elif isinstance(v,bytes):rc=self.bind_blob(st,k,v,len(v),C.c_void_p(-1))
                        else:
                            b=v.encode();rc=self.bind_text(st,k,b,len(b),C.c_void_p(-1))
                        if rc:raise ValueError(self.errmsg(db).decode())
                    rows=[]
                    while True:
                        rc=self.step(st)
                        if rc==101:break
                        if rc!=100:raise ValueError(self.errmsg(db).decode())
                        row=[]
                        for i in range(self.column_count(st)):
                            t=self.column_type(st,i)
                            if t==1:row.append(tag(self.column_int64(st,i)))
                            elif t==2:row.append(tag(self.column_double(st,i)))
                            elif t==5:row.append(['n'])
                            else:
                                ptr=(self.column_text if t==3 else self.column_blob)(st,i);n=self.column_bytes(st,i)
                                row.append(['t' if t==3 else 'b',base64.b64encode(C.string_at(ptr,n)).decode()])
                        rows.append(row)
                    results.append({'status':'ok','rows':rows,'affected':self.changes(db) if dml(step['sql']) else 0})
                except ValueError as exc:results.append({'status':'error','message':str(exc)})
                finally:
                    if st:self.finalize(st)
        finally:self.close(db)
        return results

class PyOracle:
    version=sqlite3.sqlite_version
    def execute_case(self,case):
        db=sqlite3.connect(':memory:',isolation_level=None);out=[]
        try:
            for step in case['steps']:
                if isinstance(step,str):step={'sql':step}
                p=step.get('params',[])
                p={k.lstrip(':@$'):decode(v) for k,v in p.items()} if isinstance(p,dict) else [decode(v) for v in p]
                try:
                    cur=db.execute(step['sql'],p);out.append({'status':'ok','rows':[[tag(v) for v in r] for r in cur.fetchall()],'affected':cur.rowcount if dml(step['sql']) else 0})
                except sqlite3.Error as e:out.append({'status':'error','message':str(e)})
        finally:db.close()
        return out

def same(a,b):
    # Strict equality of type tags and bytes, allowing tiny rounding differences
    # (1e-14 relative) for finite REAL values only. Signed zero is not distinguished.
    if a==b:return True
    if len(a)==len(b)==2 and a[0]==b[0]=='r':
        x,y=(struct.unpack('>d',bytes.fromhex(t[1]))[0] for t in (a,b));return math.isclose(x,y,rel_tol=1e-14,abs_tol=0)
    return False

def equal_rows(a,b):
    return len(a)==len(b) and all(len(r)==len(s) and all(same(v,w) for v,w in zip(r,s)) for r,s in zip(a,b))

def run(cases,oracle,backend):
    with tempfile.TemporaryDirectory(prefix='grugletdb-m5-sql-') as tmp:
        cmd=['php','-n',str(ROOT/'tests/sql/case_runner.php')]+([tmp] if backend=='local' else [])
        res=subprocess.run(cmd,input=json.dumps(cases),text=True,capture_output=True,check=True,timeout=90)
        if res.stderr.strip():raise RuntimeError('PHP stderr: '+res.stderr)
        actual=json.loads(res.stdout)
    assert len(cases)==len(actual)
    out=[]
    for case,observed in zip(cases,actual):
        expected=oracle.execute_case(case);steps=[]
        assert case['id']==observed['id'] and len(expected)==len(observed['steps'])==len(case['steps'])
        for query,want,got in zip(case['steps'],expected,observed['steps']):
            if isinstance(query,str):query={'sql':query}
            ok=want['status']==got['status'] and ((got.get('class')=='GrugletDB\\Sql\\SqlError') if want['status']=='error' else (want['affected']==got['affected'] and equal_rows(want['rows'],got['rows'])))
            steps.append({'sql':query['sql'],'status':'PASS' if ok else 'FAIL','sqlite':want,'grugletdb':got})
        out.append({'id':case['id'],'status':'PASS' if all(x['status']=='PASS' for x in steps) else 'FAIL','steps':steps})
    return out

def main():
    p=argparse.ArgumentParser();p.add_argument('--sqlite-library');p.add_argument('--backend',choices=['memory','local'],default='memory');p.add_argument('--cases',type=pathlib.Path,default=ROOT/'tests/sql/frozen/core.cases.json');p.add_argument('--out',type=pathlib.Path);a=p.parse_args()
    oracle=Oracle(a.sqlite_library) if a.sqlite_library else PyOracle()
    cases=json.loads(a.cases.read_text());out=run(cases,oracle,a.backend)
    report={'sqlite_version':oracle.version,'php':subprocess.check_output(['php','-n','-r','echo PHP_VERSION;'],text=True),'backend':a.backend,'scenario_count':len(out),'scenario_pass':sum(x['status']=='PASS' for x in out),'step_count':sum(len(x['steps']) for x in out),'step_pass':sum(s['status']=='PASS' for x in out for s in x['steps']),'cases':out}
    if a.out:a.out.write_text(json.dumps(report,indent=2,ensure_ascii=False)+'\n')
    print({k:v for k,v in report.items() if k!='cases'})
    for case in out:
        for step in case['steps']:
            if step['status']=='FAIL':print(case['id'],step['sql'],'\n SQLite:',step['sqlite'],'\n GrugletDB:',step['grugletdb'])
    return int(report['step_count']!=report['step_pass'])
if __name__=='__main__':raise SystemExit(main())
