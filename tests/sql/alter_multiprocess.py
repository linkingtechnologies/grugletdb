import pathlib,subprocess,tempfile,time,os,json
ROOT=pathlib.Path(__file__).resolve().parents[2]
# Execute setup and validation in independent PHP processes.
php=['php','-n'];code=r'''require $argv[1].'/src/Integrity.php';$s=new GrugletDB\LocalStore($argv[2],encryption:$argv[3]==='-'?null:GrugletDB\Aes256Gcm::fromKeyFile($argv[3]));$db=GrugletDB\openSql($s,'lsm-o1',0);if($argv[4]==='setup'){$db->execute('CREATE TABLE p(id INTEGER PRIMARY KEY)');$db->execute('CREATE TABLE c(id INTEGER PRIMARY KEY,pid INT REFERENCES p(id) ON DELETE CASCADE,n INT CHECK(n>=0),u TEXT UNIQUE)');$db->execute('CREATE INDEX ix ON c(pid)');$db->execute('INSERT INTO p VALUES(1)');if($argv[5]==='upsert')$db->execute("INSERT INTO c VALUES(1,1,0,'x')");}else{$r=GrugletDB\Integrity::check(GrugletDB\openDatabase('lsm-o1',$s,0));echo json_encode([$r['ok'],$db->query('SELECT * FROM p')->rows,$db->query('SELECT * FROM c')->rows]);}'''
for encrypted in (False,True):
 for mode in ('fk','upsert'):
  with tempfile.TemporaryDirectory() as td:
   p=pathlib.Path(td);key=p/'key';key.write_bytes(os.urandom(32));k=str(key) if encrypted else '-';db=str(p/'db');b=p/'barrier';b.mkdir();
   def run(op):return subprocess.check_output(php+['-r',code,str(ROOT),db,k,op,mode],text=True)
   run('setup');procs=[subprocess.Popen(php+[str(ROOT/'tests/sql/constraints_worker.php'),db,str(b),x,mode,k],stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True) for x in ('a','b')]
   deadline=time.monotonic()+10
   try:
    while not all((b/(x+'.ready')).exists() for x in ('a','b')):
     if time.monotonic()>deadline or any(x.poll() is not None for x in procs):raise RuntimeError('worker ready failed')
     time.sleep(.002)
    (b/'go').touch();out=[]
    for proc in procs:
     stdout,stderr=proc.communicate(timeout=10);assert proc.returncode==0 and not stderr,(stdout,stderr);out.append(stdout)
    assert sorted(out)==['commit','conflict'],out
    valid,parents,children=json.loads(run('check'));assert valid
    if mode=='fk':assert (parents==[[1]] and children==[[1,1,1,'x']]) or (parents==[] and children==[]),(parents,children)
    else:assert children==[[1,1,1,'x']],children
    print('PASS', 'encrypted' if encrypted else 'plain', mode, out)
   finally:
    for proc in procs:
     if proc.poll() is None:proc.kill();proc.wait()
