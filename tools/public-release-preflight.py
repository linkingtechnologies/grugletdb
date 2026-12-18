#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Offline structural preflight. Never authorizes publication or beta promotion."""
import argparse
import hashlib
import importlib.util
import json
from pathlib import Path, PurePosixPath
import re
import stat
import zipfile

ROOT = Path(__file__).resolve().parents[1]
VERSION = (ROOT / 'VERSION').read_text().strip()
SPEC = importlib.util.spec_from_file_location('builder', ROOT / 'tools/build-distribution.py')
builder = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(builder)

REQUIRED = ('README.md', 'VERSION', 'LICENSE', 'COPYING', 'THIRD_PARTY_NOTICES.md', 'CODE_PROVENANCE.md',
            'SECURITY.md', 'CONTRIBUTING.md', 'docs/PUBLIC_RELEASE_NOTES.md', 'docs/RELEASE_CHECKLIST.md',
            'docs/QUICKSTART.md', 'docs/RELEASE_READINESS.md', 'docs/MAINTAINER_RELEASE.md',
            'docs/DISTRIBUTION.md', 'examples/quickstart.php', 'composer.json', 'bin/grugletdb')
PUBLIC_DOCS = ('README.md', 'docs/README.md', 'docs/PUBLIC_RELEASE_NOTES.md', 'docs/QUICKSTART.md',
               'docs/RELEASE_READINESS.md', 'docs/MAINTAINER_RELEASE.md', 'docs/DISTRIBUTION.md')
BLOCKERS = ('owner_publication_approval', 'repository_package_name_and_trademark_review',
            'full_secret_privacy_and_redistribution_review', 'private_disclosure_channel_verified',
            'trusted_artifact_signing_or_distribution_approved')
BETA_BLOCKERS = ('real_provider_multi_host_qualification', 'endurance_and_power_loss',
                 'independent_security_crypto_review', 'rollback_and_generation_safety',
                 'php_matrix_and_composer_ci', 'rpo_rto_and_release_support_policy')


def require(ok, label):
    if not ok:
        raise ValueError(label)


def sha(data):
    return hashlib.sha256(data).hexdigest()


def archive(path, edition):
    require(path.name == f'grugletdb-{VERSION}-{edition}.zip', f'{edition}: filename/version mismatch')
    digest = sha(path.read_bytes())
    require(Path(str(path)+'.sha256').read_text() == f'{digest}  {path.name}\n', f'{edition}: checksum mismatch')
    manifest_name = 'RELEASE_MANIFEST.json' if edition == 'source' else 'DISTRIBUTION_MANIFEST.json'
    builder.verify_zip(path, manifest_name)
    with zipfile.ZipFile(path) as z:
        require(z.testzip() is None, f'{edition}: ZIP CRC failed')
        members = {}
        modes = {}
        for i in z.infolist():
            name = i.filename.removeprefix('grugletdb/')
            require(i.filename == 'grugletdb/'+name and str(builder.safe(name)) == name,
                    f'{edition}: invalid member {name}')
            require(stat.S_IFMT(i.external_attr >> 16) == stat.S_IFREG, f'{edition}: nonregular member {name}')
            members[name] = z.read(i)
            modes[name] = (i.external_attr >> 16) & 0o777
    return members, modes, digest


def check_docs(files):
    for name in REQUIRED:
        require(name in files, 'missing public file: '+name)
    for name in PUBLIC_DOCS:
        for target in re.findall(r'\]\(([^)\s]+)\)', files[name].decode()):
            if target.startswith(('https://', 'http://', '#')):
                continue
            target = target.split('#', 1)[0]
            # Resolve relative path without depending on the host's current directory.
            parts = []
            for part in (PurePosixPath(name).parent / target).parts:
                if part == '..':
                    require(bool(parts), 'document link escapes package')
                    parts.pop()
                elif part != '.':
                    parts.append(part)
            dest = '/'.join(parts)
            require(dest in files or any(p.startswith(dest+'/') for p in files), f'broken link {name}: {target}')


def check_path_hygiene(files):
    # Narrow path check only: does not inspect content, history or embedded secrets.
    for path in files:
        p = PurePosixPath(path)
        n = p.name.lower()
        require(not (n in ('.env', 'composer.lock', 'id_rsa', 'id_ed25519') or
                    n.endswith(('.tfstate', '.tfplan', '.tfvars', '.tfvars.json', '.key', '.ldk', '.gdk', '.kms', '.p12', '.pfx')) or
                    '.tfstate.' in n or any(v in ('.git', 'vendor', '.terraform', '__pycache__') for v in p.parts)),
                f'prohibited release path: {path}')


def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument('--source', required=True, type=Path)
    p.add_argument('--php', required=True, type=Path)
    p.add_argument('--output', required=True, type=Path)
    p.add_argument('--require-public', action='store_true', help='fail closed: external owner gates are not verified here')
    a = p.parse_args()
    if a.output.exists() or ROOT == a.output.resolve() or ROOT in a.output.resolve().parents:
        p.error('new report path outside source tree required')
    report = {'version':VERSION, 'status':'FAIL_LOCAL_PREFLIGHT', 'checks':[],
              'public_upload_authorized':False, 'packagist_submission_authorized':False,
              'beta_authorized':False, 'external_public_gates':dict.fromkeys(BLOCKERS,'not_verified'),
              'external_beta_gates':dict.fromkeys(BETA_BLOCKERS,'not_verified')}
    try:
        version, expected, modes = builder.load_source()
        require(version == VERSION, 'source version mismatch')
        src, sm, sd = archive(a.source.resolve(), 'source')
        require(src == expected and sm == modes, 'source ZIP differs from exact source manifest')
        report['checks'].append('source_exact_manifest_and_checksum')
        php, pm, pd = archive(a.php.resolve(), 'php')
        runtime = {k:v for k,v in src.items() if builder.runtime_member(k)}
        m = json.loads(php['DISTRIBUTION_MANIFEST.json'])
        require(m['edition'] == 'php' and m['source_manifest_sha256'] == sha(src['RELEASE_MANIFEST.json']), 'PHP source binding mismatch')
        require({k:v for k,v in php.items() if k != 'DISTRIBUTION_MANIFEST.json'} == runtime, 'PHP edition differs from source projection')
        require(all(pm[k] == sm[k] for k in runtime), 'PHP permission projection mismatch')
        report['checks'].append('php_exact_projection_and_checksum')
        for edition, files in [('source',src),('php',php)]:
            check_docs(files)
            report['checks'].append(edition+'_required_public_docs_and_relative_links')
            check_path_hygiene(files)
            report['checks'].append(edition+'_narrow_path_hygiene')
        meta = json.loads(src['composer.json'])
        require(meta['name'] == 'linkingtechnologies/grugletdb' and meta['license']=='LGPL-3.0-only' and 'version' not in meta and meta['require']=={'php':'>=8.3 <9.0','php-64bit':'*'}, 'unexpected composer metadata')
        require(meta['autoload']['files']==['src/GrugletDB.php'] and meta['bin']==['bin/grugletdb'], 'unexpected bootstrap/launcher')
        report['checks'].append('composer_metadata_static_only')
        report.update(status='PASS_LOCAL_PREFLIGHT_PUBLICATION_BLOCKED', source_members=len(src), php_members=len(php), source_sha256=sd, php_sha256=pd)
    except (OSError, ValueError, KeyError, TypeError, zipfile.BadZipFile) as e:
        report['error'] = str(e)
    a.output.write_text(json.dumps(report,indent=2)+'\n')
    print(json.dumps(report,indent=2))
    if report['status'] != 'PASS_LOCAL_PREFLIGHT_PUBLICATION_BLOCKED':
        return 1
    return 2 if a.require_public else 0

if __name__ == '__main__':
    raise SystemExit(main())
