#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Fail closed unless every required SQL conformance report is complete and green."""
import argparse
import json
import pathlib
from sqllogictest import BLOBS, REV
from join_regressions import CASES

COUNTS = {'select1': 1031, 'select2': 1031, 'select3': 3351, 'select4': 3857, 'select5': 1436}


def qualify(directory, commit):
    summary = {'schema': 1, 'commit': commit, 'sqlite': '3.40.1',
               'upstream_revision': REV, 'status': 'FAIL', 'suites': {}, 'errors': []}

    def load(name):
        data = json.loads((directory / name).read_text(encoding='utf-8'))
        if data['commit'] != commit or data['sqlite'] != '3.40.1':
            raise ValueError('wrong commit or SQLite version')
        return data

    def require(condition, reason):
        if not condition:
            raise ValueError(reason)

    def check(name, filename, validate):
        try:
            summary['suites'][name] = validate(load(filename))
        except Exception as exc:
            summary['errors'].append({'suite': name, 'error': str(exc)})

    def local(data):
        require(data['profile'] == 'memory', 'wrong profile')
        adapter = data['adapters']['php-original']
        count = sum(x['statements'] for x in data['corpus'])
        require(count >= 1630 and adapter['pass'] == count and adapter['fail'] == 0
                and not adapter['errors'], 'local corpus incomplete or failed')
        return {'records': count, 'passed': count}

    def upstream(data, suite):
        count = COUNTS[suite]
        require(data['suite'] == suite and data['upstream_revision'] == REV
                and data['upstream_blob'] == BLOBS[suite], 'wrong upstream identity')
        require(data['records'] == count and data['passed'] == count
                and all(data[k] == 0 for k in ('failed', 'timeout', 'not_run'))
                and not data['oracle_failures'] and not data['adapter_failures']
                and 'adapter_error' not in data, 'upstream corpus incomplete or failed')
        return {'records': count, 'passed': count, 'elapsed_seconds': data['elapsed_seconds']}

    def joins(data):
        require(data['upstream_revision'] == REV, 'wrong upstream revision')
        cases = data['cases']
        require(len(cases) == len(CASES) and {c['case'] for c in cases} == set(CASES),
                'missing or duplicate join cases')
        for c in cases:
            suite, index, label, setup = CASES[c['case']]
            require(c['status'] == 'PASS' and c['phase'] == 'query'
                    and c['upstream_blob'] == BLOBS[suite] and c['record'] == index
                    and c['label'] == label and c['setup_statements'] == setup,
                    'join case failed or wrong identity: ' + c['case'])
        return {'records': len(cases), 'passed': len(cases),
                'timings': {c['case']: {'sqlite_seconds': c['sqlite_seconds'],
                                       'adapter_seconds': c['adapter_seconds']} for c in cases}}

    check('local', 'sql.json', local)
    for suite in COUNTS:
        filename = 'sqllogictest.json' if suite == 'select1' else f'sqllogictest-{suite}.json'
        check(suite, filename, lambda data, s=suite: upstream(data, s))
    check('joins', 'join-regressions.json', joins)
    summary['passed'] = sum(s['passed'] for s in summary['suites'].values())
    if not summary['errors']:
        summary['status'] = 'PASS'
    return summary


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--directory', required=True, type=pathlib.Path)
    parser.add_argument('--commit', required=True)
    args = parser.parse_args()
    summary = qualify(args.directory, args.commit)
    args.directory.mkdir(parents=True, exist_ok=True)
    (args.directory / 'qualification.json').write_text(json.dumps(summary, indent=2) + '\n', encoding='utf-8')
    print(json.dumps(summary, indent=2))
    return int(summary['status'] != 'PASS')


if __name__ == '__main__':
    raise SystemExit(main())
