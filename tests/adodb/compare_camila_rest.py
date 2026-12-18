#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Compare typed decoded JSON and final application state; no error exemptions."""
import json
import sys
from pathlib import Path

def canonical(x):
    return json.dumps(x, sort_keys=True, ensure_ascii=False, separators=(',', ':'))

reference = json.loads(Path(sys.argv[1]).read_text())
assert len(reference['requests']) == 18, 'incomplete reference'
for path in sys.argv[2:]:
    actual = json.loads(Path(path).read_text())
    assert len(actual['requests']) == len(reference['requests']), 'incomplete candidate'
    for i, (want, got) in enumerate(zip(reference['requests'], actual['requests'], strict=True)):
        if canonical(want) != canonical(got):
            raise SystemExit(f'{path} request {i+1}: expected {want!r}, got {got!r}')
    if canonical(reference['state']) != canonical(actual['state']):
        raise SystemExit(f'{path}: final state differs: {actual["state"]!r}')
    print(f'{path}: {len(actual["requests"])} REST responses and final state match SQLite')
