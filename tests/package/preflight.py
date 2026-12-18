#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Negative controls for the offline release gate; temporary copies only."""
import argparse
import hashlib
import json
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import zipfile

ROOT=Path(__file__).resolve().parents[2]
P=argparse.ArgumentParser(description=__doc__)
P.add_argument('--dist',type=Path,required=True)
a=P.parse_args()
version=(ROOT/'VERSION').read_text().strip()
source=f'grugletdb-{version}-source.zip'; php=f'grugletdb-{version}-php.zip'

def check(ok,label):
    if not ok: raise RuntimeError(label)
    print('PASS '+label)

def checksum(p):
    Path(str(p)+'.sha256').write_text(f'{hashlib.sha256(p.read_bytes()).hexdigest()}  {p.name}\n')

with tempfile.TemporaryDirectory(prefix='gdb-preflight-') as td:
    t=Path(td)
    for name in (source,php):
        shutil.copyfile(a.dist/name,t/name)
        shutil.copyfile(a.dist/(name+'.sha256'),t/(name+'.sha256'))
    def run(label,expected,*extra):
        out=t/(label+'.json')
        r=subprocess.run([sys.executable,str(ROOT/'tools/public-release-preflight.py'),'--source',str(t/source),'--php',str(t/php),'--output',str(out),*extra],capture_output=True,text=True,timeout=60)
        if r.returncode!=expected: raise RuntimeError(f'{label}: {r.returncode} != {expected}\n{r.stdout}\n{r.stderr}')
        d=json.loads(out.read_text());check(not any(d[k] for k in ('public_upload_authorized','packagist_submission_authorized','beta_authorized')),label+' never authorizes publication')
        check(d['status'].startswith('PASS' if expected in (0,2) else 'FAIL'),label+' expected status')
        return d
    run('valid',0)
    run('require-public',2,'--require-public')
    (t/(php+'.sha256')).write_text('0'*64+'  '+php+'\n')
    check('checksum mismatch' in run('bad-checksum',1)['error'],'wrong checksum rejected')
    checksum(t/php)
    # Alter runtime member and recompute outer checksum. Inner manifest must still fail.
    original=t/'orig.zip';shutil.copyfile(t/php,original)
    with zipfile.ZipFile(original) as src,zipfile.ZipFile(t/php,'w') as dst:
        for info in src.infolist():
            b=src.read(info)
            if info.filename=='grugletdb/README.md':b+=b'\nchanged\n'
            dst.writestr(info,b)
    checksum(t/php)
    check('manifest mismatch' in run('altered-member',1)['error'],'modified member rejected despite recomputed checksum')
    shutil.copyfile(original,t/php);checksum(t/php)
    # Change only the unsigned runtime manifest's source binding, preserving every file hash.
    with zipfile.ZipFile(original) as src,zipfile.ZipFile(t/php,'w') as dst:
        for info in src.infolist():
            b=src.read(info)
            if info.filename=='grugletdb/DISTRIBUTION_MANIFEST.json':
                d=json.loads(b);d['source_manifest_sha256']='0'*64;b=json.dumps(d).encode()
            dst.writestr(info,b)
    checksum(t/php)
    check('source binding mismatch' in run('wrong-binding',1)['error'],'cross-edition source mismatch rejected')
    # Change member kind, leaving permission bits and content intact.
    with zipfile.ZipFile(original) as src,zipfile.ZipFile(t/php,'w') as dst:
        for info in src.infolist():
            b=src.read(info)
            if info.filename=='grugletdb/README.md':info.external_attr=(0o120644<<16)
            dst.writestr(info,b)
    checksum(t/php)
    check('nonregular member' in run('nonregular',1)['error'],'nonregular archive member rejected')
print('Preflight positive and negative controls PASS')
