#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Build deterministic experimental source and PHP distributions from a verified manifest."""
import argparse, hashlib, json, pathlib, re, stat, zipfile
ROOT = pathlib.Path(__file__).resolve().parents[1]
MANIFEST = 'RELEASE_MANIFEST.json'
RUNTIME_MANIFEST = 'DISTRIBUTION_MANIFEST.json'
EXCLUDE_DIRS = {'.github', 'experimental', 'benchmarks', 'tests', 'tools', 'python'}
EXCLUDE_FILES = {'.gitattributes', '.gitignore', MANIFEST}

def sha(data): return hashlib.sha256(data).hexdigest()
def canonical(data): return (json.dumps(data, indent=2, ensure_ascii=False)+'\n').encode()
def safe(path):
    p = pathlib.PurePosixPath(path)
    if not path or p.is_absolute() or str(p) != path or '..' in p.parts or '\\' in path:
        raise ValueError(f'unsafe member {path!r}')
    return p

def load_source():
    raw = (ROOT/MANIFEST).read_bytes(); m = json.loads(raw)
    version = (ROOT/'VERSION').read_text().strip()
    if not re.fullmatch(r'\d+\.\d+\.\d+-alpha\.\d+',version) or m['version'] != version:
        raise ValueError('version mismatch')
    files = {}; modes = {}
    for item in m['files']:
        name = item['path']; p = ROOT/safe(name)
        if name in files or name in (MANIFEST,RUNTIME_MANIFEST) or not p.is_file() or any(q.is_symlink() for q in [p,*p.parents] if q != ROOT.parent and ROOT in q.parents):
            raise ValueError(f'invalid source member {name}')
        data = p.read_bytes()
        if sha(data) != item['sha256']: raise ValueError(f'hash mismatch: {name}')
        mode = item['mode']
        if mode not in (0o644, 0o755): raise ValueError(f'invalid mode: {name}')
        files[name] = data; modes[name] = mode
    files[MANIFEST] = raw; modes[MANIFEST] = 0o644
    return version, files, modes

def runtime_member(name):
    return safe(name).parts[0] not in EXCLUDE_DIRS and name not in EXCLUDE_FILES

def write_zip(path, files, modes):
    with zipfile.ZipFile(path, 'x', compression=zipfile.ZIP_DEFLATED, compresslevel=9) as z:
        for name, data in sorted(files.items()):
            info = zipfile.ZipInfo('grugletdb/'+name, (2020,1,1,0,0,0))
            info.create_system=3
            mode=modes[name]
            info.external_attr=(stat.S_IFREG|mode)<<16
            z.writestr(info,data,compress_type=zipfile.ZIP_DEFLATED,compresslevel=9)

def verify_zip(path, manifest_name):
    with zipfile.ZipFile(path) as z:
        names=z.namelist()
        if len(names)!=len(set(names)) or any(not n.startswith('grugletdb/') for n in names): raise ValueError('invalid ZIP members')
        files={str(safe(n.removeprefix('grugletdb/'))):z.read(n) for n in names}
        modes={n.removeprefix('grugletdb/'):(z.getinfo(n).external_attr>>16)&0o777 for n in names}
    manifest=json.loads(files.pop(manifest_name))
    expected={f['path']:f['sha256'] for f in manifest['files']}
    if any(modes.get(f['path'])!=f['mode'] for f in manifest['files']): raise ValueError('archive mode mismatch')
    if len(expected)!=len(manifest['files']) or set(files)!=set(expected) or any(sha(d)!=expected[n] for n,d in files.items()): raise ValueError('archive manifest mismatch')
    if files['VERSION'].decode().strip()!=manifest['version']: raise ValueError('archive version mismatch')
    return len(files)

def main():
    p=argparse.ArgumentParser(description=__doc__);p.add_argument('--output',type=pathlib.Path,required=True);a=p.parse_args()
    output=a.output.resolve()
    if output==ROOT or ROOT in output.parents: p.error('output must be outside source tree')
    version,files,modes=load_source()
    output.mkdir(parents=True,exist_ok=False)
    runtime={n:d for n,d in files.items() if runtime_member(n)}
    runtime[RUNTIME_MANIFEST]=canonical({'version':version,'edition':'php','source_manifest_sha256':sha(files[MANIFEST]),'files':[{'path':n,'sha256':sha(d),'mode':modes[n]} for n,d in sorted(runtime.items())]})
    modes[RUNTIME_MANIFEST]=0o644
    for edition,members,mname in [('source',files,MANIFEST),('php',runtime,RUNTIME_MANIFEST)]:
        path=output/f'grugletdb-{version}-{edition}.zip';write_zip(path,members,modes)
        count=verify_zip(path,mname);digest=sha(path.read_bytes())
        (output/(path.name+'.sha256')).write_text(f'{digest}  {path.name}\n')
        print(f'{path.name}: {count} verified members + manifest; {path.stat().st_size} bytes; {digest}')
if __name__=='__main__': main()
