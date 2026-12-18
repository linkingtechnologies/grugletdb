#!/usr/bin/env python3
"""Real ENOSPC on a small private volume: an 8 MiB tmpfs through disk_full.sh, or on Windows a volume of at most
128 MiB made for this and given as the argument (.github/workflows/windows-check.yml). Never point it at another."""
import errno,json,os,pathlib,shutil,subprocess,sys,tempfile
root=pathlib.Path(__file__).resolve().parent;mount=pathlib.Path(sys.argv[1]);res=[]
windows=os.name=='nt';assert mount.is_mount() and shutil.disk_usage(mount).total<=(128 if windows else 8)*1024*1024
def free_bytes():return shutil.disk_usage(mount).free
# Key files need POSIX file permissions.
modes=('plain',) if windows else ('plain','encrypted')
for engine in ('lsm-binary','lsm-packed','lsm-o1'):
 for mode in modes:
  with tempfile.TemporaryDirectory(dir=mount) as td:
   p=pathlib.Path(td);env=dict(os.environ);env.pop('GRUGLETDB_TEST_KEY_FILE',None)
   if mode=='encrypted':(p/'key').write_bytes(os.urandom(32));env['GRUGLETDB_TEST_KEY_FILE']=str(p/'key')
   cmd=['php','-n',str(root/'disk_full.php'),str(p/'db'),engine]
   def call(action):return subprocess.check_output(cmd+[action],env=env,text=True,stderr=subprocess.STDOUT,timeout=20).strip()
   head=call('seed');f=p/'filler'
   # Leave a little room for creating and partially writing the attempted object.
   free=free_bytes();assert free>65536
   with f.open('wb',buffering=0) as fd:
    left=free-65536
    while left:
     n=fd.write(b'\0'*min(left,65536));assert n>0;left-=n
   free_before=free_bytes()
   assert 0<free_before<=65536
   fault=call('fault');assert 'No space left on device' in fault or 'errno=28' in fault,fault
   result=json.loads(fault.splitlines()[-1]);assert call('verify')==head
   f.unlink();retry=json.loads(call('retry'));assert retry['ok'] and retry['visible_keys']==2
   row=dict(engine=engine,mode=mode,free_bytes_before=free_before,error=result,raw_output=fault,unchanged_head=True,recovered=True);res.append(row);print(json.dumps(row),flush=True)

late=[]
# NTFS keeps a file as small as HEAD inside its own tables, so filling a volume late does not make publication fail.
if windows:print('SKIP disk full after the object batch: NTFS still accepts the small writes that publish it')
for mode in () if windows else modes:
 for phase in ('after_object_batch_sync','after_group_publish'):
  with tempfile.TemporaryDirectory(dir=mount) as td:
   p=pathlib.Path(td);env=dict(os.environ);env.pop('GRUGLETDB_TEST_KEY_FILE',None)
   if mode=='encrypted':(p/'key').write_bytes(os.urandom(32));env['GRUGLETDB_TEST_KEY_FILE']=str(p/'key')
   raw=subprocess.check_output(['php','-n',str(root/'disk_full_late.php'),str(p/'db'),phase],env=env,text=True,stderr=subprocess.STDOUT,timeout=20).strip()
   assert 'No space left on device' in raw or 'errno=28' in raw,raw
   r=json.loads(raw.splitlines()[-1]);assert r['recovered'] and r['reconciled_committed']==(phase=='after_group_publish');r.update(mode=mode,raw_output=raw);late.append(r);print(json.dumps(r),flush=True)
