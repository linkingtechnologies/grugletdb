#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Refresh approved release members; never discover or silently include new files."""
import argparse
import hashlib
import json
from pathlib import Path, PurePosixPath
import sys

ROOT = Path(__file__).resolve().parents[1]
MANIFEST = ROOT / 'RELEASE_MANIFEST.json'


def main():
    p = argparse.ArgumentParser(description=__doc__)
    mode = p.add_mutually_exclusive_group(required=True)
    mode.add_argument('--check', action='store_true')
    mode.add_argument('--write', action='store_true')
    args = p.parse_args()
    original = json.loads(MANIFEST.read_bytes())
    if original['version'] != (ROOT / 'VERSION').read_text().strip():
        p.error('version mismatch; update metadata explicitly')
    seen = set()
    changed = []
    for item in original['files']:
        name = item['path']
        relative = PurePosixPath(name)
        if (not name or relative.is_absolute() or str(relative) != name
                or '..' in relative.parts or '\\' in name or name in seen
                or name in ('RELEASE_MANIFEST.json', 'DISTRIBUTION_MANIFEST.json')):
            p.error(f'invalid member: {name}')
        seen.add(name)
        file = ROOT / relative
        if not file.is_file() or any(q.is_symlink() for q in (file, *file.parents) if q == ROOT or ROOT in q.parents):
            p.error(f'missing or unsafe member: {name}')
        if item['mode'] not in (0o644, 0o755):
            p.error(f'invalid approved mode: {name}')
        digest = hashlib.sha256(file.read_bytes()).hexdigest()
        if item['sha256'] != digest:
            changed.append(name)
            item['sha256'] = digest
    for name in changed:
        print(f'stale: {name}')
    if args.write and changed:
        temporary = MANIFEST.with_suffix('.json.tmp')
        temporary.write_bytes((json.dumps(original, indent=2, ensure_ascii=False) + '\n').encode())
        temporary.replace(MANIFEST)
    print(f'{len(seen)} approved members; {len(changed)} stale hashes')
    return int(args.check and bool(changed))


if __name__ == '__main__':
    sys.exit(main())
