import json,pathlib,sys,sqlite3,os
ROOT=pathlib.Path(__file__).resolve().parents[2];sys.path.insert(0,str(ROOT/'tests/sql'))
import oracle as m
class ForeignOracle(m.PyOracle):
    def execute_case(self,case):
        db=sqlite3.connect(':memory:',isolation_level=None);db.execute('PRAGMA foreign_keys=ON');out=[]
        try:
            for step in case['steps']:
                if isinstance(step,str):step={'sql':step}
                p=step.get('params',[])
                p={k.lstrip(':@$'):m.decode(v) for k,v in p.items()} if isinstance(p,dict) else [m.decode(v) for v in p]
                try:
                    cur=db.execute(step['sql'],p);out.append({'status':'ok','rows':[[m.tag(v) for v in r] for r in cur.fetchall()],'affected':cur.rowcount if m.dml(step['sql']) else 0})
                except sqlite3.Error as e:out.append({'status':'error','message':str(e)})
        finally:db.close()
        return out
class PinnedOracle(m.Oracle):
    def execute_case(self,case):
        return super().execute_case(dict(case,steps=['PRAGMA foreign_keys=ON']+case['steps']))[1:]
cases=json.loads((ROOT/'tests/sql/frozen/constraints.cases.json').read_text());o=PinnedOracle(os.environ['GRUGLETDB_SQLITE_ORACLE']) if os.environ.get('GRUGLETDB_SQLITE_ORACLE') else ForeignOracle();backend=sys.argv[1] if len(sys.argv)>1 else 'memory';results=m.run(cases,o,backend)
passed=sum(s['status']=='PASS' for c in results for s in c['steps']);total=sum(len(c['steps']) for c in results)
report={'sqlite':o.version,'backend':backend,'encrypted':bool(os.environ.get('GRUGLETDB_TEST_KEY_FILE')),'passed':passed,'total':total,'cases':results};name=backend+('-encrypted' if report['encrypted'] else '')
print(f'{name}: {passed}/{total} (SQLite {o.version})')
for c in results:
 for s in c['steps']:
  if s['status']=='FAIL':print(c['id'],s)
raise SystemExit(passed!=total)
