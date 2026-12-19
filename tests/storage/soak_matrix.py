#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Local PHP matrix. Missing versions are explicitly NOT TESTED; no install/network."""
import argparse,json,os,pathlib,re,shutil,subprocess,tempfile,time,sys
ROOT=pathlib.Path(__file__).resolve().parents[2]
ap=argparse.ArgumentParser();ap.add_argument('--output',required=True);ap.add_argument('--require-all',action='store_true');ap.add_argument('--adodb');ap.add_argument('--php',action='append',default=[],help='Additional PHP CLI path');a=ap.parse_args()
out=pathlib.Path(a.output);out.mkdir(parents=False,exist_ok=False);binaries={};rows=[]
for cmd in ['php8.3','php8.4','php8.5','php',*a.php]:
 path=shutil.which(cmd)
 if path:
  try:
   info=json.loads(subprocess.check_output([path,'-n','-r','echo json_encode([PHP_VERSION,PHP_INT_SIZE,extension_loaded("openssl")]);'],text=True,timeout=10));binaries.setdefault('.'.join(info[0].split('.')[:2]),(path,info))
  except (subprocess.SubprocessError,ValueError) as ex:print('Unable to inspect',cmd,repr(ex),file=sys.stderr)
for version in ('8.3','8.4','8.5'):
 if version not in binaries:rows.append(dict(version=version,status='NOT_TESTED',reason='CLI not available'));continue
 php,info=binaries[version];row=dict(version=version,full_version=info[0],int_bytes=info[1],openssl=info[2],status='PASS',suites=[]);rows.append(row)
 with tempfile.TemporaryDirectory(prefix='grugletdb-matrix-') as td:
  work=pathlib.Path(td);env=os.environ.copy();env.pop('GRUGLETDB_TEST_KEY_FILE',None)
  for name in ('GRUGLETDB_ENGINE','GRUGLETDB_KEY_FILE','GRUGLETDB_KEY_ENVELOPE','GRUGLETDB_KEK_FILE','GRUGLETDB_GCM_BUDGET'):env.pop(name,None)
  suites=[('storage','tests/storage/basic.php',[str(work/'storage')]),('backup','tests/backup/backup.php',[str(work/'backup')]),('integrity','tests/storage/integrity.php',[]),('packed','tests/storage/packed.php',[str(work/'packed')]),('security','tests/security/limits.php',[str(work/'security')]),('hctree','tests/storage/conflict_scenarios.php',[str(work/'hctree')])]
  if a.adodb:suites.extend([('adodb','tests/adodb/integration.php',[a.adodb]),('adodb-helpers','tests/adodb/helpers.php',[a.adodb])])
  files=sorted(p for d in ('src','bin','drivers','tools/remote','tests/remote') for p in (ROOT/d).rglob('*.php'))
  start=time.monotonic();lint=[]
  for f in files:
   c=subprocess.run([php,'-n','-l',str(f)],capture_output=True,text=True,timeout=10);lint.append(c.stdout+c.stderr)
   if c.returncode:row['status']='FAIL'
  (out/f'{version}-lint.txt').write_text(''.join(lint));row['lint_files']=len(files);row['lint_seconds']=round(time.monotonic()-start,3)
  for name,file,args in suites:
   start=time.monotonic();p=subprocess.run([php,'-n',str(ROOT/file),*args],capture_output=True,text=True,timeout=180,env=env);(out/f'{version}-{name}.txt').write_text(p.stdout+p.stderr)
   row['suites'].append(dict(name=name,exit=p.returncode,seconds=round(time.monotonic()-start,3)))
   if p.returncode:row['status']='FAIL'
 (out/'matrix.json').write_text(json.dumps(rows,indent=2)+'\n')
(out/'matrix.json').write_text(json.dumps(rows,indent=2)+'\n');print(json.dumps(rows,indent=2))
if any(x['status']=='FAIL' for x in rows) or a.require_all and any(x['status']!='PASS' for x in rows):sys.exit(1)
