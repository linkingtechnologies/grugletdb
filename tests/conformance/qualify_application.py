#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Validate complete multi-seed application workload evidence."""
import argparse
import hashlib
import importlib
import json
import pathlib
import sys
from sql_corpus import SQL
from domains import NAMES
from domains.data import Data
from application import COUNTERS, sql_of

SEEDS = (1, 17, 2026)
PROFILES = ('memory', 'local', 'reopened', 'durable', 'encrypted')


def check(condition, reason):
    if not condition:
        raise ValueError(reason)


def validate(data, commit, seed, profiles=PROFILES):
    check(data['schema'] == 1 and data['commit'] == commit and data['sqlite'] == '3.40.1',
          'wrong report identity')
    check(data.get('sqlite_foreign_keys') is True, 'SQLite foreign key enforcement not recorded')
    check(data['seed'] == seed and data['status'] == 'PASS' and data['differences'] == 0,
          'wrong seed or incomplete/failed run')
    check(tuple(data['modes']) == tuple(profiles), 'missing or unexpected profiles')
    check([d['name'] for d in data['domains']] == NAMES, 'missing, duplicate or reordered domains')
    total = 0
    by_profile = dict.fromkeys(profiles, 0)
    for domain in data['domains']:
        name = domain['name']
        steps = importlib.import_module('domains.' + name).script(Data(seed))
        digest = hashlib.sha256(json.dumps(steps, sort_keys=True, ensure_ascii=False).encode()).hexdigest()
        check(domain['sha256'] == digest and domain['statements'] == len(steps), 'wrong workload: ' + name)
        check(domain['dump_statements'] > 0, 'missing final-state checks: ' + name)
        check([m['name'] for m in domain['modes']] == list(profiles), 'missing profile: ' + name)
        expected = len(steps) + domain['dump_statements']
        skips = sum(bool(COUNTERS.search(sql_of(step))) for step in steps)
        check(domain['expected_reopened_counter_skips'] == skips, 'wrong skip count: ' + name)
        for mode in domain['modes']:
            label = mode['name']
            allowed = skips if label in ('reopened', 'encrypted') else 0
            check(mode['skipped_counters'] == allowed and mode['comparisons'] == expected - allowed
                  and mode['differences'] == 0 and not mode['errors'] and 'seconds' in mode,
                  'incomplete comparison: ' + name + '/' + label)
            total += mode['comparisons']
            by_profile[label] += mode['comparisons']
    check(data['comparisons'] == total and total > 0, 'wrong total')
    return {'seed': seed, 'comparisons': total, 'profiles': by_profile, 'domains': len(NAMES)}


def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument('--directory', required=True, type=pathlib.Path)
    p.add_argument('--commit', required=True)
    p.add_argument('--quick', action='store_true', help='validate only the existing seed-1 quick report')
    a = p.parse_args()
    summary = {'commit': a.commit, 'status': 'FAIL', 'seeds': [], 'errors': []}
    for seed in ((1,) if a.quick else SEEDS):
        try:
            path = a.directory / ('application.json' if a.quick else f'application-{seed}.json')
            data = json.loads(path.read_text(encoding='utf-8'))
            summary['seeds'].append(validate(data, a.commit, seed,
                                    ('memory', 'reopened') if a.quick else PROFILES))
        except Exception as exc:
            summary['errors'].append({'seed': seed, 'error': str(exc)})
    summary['comparisons'] = sum(s['comparisons'] for s in summary['seeds'])
    if not summary['errors']:
        summary['status'] = 'PASS'
    a.directory.mkdir(parents=True, exist_ok=True)
    (a.directory / 'application-qualification.json').write_text(json.dumps(summary, indent=2) + '\n')
    print(json.dumps(summary, indent=2))
    return int(summary['status'] != 'PASS')


if __name__ == '__main__':
    sys.exit(main())
