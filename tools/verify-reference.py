#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Check that reference/ holds exactly the preserved originals it claims to hold.

Every file under reference/ (apart from the README, provenance.json and the archive manifests) must be listed in
reference/provenance.json, with the recorded SHA-256 and size. With --archives DIR the original archives are opened as
well: each archive must have the recorded SHA-256, and each preserved file must equal the byte content of its
member in the archive. Nothing is downloaded and nothing under reference/ is changed.

usage: tools/verify-reference.py [--archives DIR] [--json]
"""
import argparse
import hashlib
import json
import pathlib
import sys
import zipfile

ROOT = pathlib.Path(__file__).resolve().parents[1]
REF = ROOT / 'reference'
sha = lambda b: hashlib.sha256(b).hexdigest()


def records():
    """(archive name, archive sha256, member in archive, preserved path, sha256, bytes)"""
    for source in json.loads((REF / 'provenance.json').read_text(encoding='utf-8'))['sources']:
        for f in source['files']:
            yield source['archive'], source['archive_sha256'], f['member'], f['path'], f['sha256'], f['bytes']


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('--archives', type=pathlib.Path)
    ap.add_argument('--json', action='store_true')
    a = ap.parse_args()
    problems = []
    listed = set()
    checked = equal = 0
    archives = {}
    by_sha = {}
    if a.archives:
        for zp in sorted(a.archives.glob('*.zip')):
            by_sha.setdefault(sha(zp.read_bytes()), zp)
    prov = 'provenance.json'
    for archive, asha, member, preserved, want, size in records():
        path = ROOT / preserved
        if preserved in listed:
            problems.append(f'{prov}: {preserved} is listed twice')
        listed.add(preserved)
        if not path.is_file():
            problems.append(f'{prov}: {preserved} is missing')
            continue
        data = path.read_bytes()
        checked += 1
        if sha(data) != want:
            problems.append(f'{prov}: {preserved} does not match the recorded SHA-256')
        if len(data) != size:
            problems.append(f'{prov}: {preserved} has {len(data)} bytes, recorded {size}')
        if a.archives:
            zp = a.archives / archive
            if not zp.is_file():
                zp = by_sha.get(asha)
            if zp is None:
                problems.append(f'{archive}: original archive not found in {a.archives}')
                continue
            z = archives.get(zp)
            if z is None:
                if sha(zp.read_bytes()) != asha:
                    problems.append(f'{zp.name}: SHA-256 differs from the recorded {asha}')
                    archives[zp] = False
                    continue
                z = archives[zp] = zipfile.ZipFile(zp)
            if z is False:
                continue
            names = set(z.namelist())
            top = {n.split('/')[0] for n in names if '/' in n}
            found = [c for c in [member] + [t + '/' + member for t in sorted(top)] if c in names]
            if not found:
                problems.append(f'{zp.name}: has no member {member}')
            elif z.read(found[0]) == data:
                equal += 1
            else:
                problems.append(f'{preserved} differs from {zp.name}:{found[0]}')
    manifests = 0
    if a.archives:
        for m in sorted(REF.glob('*manifest.json')):
            for e in json.loads(m.read_text()):
                zp = by_sha.get(e['sha256'])
                if zp is None:
                    problems.append(f'{m.name}: no archive in {a.archives} has SHA-256 {e["sha256"]} ({e["archive"]})')
                    continue
                n = len(zipfile.ZipFile(zp).namelist())
                want = e['entries'] if isinstance(e['entries'], int) else len(e['entries'])
                if n != want:
                    problems.append(f'{m.name}: {e["archive"]} has {n} entries, recorded {want}')
                manifests += 1
    own = {'README.md', 'provenance.json', 'manifest.json', 'storage-manifest.json', 'cross-language-manifest.json'}
    for p in sorted(REF.rglob('*')):
        if p.is_file():
            rel = p.relative_to(ROOT).as_posix()
            if rel not in listed and not (p.parent == REF and p.name in own):
                problems.append(f'{rel} is under reference/ but no provenance record lists it')
    out = {'preserved_files_checked': checked, 'archives_in_manifests_checked': manifests, 'equal_to_original_member': equal if a.archives else None, 'problems': problems}
    if a.json:
        print(json.dumps(out, indent=1))
    else:
        print(f'{checked} preserved files match their records' + (f'; {equal} equal to the original archive member; {manifests} archives of the manifests found with the recorded SHA-256 and entry count' if a.archives else '; originals not supplied (--archives)'))
        for x in problems:
            print('PROBLEM', x)
    return 1 if problems else 0


if __name__ == '__main__':
    sys.exit(main())
