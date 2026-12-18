#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""The Python engine behind the interface of tests/sql/case_runner.php.

Reads [{id, steps: [sql | {sql, params}]}] on stdin; each case runs on its own store (a directory below argv[1], or
a temporary one) and an open transaction is rolled back at the end. Writes [{id, steps: [outcome]}] with tagged rows.
"""
import json
import os
import sys

from py_adapter import Store, failure, key_from_environment, params_of, values


def step_result(conn, step):
    if isinstance(step, str):
        step = {'sql': step}
    try:
        r = conn.execute(step['sql'].encode('utf-8'), params_of(step.get('params', [])))
        return {'status': 'ok', 'rows': [[values.tag(v) for v in row] for row in r.rows], 'affected': r.affected,
                'plan': r.plan}
    except Exception as e:  # noqa: BLE001
        out = failure(e)
        cls = 'GrugletDB\\Sql\\SqlError' if isinstance(e, values.SqlError) else type(e).__name__
        return {'status': 'error', 'class': cls, 'message': out['error']}


def main():
    root = sys.argv[1] if len(sys.argv) > 1 else None
    encryption = key_from_environment()
    out = []
    for case in json.loads(sys.stdin.read()):
        store = Store(os.path.join(root, case['id']) if root else None, False, encryption)
        try:
            conn = store.open()
            steps = [step_result(conn, s) for s in case['steps']]
            if conn.in_transaction():
                conn.rollback()
        finally:
            store.cleanup()
        out.append({'id': case['id'], 'steps': steps})
    sys.stdout.write(json.dumps(out, separators=(',', ':')))


if __name__ == '__main__':
    main()
