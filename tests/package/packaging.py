#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Test a standalone distribution; optionally run genuine Composer path and ZIP installations."""
import argparse, hashlib, json, os, pathlib, shutil, subprocess, sys, tempfile, zipfile
ROOT=pathlib.Path(__file__).resolve().parents[2]

def main():
    p=argparse.ArgumentParser(description=__doc__);p.add_argument('--dist',type=pathlib.Path,required=True);p.add_argument('--adodb',type=pathlib.Path);p.add_argument('--composer',action='store_true');a=p.parse_args()
    dist=a.dist.resolve();ado=str(a.adodb.resolve()) if a.adodb else None
    if ado and not pathlib.Path(ado).is_file(): p.error('ADOdb entry point absent')
    env={k:v for k,v in os.environ.items() if not k.startswith(('AWS_','GRUGLETDB_','COMPOSER_'))}
    env['COMPOSER_DISABLE_NETWORK']='1';env['COMPOSER_NO_INTERACTION']='1'
    def run(args,cwd): return subprocess.check_output([str(x) for x in args],cwd=cwd,env=env,stderr=subprocess.STDOUT,text=True,timeout=120)
    def verify_cli(path,db,cwd):
        # Windows does not run a script by its first line.
        out=json.loads(run(([] if os.name!='nt' else ['php','-n'])+[path,'integrity_check',db],cwd));print('CLI integrity:',out)
        if not out.get('ok',False): raise RuntimeError('CLI integrity check failed')
    def smoke(bootstrap,pkg,app,cli):
        db=app/'db';args=['php','-n',ROOT/'tests/package/consumer.php',bootstrap,db,pkg]+([ado] if ado else [])
        print(run(args,app),end='');verify_cli(cli,db,app)
    with tempfile.TemporaryDirectory(prefix='gdb-package-') as td:
        t=pathlib.Path(td);app=t/'manual';app.mkdir();pkg=t/'unpacked'/'grugletdb'
        # Only trusted builder output; still reject path traversal before extraction.
        with zipfile.ZipFile(dist) as z:
            if len(z.namelist())!=len(set(z.namelist())): raise ValueError('duplicate ZIP members')
            for i in z.infolist():
                n=pathlib.PurePosixPath(i.filename)
                if n.is_absolute() or '..' in n.parts or not n.parts or n.parts[0]!='grugletdb' or '\\' in i.filename: raise ValueError('unsafe ZIP')
                out=t/'unpacked'/i.filename;out.parent.mkdir(parents=True,exist_ok=True);out.write_bytes(z.read(i));out.chmod((i.external_attr>>16)&0o777)
        m=json.loads((pkg/'DISTRIBUTION_MANIFEST.json').read_text());version=m['version'];files={x['path']:x['sha256'] for x in m['files']}
        actual={x.relative_to(pkg).as_posix() for x in pkg.rglob('*') if x.is_file()}-{'DISTRIBUTION_MANIFEST.json'}
        if actual!=set(files) or any(hashlib.sha256((pkg/n).read_bytes()).hexdigest()!=h for n,h in files.items()):raise ValueError('dist mismatch')
        if os.name=='nt': print('SKIP file modes of the unpacked package: Windows has no POSIX modes')
        elif any(((pkg/x['path']).stat().st_mode&0o777)!=x['mode'] for x in m['files']): raise ValueError('dist mode mismatch')
        for n in ('LICENSE','THIRD_PARTY_NOTICES.md','CODE_PROVENANCE.md','VERSION','composer.json','bin/grugletdb'):
            if n not in files: raise ValueError('missing '+n)
        if any((pkg/n).exists() for n in ('tests','benchmarks','tools','.github','RELEASE_MANIFEST.json')):raise ValueError('unexpected development files')
        print('PASS distribution exact manifest and required notices')
        smoke(pkg/'src/GrugletDB.php',pkg,app,pkg/'bin/grugletdb')
        # Also test invocation through a symlink outside the package (not Composer proxy).
        if os.name=='nt': print('SKIP command through a symbolic link: Windows needs a privilege to create one')
        else: alias=app/'grugletdb';alias.symlink_to(pkg/'bin/grugletdb');verify_cli(alias,app/'db',app)
        if not a.composer:
            print('SKIP Composer resolver/autoload/proxy: --composer not requested');return
        composer=shutil.which('composer')
        if not composer: raise RuntimeError('Composer required but unavailable')
        env['COMPOSER_HOME']=str(t/'composer-home');env['COMPOSER_CACHE_DIR']=str(t/'composer-cache')
        print(run([composer,'validate','--strict'],pkg))
        meta=json.loads((pkg/'composer.json').read_text());name=meta['name']
        # The path repository injects the intended version without hardcoding it in composer.json.
        pathrepo={'type':'path','url':str(pkg),'options':{'symlink':False,'versions':{name:version}}}
        zipmeta={k:v for k,v in meta.items() if k in ('name','type','require','autoload','bin','license','description')}
        zipmeta.update(version=version,dist={'type':'zip','url':dist.as_uri(),'shasum':hashlib.sha1(dist.read_bytes()).hexdigest()})
        for label,repo in [('path',pathrepo),('zip',{'type':'package','package':zipmeta})]:
            app=t/label;app.mkdir();config={'name':'test/grugletdb-consumer','require':{name:version},'repositories':[repo,{'packagist.org':False}],'config':{'allow-plugins':False}}
            (app/'composer.json').write_text(json.dumps(config))
            print(run([composer,'install','--no-interaction','--no-plugins','--no-scripts','--prefer-dist'],app))
            installed=app/'vendor'/name
            if installed.is_symlink():raise RuntimeError('package not isolated')
            smoke(app/'vendor/autoload.php',installed,app,app/'vendor/bin/grugletdb')
            print(run([composer,'dump-autoload','--classmap-authoritative','--no-interaction','--no-plugins','--no-scripts'],app))
            other=app/'optimized';other.mkdir();smoke(app/'vendor/autoload.php',installed,other,app/'vendor/bin/grugletdb')
            print('PASS genuine Composer '+label+' install and proxy')
if __name__=='__main__':
    try: main()
    except subprocess.CalledProcessError as e: print(e.output,file=sys.stderr);raise
