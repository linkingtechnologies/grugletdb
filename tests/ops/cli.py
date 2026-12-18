#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
import hashlib, json, os, pathlib, subprocess, tempfile
import sys as _sys, pathlib as _pathlib; _sys.path.insert(0, str(_pathlib.Path(__file__).resolve().parents[1]))
from portable import lock as take_lock, unlock
root=pathlib.Path(__file__).resolve().parents[2]; n=0
base={k:v for k,v in os.environ.items() if not k.startswith('GRUGLETDB_')}
def ck(v,msg):
    global n
    assert v,msg
    n+=1
def cli(args,code,env=base):
    p=subprocess.run(['php','-n',str(root/'bin/grugletdb.php'),*map(str,args)],env=env,capture_output=True,text=True,timeout=10)
    ck(p.returncode==code,(args,p.returncode,p.stdout,p.stderr));ck(not p.stderr,'stderr leaked');return json.loads(p.stdout)
def snap(p):return {str(x.relative_to(p)):(hashlib.sha256(x.read_bytes()).hexdigest(),x.stat().st_mtime_ns) for x in p.rglob('*') if x.is_file()}
with tempfile.TemporaryDirectory() as td:
    tmp=pathlib.Path(td);missing=tmp/'PRIVATE-MISSING';ck(cli(['health',missing],1)['status']=='error','missing');ck(not missing.exists(),'not created')
    ck(cli(['tx-status',missing,'oops'],64)['status']=='invalid_arguments','bad ID')
    ck(cli(['inspect',missing,'99999999'],64)['status']=='invalid_arguments','bad limit')
    if os.name=='nt':print('SKIP encrypted stores and the GCM ledger from key files: POSIX file permissions only')
    for encrypted in ((False,) if os.name=='nt' else (False,True)):
        p=tmp/('PRIVATE-ENCRYPTED' if encrypted else 'PRIVATE-PLAIN');env=base.copy()
        if encrypted:
            key=tmp/'PRIVATE-KEY';key.write_bytes(b'K'*32);key.chmod(0o600);env['GRUGLETDB_KEY_FILE']=str(key)
        create='require $argv[1]; $s=new GrugletDB\\LocalStore($argv[2],encryption:GrugletDB\\KeyEnvelope::fromEnvironment($argv[2]));$db=GrugletDB\\openDatabase("lsm-packed",$s,0);$t=$db->begin();$t->put("PRIVATE-PAYLOAD","PRIVATE-VALUE");$t->commit();echo $t->id;'
        tx=subprocess.check_output(['php','-n','-r',create,str(root/'src/GrugletDB.php'),str(p)],env=env,text=True)
        before=snap(p)
        for op in ('health','inspect','verify','verify-quick'):
            r=cli([op,p],0,env);ck(r['status']=='ok' and r['encrypted']==encrypted,'status');ck('PRIVATE' not in json.dumps(r) and tx not in json.dumps(r),'redacted')
        ck(snap(p)==before,'no mutations')
        if encrypted:ck(cli(['health',p],1)['status']=='error','wrong encryption mode');ck(snap(p)==before,'wrong key no mutation')
        for lock in ('commit.lock','maintenance.lock'):
            with (p/lock).open('rb') as f:
                assert take_lock(f,wait=True);ck(cli(['health',p],2,env)['status']=='busy','busy');unlock(f)
        ck(cli(['tx-status',p,tx],0,env)['status']=='committed','reconcile');ck(cli(['tx-status',p,'0'*32],3,env)['safe_to_retry'] is False,'no retry')
        marker=p/'INITIALIZED';marker.unlink();ck(cli(['health',p],1,env)['status']=='degraded','missing marker flagged');ck(not marker.exists(),'marker not repaired')
        lock=p/'maintenance.lock';lock.unlink();ck(cli(['health',p],1,env)['status']=='error','missing lock');ck(not lock.exists(),'lock not created')
        if os.name!='nt':lock.symlink_to(tmp/'PRIVATE-KEY');ck(cli(['health',p],1,env)['status']=='error','symlink')
    if os.name!='nt':
        # Budget-backed encryption: inspection must not reserve any nonces or recreate a missing ledger lock.
        p=tmp/'PRIVATE-BUDGET-STORE'; key=tmp/'PRIVATE-BUDGET-KEY'; key.write_bytes(b'B'*32);key.chmod(0o600); ledger=tmp/'PRIVATE-LEDGER'
        setup='require $argv[1];$enc=GrugletDB\\GcmBudget::initialize(new GrugletDB\\Aes256Gcm(str_repeat("B",32)),$argv[3]);$s=new GrugletDB\\LocalStore($argv[2],encryption:$enc);$d=GrugletDB\\openDatabase("lsm-packed",$s,0);$t=$d->begin();$t->put("a","b");$t->commit();'
        subprocess.run(['php','-n','-r',setup,str(root/'src/GrugletDB.php'),str(p),str(ledger)],check=True,env=base)
        env=base|{'GRUGLETDB_KEY_FILE':str(key),'GRUGLETDB_GCM_BUDGET':str(ledger)}; old=ledger.read_bytes(); before=snap(p)
        ck(cli(['verify',p],0,env)['status']=='ok','budget verify');ck(ledger.read_bytes()==old and snap(p)==before,'budget unchanged')
        lock=pathlib.Path(str(ledger)+'.lock');lock.unlink();ck(cli(['health',p],1,env)['status']=='error','missing ledger lock');ck(not lock.exists(),'ledger lock not recreated')
    # Empty initialized namespace (no commits) with existing lock files.
    p=tmp/'empty'; setup='require $argv[1];$s=new GrugletDB\\LocalStore($argv[2]);$s->protect()->release();'
    subprocess.run(['php','-n','-r',setup,str(root/'src/GrugletDB.php'),str(p)],check=True,env=base)
    ck(cli(['health',p],1)['status']=='empty','empty is not ready')
print(f'CLI: {n} checks PASS')
