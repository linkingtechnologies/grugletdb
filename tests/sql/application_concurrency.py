#!/usr/bin/env python3
# SPDX-License-Identifier: LGPL-3.0-only
"""Application workflows from several processes at once, on a plain and an encrypted store.

    application_concurrency.py [--workers N] [--operations N]

Writers register inventory movements (each request is sent twice), update one shared record and one of their
own, and handle messages that several of them receive; a reader watches the stock as a dashboard does. What one
transaction covers must hold exactly. A check and an insert sent as two separate statements are not atomic:
only the absence of damage is asserted for them, and duplicates are counted. Set PHP_ARGS to pass interpreter
options.
"""
import argparse
import json
import os
import pathlib
import shlex
import shutil
import subprocess
import sys
import tempfile

WORKER = pathlib.Path(__file__).resolve().parent / 'application_worker.php'
PHP = [shutil.which('php') or 'php', '-n', *shlex.split(os.environ.get('PHP_ARGS', ''))]
MESSAGES = 30


def has_openssl():
    probe = subprocess.run(PHP + ['-r', 'echo (int) function_exists("openssl_encrypt");'], capture_output=True, text=True)
    return probe.stdout.strip() == '1'


def run(label, encrypt, workers, operations):
    with tempfile.TemporaryDirectory(ignore_cleanup_errors=True) as directory:
        database = str(pathlib.Path(directory) / 'db')
        env = dict(os.environ, GRUGLET_TEST_ENCRYPT=encrypt)
        command = [*PHP, str(WORKER)]

        def start(*args):
            return subprocess.Popen([*command, *args], env=env, text=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE)

        def finish(process):
            out, err = process.communicate(timeout=900)
            if process.returncode:
                sys.exit(f'FAIL {label}: {(out + err)[-800:]}')
            return out

        finish(start('init', database))
        reader = start('read', database)
        writers = [start('work', database, str(n), str(operations)) for n in range(workers)]
        try:
            for process in writers:
                assert finish(process) == 'ok'
        finally:
            pathlib.Path(database + '.done').touch()
        reads = json.loads(finish(reader))
        state = json.loads(finish(start('check', database)))
    total = workers * operations
    numbers = min(operations, MESSAGES)
    assert reads['reads'] > 0 and reads['inconsistent'] == 0, (label, reads)
    assert state['movements'] == total and state['per_item'] == 0 and state['balance'] == 500000, (label, state)
    assert state['shared'] == total and state['own'] == [[operations]], (label, state)
    assert state['messages'] == [numbers, numbers, total], (label, state)
    assert state['keyed'] == [numbers, total], (label, state)
    rows, distinct = state['loose']
    assert distinct == numbers and rows >= distinct, (label, state)
    assert state['integrity'], (label, state)
    print(f'application concurrency {label}: {workers} writers x {operations} operations, {total} movements once each, '
          f'{reads["reads"]} consistent reads, {rows - distinct} duplicates without a transaction PASS', flush=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument('--workers', type=int, default=6)
    parser.add_argument('--operations', type=int, default=25)
    args = parser.parse_args()
    if not 1 <= args.workers <= 32:
        parser.error('--workers must be 1 to 32')
    run('plain', '', args.workers, args.operations)
    if has_openssl():
        run('encrypted', '1', args.workers, args.operations)
    else:
        print('application concurrency encrypted: SKIP OpenSSL unavailable')


if __name__ == '__main__':
    main()
