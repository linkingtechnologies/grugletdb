#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
import json
import pathlib
import tempfile
import unittest
from qualify_sql import qualify, COUNTS, BLOBS, REV, CASES


class Qualification(unittest.TestCase):
    def test_gate(self):
        with tempfile.TemporaryDirectory() as tmp:
            directory = pathlib.Path(tmp)
            def write(name, data):
                (directory / name).write_text(json.dumps(dict(commit='abc', sqlite='3.40.1', **data)))
            write('sql.json', dict(profile='memory', corpus=[{'statements': 1630}],
                                   adapters={'php-original': {'pass': 1630, 'fail': 0, 'errors': []}}))
            for suite, count in COUNTS.items():
                filename = 'sqllogictest.json' if suite == 'select1' else f'sqllogictest-{suite}.json'
                write(filename, dict(suite=suite, upstream_revision=REV, upstream_blob=BLOBS[suite],
                                     records=count, passed=count, failed=0, timeout=0, not_run=0,
                                     oracle_failures=[], adapter_failures=[], elapsed_seconds=1))
            cases = [dict(case=name, status='PASS', phase='query', upstream_blob=BLOBS[suite],
                          record=index, label=label, setup_statements=setup, sqlite_seconds=0.1,
                          adapter_seconds=0.2) for name, (suite, index, label, setup) in CASES.items()]
            write('join-regressions.json', dict(upstream_revision=REV, cases=cases))
            result = qualify(directory, 'abc')
            self.assertEqual(result['status'], 'PASS')
            self.assertEqual(result['passed'], 12340)
            self.assertEqual(qualify(directory, 'other')['status'], 'FAIL')
            path = directory / 'sqllogictest-select4.json'
            data = json.loads(path.read_text())
            data['timeout'] = 1
            path.write_text(json.dumps(data))
            self.assertEqual(qualify(directory, 'abc')['status'], 'FAIL')
            path.unlink()
            self.assertEqual(qualify(directory, 'abc')['status'], 'FAIL')


if __name__ == '__main__':
    unittest.main()
