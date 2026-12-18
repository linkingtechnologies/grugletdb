#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Check approved baseline members, selected documentation links and historical path boundaries."""
import hashlib
import json
from pathlib import Path, PurePosixPath
import re
import subprocess
import sys
from urllib.parse import unquote, urlsplit

ROOT = Path(__file__).resolve().parents[1]
REQUIRED = {
    'docs/IMPLEMENTATION_CONTRACT.md', 'docs/SUPPORT_MATRIX.md',
    'docs/SPECIFICATION.md', 'docs/STORAGE_FORMAT.md',
    'docs/TRANSACTION_PROTOCOL.md', 'docs/CONFORMANCE.md',
    'docs/history/DEVELOPMENT_TIMELINE.md',
    'tools/check-baseline.py', 'tools/test-core.sh',
    'tools/release-readiness.py', 'tests/conformance/sql_corpus.py',
}
ARCHIVED = {
    'docs/QA0_SQL_BASELINE.md', 'docs/QA0_APPLICATION_WORKLOADS.md',
    'docs/QA0_CRUD_API_AUDIT.md', 'docs/QA0_ORDERED_INDEX_AUDIT.md',
    'docs/REFACTORING_PROPOSAL.md',
}
WORKFLOWS = {
    'core-qualification.yml': 'Core qualification',
    'distribution.yml': 'Distribution qualification',
    'sql-conformance.yml': 'SQL conformance',
    'application-conformance.yml': 'Application conformance',
    'storage-performance.yml': 'Storage performance',
    'camila-performance.yml': 'Camila Framework performance',
}
LINK = re.compile(r'\]\(([^)\s]+)\)')
MILESTONE = re.compile(r'\b(?:QA0(?:\.[0-9A-Za-z]+)*|M(?:[0-9]+(?:\.[0-9]+)+[a-z]?)|DA[0-4]|BC[1-4])\b')
ACTIVE = ('src/', 'tests/', 'tools/', 'benchmarks/', 'spec/', '.github/', 'docs/')
HISTORICAL = ('docs/history/', 'docs/adr/')
TEXT_SUFFIXES = {'.md', '.php', '.py', '.sh', '.yml', '.yaml', '.txt', '.js'}

def main():
    subprocess.run([sys.executable, str(ROOT/'tools/refresh-release-manifest.py'), '--check'], check=True)
    manifest = json.loads((ROOT/'RELEASE_MANIFEST.json').read_text())
    members = {item['path'] for item in manifest['files']}
    errors = []
    for path in sorted(REQUIRED - members):
        errors.append('missing required member: '+path)
    for path in sorted(ARCHIVED):
        if path in members or (ROOT/path).exists():
            errors.append('historical audit remains at active path: '+path)
    for file, name in WORKFLOWS.items():
        path = '.github/workflows/'+file
        if path not in members or not (ROOT/path).is_file():
            errors.append('missing workflow: '+path)
        elif (ROOT/path).read_text().splitlines()[0] != 'name: '+name:
            errors.append('unexpected workflow name: '+path)
    docs = sorted(p for p in members if p.startswith('docs/') and p.count('/') == 1 and p.endswith('.md'))
    # Check inline local Markdown links in product guides; historical and external
    # targets are not crawled. Code examples and package-edition scope need review.
    link_count = 0
    for path in ['README.md', *docs]:
        in_fence = False
        for number, line in enumerate((ROOT/path).read_text().splitlines(), 1):
            if line.lstrip().startswith(('~~~', '```')):
                in_fence = not in_fence
                continue
            if in_fence:
                continue
            for match in LINK.finditer(line):
                target = urlsplit(match.group(1))
                if target.scheme or target.netloc or not target.path:
                    continue
                dest = (ROOT/path).parent/unquote(target.path)
                if not dest.resolve().is_relative_to(ROOT) or not dest.exists():
                    errors.append(f'{path}:{number}: missing or unsafe local link: {target.path}')
                link_count += 1
    # Residual milestone references are advisory: some are compatibility
    # identifiers, donor attribution, test fixtures or historical citations.
    residual = []
    for path in sorted(members):
        if not path.startswith(ACTIVE) or path.startswith(HISTORICAL) or Path(path).suffix not in TEXT_SUFFIXES:
            continue
        for number, line in enumerate((ROOT/path).read_text(encoding='utf-8', errors='replace').splitlines(), 1):
            if MILESTONE.search(line) or any(PurePosixPath(p).name in line for p in ARCHIVED):
                residual.append(f'{path}:{number}')
    for item in residual:
        print('review historical reference:', item)
    for item in errors:
        print('ERROR:', item, file=sys.stderr)
    print(f'{len(members)} approved members; {link_count} local links checked; {len(residual)} advisory references; {len(errors)} errors')
    return int(bool(errors))

if __name__ == '__main__':
    sys.exit(main())
