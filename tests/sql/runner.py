#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""The Python engine behind the interface of tests/sql/runner.php.

Reads a JSON list of statements (a string, or [sql, parameters]) on stdin and writes one outcome per statement.
--stream: JSON lines in, JSON lines out. --reopen, --durable and --encrypted behave as in runner.php; the first
argument that is not a flag names the store directory, otherwise a temporary directory is used.
"""
import json
import sys
import time

from py_adapter import Store, failure, params_of, plain, test_key


def run(conn, statement):
    sql, params = (statement[0], statement[1]) if isinstance(statement, list) else (statement, [])
    try:
        r = conn.execute(sql.encode('utf-8'), params_of(params))
        return {'columns': [c.decode('utf-8', 'replace') if isinstance(c, bytes) else c for c in r.columns],
                'rows': [[plain(v) for v in row] for row in r.rows], 'affected': r.affected}
    except Exception as e:  # noqa: BLE001 - classified by failure()
        return failure(e)


def main():
    args = sys.argv[1:]
    stream, reopen = '--stream' in args, '--reopen' in args
    directory = None if stream else next((a for a in args if not a.startswith('--')), None)
    store = Store(directory, '--durable' in args, test_key() if '--encrypted' in args else None)
    dumps = lambda o: json.dumps(o, separators=(',', ':'), ensure_ascii=True)  # noqa: E731
    try:
        conn = store.open()
        if stream:
            for line in sys.stdin:
                start = time.perf_counter()
                result = run(conn, json.loads(line))
                result['seconds'] = time.perf_counter() - start
                sys.stdout.write(dumps(result) + '\n')
                sys.stdout.flush()
            return
        out = []
        for i, statement in enumerate(json.loads(sys.stdin.read())):
            if reopen and i > 0 and not conn.in_transaction():
                conn = store.open()
            out.append(run(conn, statement))
        sys.stdout.write(dumps(out))
    finally:
        store.cleanup()


if __name__ == '__main__':
    main()
