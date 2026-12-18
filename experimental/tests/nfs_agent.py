#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
import hashlib,json,os,pathlib,subprocess,sys,tempfile
R=pathlib.Path(__file__).resolve().parents[2]
kind,root,run,*args=sys.argv[1:]; p=pathlib.Path(root)
if kind=='info':
    m=json.loads(subprocess.check_output(['findmnt','-J','-T',str(p),'-o','FSTYPE,OPTIONS,SOURCE,TARGET'],text=True))['filesystems'][0]
    boot=pathlib.Path('/proc/sys/kernel/random/boot_id').read_text().strip()
    digest=hashlib.sha256()
    for f in sorted(list((R/'src').rglob('*.php'))+list((R/'experimental/tests').glob('nfs_*.py'))+list((R/'experimental/tests').glob('nfs_*.php'))+list((R/'experimental/tests').glob('nfs_*.c'))+[R/'tests/storage/ledger.py']):
        digest.update(str(f.relative_to(R)).encode()+b'\0'+f.read_bytes())
    print(json.dumps(dict(boot=boot,kernel=os.uname().release,php=subprocess.check_output(['php','-r','echo PHP_VERSION;'],text=True),source_digest=digest.hexdigest(),mount=m)));sys.exit()
if kind=='create':
    p.mkdir(mode=0o700,exist_ok=False); print('{"ok":true}');sys.exit()
mode,action,*extra=args
with tempfile.TemporaryDirectory(prefix='gdb-m115-key-') as td:
    env=os.environ.copy()
    for name in ('GRUGLETDB_TEST_KEY_FILE',): env.pop(name,None)
    if mode=='encrypted':
        key=pathlib.Path(td)/'test.key';key.write_bytes(hashlib.sha256(('PUBLIC TEST FIXTURE '+run).encode()).digest());key.chmod(0o600);env['GRUGLETDB_TEST_KEY_FILE']=str(key)
    env.update(GDB_ACCOUNTS='4',GDB_ADAPTIVE='1',GDB_BYTE_BUDGET='32768',GDB_LOCKED='0')
    if kind=='probe': cmd=['php',str(R/'experimental/tests/nfs_probe.php'),str(p),mode,action,*extra]
    elif kind=='ledger': cmd=['php','-n',str(R/'experimental/tests/nfs_ledger_worker.php'),str(R/'src/GrugletDB.php'),action,str(p),'lsm-packed',*extra]
    else: raise ValueError(kind)
    rc=subprocess.call(cmd,env=env);sys.exit(128-rc if rc<0 else rc)
